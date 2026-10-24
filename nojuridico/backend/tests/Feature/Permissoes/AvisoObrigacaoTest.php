<?php

namespace Tests\Feature\Permissoes;

use App\Mail\ObrigacaoCadastradaMail;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Obrigacao;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\ObrigacaoEmailService;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Antes, o aviso de cadastro de obrigacao ia para TODOS os usuarios da empresa
 * mais o e-mail institucional dela, sem filtro — enquanto o digest diario ja
 * respeitava `notificacoes.receber`. Agora vale `obrigacoes.receber_aviso`,
 * somada aos destinatarios escolhidos no cadastro.
 */
class AvisoObrigacaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Aviso',
            'cnpj' => '77.777.777/0001-77',
            'email' => 'institucional@empresa.test',
        ]);

        // SMTP configurado, senao o servico aborta antes de escolher
        // destinatario. Precisa ser na linha que getConfig() devolve — ela ja
        // existe, e criar outra apenas deixaria duas na tabela, com first()
        // continuando a apontar para a vazia.
        $config = \App\Models\ConfiguracaoSaas::getConfig();
        $config->forceFill([
            'nome_sistema' => 'NoJurídico',
            'mail_host' => 'smtp.teste.invalid',
            'mail_port' => 587,
            'mail_from_address' => 'nao-responda@teste.invalid',
            'mail_from_name' => 'NoJurídico',
        ])->save();
    }

    private function usuario(string $email, array $habilidades, bool $owner = false): User
    {
        $user = User::factory()->create(['email' => $email, 'tipo' => 'empresa']);

        $grupoId = null;
        if ($habilidades !== []) {
            $grupo = Grupo::forceCreate([
                'nome' => 'G ' . $email,
                'empresa_id' => $this->empresa->id,
                'ativo' => true,
            ]);
            foreach ($habilidades as $h) {
                $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
            }
            $grupoId = $grupo->id;
        }

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupoId,
            'ativo' => true,
        ]);

        return $user;
    }

    private function obrigacao(array $extras = [], ?int $pastaId = null): Obrigacao
    {
        $doc = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Doc obrigacao',
            'status' => 'rascunho',
            'pasta_id' => $pastaId,
        ]);

        return Obrigacao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'documento_id' => $doc->id,
            'descricao' => 'Entregar certidao',
            'data_validade' => now()->addDays(10)->toDateString(),
            'destinatarios_extras' => $extras ?: null,
        ]);
    }

    private function destinatarios(): array
    {
        $enviados = [];
        Mail::assertSent(ObrigacaoCadastradaMail::class, function ($mail) use (&$enviados) {
            foreach ($mail->to as $t) {
                $enviados[] = strtolower($t['address']);
            }

            return true;
        });

        return array_unique($enviados);
    }

    public function test_so_quem_tem_a_habilidade_recebe(): void
    {
        Mail::fake();
        $this->usuario('com@teste.test', ['obrigacoes.receber_aviso']);
        $this->usuario('sem@teste.test', ['arquivos.visualizar']);

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao());

        $destinos = $this->destinatarios();
        $this->assertContains('com@teste.test', $destinos);
        $this->assertNotContains('sem@teste.test', $destinos);
    }

    public function test_email_institucional_nao_e_copiado_por_padrao(): void
    {
        Mail::fake();
        $this->usuario('com@teste.test', ['obrigacoes.receber_aviso']);

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao());

        $this->assertNotContains('institucional@empresa.test', $this->destinatarios());
    }

    public function test_destinatarios_escolhidos_somam_se_a_habilidade(): void
    {
        Mail::fake();
        $this->usuario('com@teste.test', ['obrigacoes.receber_aviso']);

        ObrigacaoEmailService::enviarCadastroDocumento(
            $this->obrigacao(['convidado@externo.test', 'institucional@empresa.test'])
        );

        $destinos = $this->destinatarios();
        $this->assertContains('com@teste.test', $destinos);
        $this->assertContains('convidado@externo.test', $destinos);
        $this->assertContains('institucional@empresa.test', $destinos);
    }

    public function test_owner_recebe_sem_precisar_da_habilidade(): void
    {
        Mail::fake();
        $this->usuario('dono@teste.test', [], true);

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao());

        $this->assertContains('dono@teste.test', $this->destinatarios());
    }

    public function test_sem_ninguem_habilitado_nao_envia(): void
    {
        Mail::fake();
        $this->usuario('sem@teste.test', ['arquivos.visualizar']);

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao());

        Mail::assertNothingSent();
    }

    public function test_destinatarios_extras_sao_persistidos_pela_rota(): void
    {
        // A validacao aceitava o campo, mas o controller montava o array de
        // criacao campo a campo e nao o incluia: os extras eram descartados em
        // silencio. So apareceu na verificacao em staging.
        $doc = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Doc persist',
            'status' => 'rascunho',
        ]);

        $user = $this->usuario('dono2@teste.test', [], true);
        \Laravel\Sanctum\Sanctum::actingAs($user);

        $this->postJson("/api/empresa/documentos/{$doc->id}/obrigacoes", [
            'descricao' => 'Com extras',
            'data_validade' => now()->addDays(20)->toDateString(),
            'alerta_dias' => [30],
            'destinatarios_extras' => ['externo@parceiro.test'],
        ], ['X-Empresa-Id' => (string) $this->empresa->id])->assertStatus(201);

        $this->assertSame(
            ['externo@parceiro.test'],
            Obrigacao::where('descricao', 'Com extras')->firstOrFail()->destinatarios_extras
        );
    }

    private function pastaSigilosa(): Pasta
    {
        PastaAcessoService::limparCache();

        return Pasta::forceCreate([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Sigilosa',
            'sigilosa' => true,
        ]);
    }

    public function test_sigilo_corta_quem_tem_a_habilidade_mas_nao_alcanca_a_pasta(): void
    {
        Mail::fake();
        $this->usuario('dentro@teste.test', ['obrigacoes.receber_aviso']);
        $liberado = $this->usuario('liberado@teste.test', ['obrigacoes.receber_aviso']);

        $pasta = $this->pastaSigilosa();
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $liberado->id]);
        PastaAcessoService::limparCache();

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao([], $pasta->id));

        $destinatarios = $this->destinatarios();
        $this->assertContains('liberado@teste.test', $destinatarios);
        $this->assertNotContains('dentro@teste.test', $destinatarios);
    }

    public function test_owner_recebe_mesmo_com_pasta_sigilosa(): void
    {
        Mail::fake();
        $this->usuario('dono@teste.test', [], owner: true);

        $pasta = $this->pastaSigilosa();
        PastaAcessoService::limparCache();

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao([], $pasta->id));

        $this->assertContains('dono@teste.test', $this->destinatarios());
    }

    public function test_se_o_sigilo_corta_todos_cai_para_quem_alcanca_a_pasta(): void
    {
        Mail::fake();
        // Quer o aviso, mas nao alcanca a pasta.
        $this->usuario('quer@teste.test', ['obrigacoes.receber_aviso']);
        // Alcanca a pasta, mas nao pediu o aviso — e o unico que pode saber.
        $guardiao = $this->usuario('guardiao@teste.test', ['arquivos.visualizar']);

        $pasta = $this->pastaSigilosa();
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $guardiao->id]);
        PastaAcessoService::limparCache();

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao([], $pasta->id));

        $destinatarios = $this->destinatarios();
        $this->assertContains('guardiao@teste.test', $destinatarios);
        $this->assertNotContains('quer@teste.test', $destinatarios);
    }

    public function test_o_fallback_nao_dispara_quando_ninguem_pediu_o_aviso(): void
    {
        Mail::fake();
        // Ninguem tem a habilidade: o silencio e a escolha da empresa, e o
        // sigilo nao pode transformar isso em um envio novo.
        $guardiao = $this->usuario('so-acesso@teste.test', ['arquivos.visualizar']);

        $pasta = $this->pastaSigilosa();
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $guardiao->id]);
        PastaAcessoService::limparCache();

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao([], $pasta->id));

        Mail::assertNothingSent();
    }

    public function test_destinatario_extra_continua_recebendo_em_pasta_sigilosa(): void
    {
        Mail::fake();
        // Endereco digitado a mao por quem tinha acesso: compartilhamento
        // deliberado, equivalente a encaminhar o e-mail.
        $this->usuario('dentro@teste.test', ['obrigacoes.receber_aviso']);

        $pasta = $this->pastaSigilosa();
        PastaAcessoService::limparCache();

        ObrigacaoEmailService::enviarCadastroDocumento(
            $this->obrigacao([['email' => 'externo@parceiro.test', 'nome' => 'Parceiro']], $pasta->id)
        );

        $this->assertContains('externo@parceiro.test', $this->destinatarios());
    }
}
