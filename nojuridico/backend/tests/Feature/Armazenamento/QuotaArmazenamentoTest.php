<?php

namespace Tests\Feature\Armazenamento;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Models\NotificacaoExtrajudicialAnexo;
use App\Models\Parte;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\StorageQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * O medidor de armazenamento tem de enxergar TODO arquivo que a empresa grava.
 *
 * O defeito que estes testes eliminam: `calcularBytesUsados` somava documentos,
 * modelos, certidoes e procuracoes -- e ignorava os anexos de notificacao
 * extrajudicial e os documentos de ato societario. Com o medidor cego a essas
 * duas familias, a checagem de quota feita antes de gravar um anexo era um
 * porteiro que nunca fecha a porta: uma empresa cujo uso e majoritariamente
 * anexo passava na checagem para sempre, porque o proprio consumo dela nao
 * entrava na conta. So barrava quem ja tivesse estourado por outra via.
 *
 * A invariante fixada aqui: bytes gravados no disco por conta da empresa
 * aparecem no `usado_bytes`, uma vez cada -- nem zero (o defeito) nem duas
 * (o risco da minuta, que e um `Documento` ja contado no modulo Documentos).
 */
class QuotaArmazenamentoTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    // ------------------------------------------------------------- cenarios

    private function criarEmpresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa Quota {$this->seq}",
            'cnpj' => sprintf('%02d.777.777/0001-90', $this->seq),
            'email' => "quota{$this->seq}@exemplo.test",
            'ativo' => true,
        ]);
    }

    private function owner(Empresa $empresa): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        return $user;
    }

    private function criarDocumento(Empresa $empresa, int $tamanho, string $titulo = 'Documento'): Documento
    {
        $this->seq++;

        return Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => "{$titulo} {$this->seq}",
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$empresa->id}/arquivo{$this->seq}.pdf",
            'tamanho_arquivo' => $tamanho,
        ]);
    }

    private function criarNotificacao(Empresa $empresa): NotificacaoExtrajudicial
    {
        $this->seq++;

        return NotificacaoExtrajudicial::create([
            'empresa_id' => $empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', 700 + $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $this->criarDocumento($empresa, 0, 'Base da notificacao')->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => 'destinatario@exemplo.test',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
        ]);
    }

    private function criarAnexo(NotificacaoExtrajudicial $n, int $tamanho): NotificacaoExtrajudicialAnexo
    {
        $this->seq++;

        return NotificacaoExtrajudicialAnexo::create([
            'notificacao_extrajudicial_id' => $n->id,
            'empresa_id' => $n->empresa_id,
            'tipo' => NotificacaoExtrajudicialAnexo::TIPO_EVIDENCIA_CUMPRIMENTO,
            'titulo' => "Comprovante {$this->seq}",
            'nome_original' => "comprovante{$this->seq}.pdf",
            'caminho' => "notificacoes-extrajudiciais/{$n->empresa_id}/anexo{$this->seq}.pdf",
            'tipo_mime' => 'application/pdf',
            'tamanho' => $tamanho,
        ]);
    }

    private function criarAto(Empresa $empresa): AtoSocietario
    {
        $this->seq++;

        $parte = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => sprintf('112223330001%02d', $this->seq),
            'razao_social' => "Alfa {$this->seq} Ltda",
        ]);

        $sociedade = Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
        ]);

        return AtoSocietario::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteracao contratual',
        ]);
    }

    /** Documento de ato com arquivo proprio no disco (upload). */
    private function criarDocumentoDoAto(AtoSocietario $ato, int $tamanho, int $versao = 1): AtoDocumento
    {
        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => "societario/{$ato->sociedade_id}/{$ato->id}/anexo_v{$versao}.pdf",
            'nome_original' => 'anexo.pdf',
            'mime' => 'application/pdf',
            'tamanho' => $tamanho,
            'versao' => $versao,
            'origem' => AtoDocumento::ORIGEM_UPLOAD,
        ]);
    }

    private function usado(Empresa $empresa): int
    {
        return (new StorageQuotaService())->consultarUso($empresa->id)['usado_bytes'];
    }

    // --------------------------------------------------------------- testes

    /**
     * As duas familias que faltavam entram no total, cada uma com os seus bytes.
     */
    public function test_total_soma_anexos_de_notificacao_e_documentos_de_ato(): void
    {
        $empresa = $this->criarEmpresa();

        $this->criarDocumento($empresa, 1_000);
        $base = $this->usado($empresa);
        $this->assertSame(1_000, $base);

        $notificacao = $this->criarNotificacao($empresa);
        $this->criarAnexo($notificacao, 30_000);
        $this->assertSame(31_000, $this->usado($empresa));

        $ato = $this->criarAto($empresa);
        $this->criarDocumentoDoAto($ato, 500_000);
        $this->assertSame(531_000, $this->usado($empresa));
    }

    /**
     * Cada versao e um arquivo a mais no disco -- reenviar um papel nunca
     * substitui no modulo societario, entao a conta tambem nao substitui.
     */
    public function test_cada_versao_do_documento_do_ato_ocupa_espaco_proprio(): void
    {
        $empresa = $this->criarEmpresa();
        $ato = $this->criarAto($empresa);

        $this->criarDocumentoDoAto($ato, 100, 1);
        $this->criarDocumentoDoAto($ato, 250, 2);

        $this->assertSame(350, $this->usado($empresa));
    }

    /**
     * A minuta NAO tem copia propria: ela e o `Documento` vinculado, que ja
     * entra na conta pelo modulo Documentos. Somar a linha de `ato_documentos`
     * tambem contaria o mesmo Word duas vezes -- e cada revisao da minuta
     * (versao nova apontando para o mesmo documento) multiplicaria o engano.
     */
    public function test_minuta_vinculada_nao_conta_o_documento_duas_vezes(): void
    {
        $empresa = $this->criarEmpresa();
        $documento = $this->criarDocumento($empresa, 4_000, 'Minuta em Word');
        $ato = $this->criarAto($empresa);

        foreach ([1, 2] as $versao) {
            AtoDocumento::create([
                'empresa_id' => $empresa->id,
                'ato_id' => $ato->id,
                'papel' => AtoDocumento::PAPEL_MINUTA,
                'documento_id' => $documento->id,
                'nome_original' => $documento->titulo,
                'tamanho' => $documento->tamanho_arquivo,
                'versao' => $versao,
                'origem' => AtoDocumento::ORIGEM_GERADO,
            ]);
        }

        $this->assertSame(4_000, $this->usado($empresa));
    }

    /** Empresa sem as duas familias novas nao muda de numero. */
    public function test_empresa_sem_anexo_e_sem_ato_mantem_o_numero_de_antes(): void
    {
        $empresa = $this->criarEmpresa();
        $this->criarDocumento($empresa, 12_345);

        $this->assertSame(12_345, $this->usado($empresa));
    }

    /** Arquivo da empresa A nao aparece no numero da empresa B. */
    public function test_anexo_e_documento_de_ato_nao_vazam_entre_empresas(): void
    {
        $a = $this->criarEmpresa();
        $this->criarAnexo($this->criarNotificacao($a), 7_000);
        $this->criarDocumentoDoAto($this->criarAto($a), 9_000);

        $b = $this->criarEmpresa();

        $this->assertSame(16_000, $this->usado($a));
        $this->assertSame(0, $this->usado($b));
    }

    /**
     * A soma dos documentos de ato tem indice que cobre a consulta INTEIRA.
     *
     * `calcularBytesUsados` roda em caminho quente -- todo upload e a tela de
     * Armazenamento -- e este `SUM` filtra `arquivo IS NOT NULL`, que o indice
     * antigo (`[empresa_id, papel]`) nao alcancava: dava para achar as linhas
     * da empresa, mas era preciso ler a linha inteira de cada versao para saber
     * se ela tem arquivo proprio e quanto pesa. Como o modulo acumula versao e
     * nunca apaga, esse custo cresce sem teto.
     *
     * A ORDEM das colunas e o que faz o indice servir: igualdade, filtro,
     * soma. Trocar a ordem, ou tirar `tamanho` do fim, devolve a busca a
     * tabela. O teste tambem exerce o `down()` e o `up()` da migration.
     */
    public function test_indice_de_quota_dos_documentos_de_ato_cobre_a_consulta(): void
    {
        $esperado = ['empresa_id', 'arquivo', 'tamanho'];

        $this->assertSame($esperado, $this->colunasDoIndiceDeQuota());

        $migration = require database_path(
            'migrations/2026_09_08_110000_add_indice_de_quota_em_ato_documentos.php'
        );

        $migration->down();
        $this->assertSame([], $this->colunasDoIndiceDeQuota());

        $migration->up();
        $this->assertSame($esperado, $this->colunasDoIndiceDeQuota());
    }

    /**
     * As colunas do indice de quota, na ordem em que ele as guarda.
     *
     * @return list<string>
     */
    private function colunasDoIndiceDeQuota(): array
    {
        $linhas = DB::select("SHOW INDEX FROM ato_documentos WHERE Key_name = 'ato_documentos_quota_idx'");

        usort($linhas, fn ($a, $b) => $a->Seq_in_index <=> $b->Seq_in_index);

        return array_map(fn ($linha) => $linha->Column_name, $linhas);
    }

    /** A tela de Armazenamento mostra o numero novo, nao so o servico. */
    public function test_endpoint_de_armazenamento_reflete_as_duas_familias(): void
    {
        $empresa = $this->criarEmpresa();
        $empresa->update(['limite_armazenamento_gb_customizado' => 1]);

        $this->criarDocumento($empresa, 1_000);
        $this->criarAnexo($this->criarNotificacao($empresa), 2_000);
        $this->criarDocumentoDoAto($this->criarAto($empresa), 3_000);

        Sanctum::actingAs($this->owner($empresa));

        $this->getJson('/api/empresa/armazenamento', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertOk()
            ->assertJsonPath('usado_bytes', 6_000)
            ->assertJsonPath('disponivel_bytes', 1024 * 1024 * 1024 - 6_000)
            ->assertJsonPath('atingiu_limite', false);
    }
}
