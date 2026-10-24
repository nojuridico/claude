<?php

namespace Tests\Feature\Documentos;

use App\Models\AiConfig;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\IaConsumo;
use App\Models\Pasta;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Camada 1 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): "perguntar a UM documento".
 *
 * O que estes testes protegem, em uma frase: a IA so e chamada (e so debita
 * credito) quando ha texto PRONTO de um documento que o usuario de fato pode
 * ver -- e toda citacao que a IA devolve e conferida contra o texto de
 * origem antes de chegar como "verificada".
 */
class PerguntarDocumentoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Pergunta',
            'cnpj' => '77.000.000/0001-00',
            'email' => 'pergunta@exemplo.test',
            'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.1,
        ]);

        $this->owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->owner->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($this->owner);
    }

    // ---------------------------------------------------------------- ajuda

    private function h(?Empresa $empresa = null): array
    {
        return ['X-Empresa-Id' => (string) ($empresa ?? $this->empresa)->id];
    }

    private function documento(Empresa $empresa, array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $empresa->id,
            'titulo' => 'Contrato de teste',
            'status' => Documento::STATUS_RASCUNHO,
            'is_externo' => true,
            'versao' => 1,
        ], $extra));
    }

    private function textoPronto(Documento $documento, string $texto): DocumentoTexto
    {
        return DocumentoTexto::forceCreate([
            'documento_id' => $documento->id,
            'empresa_id' => $documento->empresa_id,
            'texto' => $texto,
            'metodo' => DocumentoTexto::METODO_HTML,
            'status' => DocumentoTexto::STATUS_PRONTO,
            'paginas' => 1,
            'tokens_estimados' => (int) ceil(mb_strlen($texto) / 4),
            'extraido_em' => now(),
        ]);
    }

    /** Usuario sem is_owner, com as habilidades dadas (grupo novo por chamada). */
    private function usuarioComum(Empresa $empresa, array $habilidades): User
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'G' . uniqid(), 'empresa_id' => $empresa->id, 'ativo' => true,
        ]);
        foreach ($habilidades as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);

        return $u;
    }

    private function fakeIa(array $json): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode($json, JSON_UNESCAPED_UNICODE)]]],
            'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 100],
            'model' => 'gpt-4o',
        ])]);
    }

    // -------------------------------------------------------------- testes

    public function test_pergunta_com_texto_pronto_chama_a_ia_com_o_texto_completo_e_debita_1_credito(): void
    {
        $textoDoc = 'CONTRATO DE PRESTAÇÃO DE SERVIÇOS. Cláusula 5 - Prazo de vigência de 12 (doze) meses, renovável automaticamente. [[PÁGINA 1]]';
        $documento = $this->documento($this->empresa);
        $this->textoPronto($documento, $textoDoc);

        $this->fakeIa([
            'resposta' => 'O prazo de vigência é de 12 meses, renovável automaticamente.',
            'citacoes' => [
                ['trecho' => 'Prazo de vigência de 12 (doze) meses, renovável automaticamente.', 'pagina' => 1],
            ],
            'consta' => 'sim',
        ]);

        $saldoAntes = IaCreditoService::saldo($this->empresa->id);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'Qual o prazo de vigência?',
        ], $this->h());

        $r->assertSuccessful();
        $this->assertSame('O prazo de vigência é de 12 meses, renovável automaticamente.', $r->json('resposta'));
        $this->assertSame('sim', $r->json('consta'));
        $this->assertTrue($r->json('citacoes.0.verificada'));
        $this->assertSame(1, $r->json('citacoes.0.pagina'));

        $this->assertSame($saldoAntes - 1, IaCreditoService::saldo($this->empresa->id));

        $consumos = IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'perguntar_documento')->get();
        $this->assertCount(1, $consumos);
        $this->assertSame(1, $consumos->first()->creditos);

        Http::assertSent(function ($request) use ($textoDoc) {
            $body = $request->data();
            $conteudos = implode(' ', array_column($body['messages'], 'content'));

            return str_contains($conteudos, $textoDoc);
        });
    }

    public function test_texto_pendente_responde_409_sem_chamar_a_ia_e_sem_debitar(): void
    {
        $documento = $this->documento($this->empresa);
        DocumentoTexto::forceCreate([
            'documento_id' => $documento->id,
            'empresa_id' => $this->empresa->id,
            'status' => DocumentoTexto::STATUS_PENDENTE,
        ]);

        $this->fakeIa(['resposta' => 'nunca deveria chegar aqui', 'citacoes' => [], 'consta' => 'nao']);
        $saldoAntes = IaCreditoService::saldo($this->empresa->id);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'Qual o prazo de vigência?',
        ], $this->h());

        $r->assertStatus(409);
        $this->assertSame('texto_nao_disponivel', $r->json('codigo'));
        $this->assertSame('pendente', $r->json('status_texto'));

        Http::assertNothingSent();
        $this->assertSame($saldoAntes, IaCreditoService::saldo($this->empresa->id));
        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'perguntar_documento')->count());
    }

    public function test_sem_texto_responde_409_com_o_motivo_sem_chamar_a_ia(): void
    {
        $documento = $this->documento($this->empresa);
        DocumentoTexto::forceCreate([
            'documento_id' => $documento->id,
            'empresa_id' => $this->empresa->id,
            'status' => DocumentoTexto::STATUS_SEM_TEXTO,
            'erro' => 'Documento sem conteúdo de texto.',
        ]);

        $this->fakeIa(['resposta' => 'x', 'citacoes' => [], 'consta' => 'nao']);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'Existe cláusula de multa?',
        ], $this->h());

        $r->assertStatus(409);
        $this->assertSame('texto_nao_disponivel', $r->json('codigo'));
        $this->assertSame('sem_texto', $r->json('status_texto'));
        $this->assertSame('Documento sem conteúdo de texto.', $r->json('message'));

        Http::assertNothingSent();
    }

    public function test_documento_de_pasta_sigilosa_que_a_pessoa_nao_ve_devolve_404_e_a_ia_nao_e_chamada(): void
    {
        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true,
        ]);
        $documento = $this->documento($this->empresa, ['pasta_id' => $pasta->id]);
        $this->textoPronto($documento, 'Texto confidencial que não pode ser visto.');

        // Sem PastaAcesso concedido -- so o owner (que nunca perguntou aqui)
        // e quem cria a pasta (ninguem, neste teste) veem por padrao.
        $intruso = $this->usuarioComum($this->empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($intruso);

        $this->fakeIa(['resposta' => 'nunca deveria chegar aqui', 'citacoes' => [], 'consta' => 'nao']);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'O que diz este documento?',
        ], $this->h());

        $r->assertStatus(404);
        Http::assertNothingSent();
    }

    public function test_documento_de_outra_empresa_devolve_404(): void
    {
        $outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa', 'cnpj' => '88.000.000/0001-00',
            'email' => 'outra@exemplo.test', 'ativo' => true,
        ]);
        $documentoDeOutra = $this->documento($outraEmpresa);
        $this->textoPronto($documentoDeOutra, 'Texto de outra empresa.');

        $this->fakeIa(['resposta' => 'nunca deveria chegar aqui', 'citacoes' => [], 'consta' => 'nao']);

        // Header aponta para a PROPRIA empresa do usuario (unica a que ele
        // tem vinculo) -- o documento pedido e de outra, e some por FALTA de
        // match no `where('empresa_id', ...)`, exatamente como um id que
        // nao existe.
        $r = $this->postJson("/api/empresa/documentos/{$documentoDeOutra->id}/perguntar", [
            'pergunta' => 'O que diz este documento?',
        ], $this->h($this->empresa));

        $r->assertStatus(404);
        Http::assertNothingSent();
    }

    public function test_citacao_inventada_volta_marcada_como_nao_verificada(): void
    {
        $documento = $this->documento($this->empresa);
        $this->textoPronto($documento, 'Cláusula 3 - Multa de 10% sobre o valor do contrato em caso de rescisão antecipada.');

        $this->fakeIa([
            'resposta' => 'Há multa de 50% em caso de atraso no pagamento.',
            'citacoes' => [
                ['trecho' => 'Multa de 50% em caso de atraso no pagamento.', 'pagina' => null],
            ],
            'consta' => 'sim',
        ]);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'Existe multa por atraso?',
        ], $this->h());

        $r->assertSuccessful();
        $this->assertSame('Multa de 50% em caso de atraso no pagamento.', $r->json('citacoes.0.trecho'));
        $this->assertFalse($r->json('citacoes.0.verificada'));
    }

    public function test_citacao_real_volta_verificada(): void
    {
        $documento = $this->documento($this->empresa);
        $this->textoPronto($documento, "Contrato entre as partes.\n\nCláusula 3 - Multa de 10% sobre o valor do contrato em caso de rescisão antecipada.");

        $this->fakeIa([
            'resposta' => 'Sim, há multa de 10% em caso de rescisão antecipada.',
            'citacoes' => [
                ['trecho' => 'Multa de 10% sobre o valor do contrato em caso de rescisão antecipada.', 'pagina' => null],
            ],
            'consta' => 'sim',
        ]);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'Existe cláusula de multa?',
        ], $this->h());

        $r->assertSuccessful();
        $this->assertTrue($r->json('citacoes.0.verificada'));
    }

    public function test_documento_acima_do_teto_de_tokens_e_recusado_sem_chamar_a_ia(): void
    {
        $documento = $this->documento($this->empresa);
        // Forca tokens_estimados acima do teto sem precisar gerar uma string
        // gigante de verdade -- e o campo que a estimativa le primeiro.
        DocumentoTexto::forceCreate([
            'documento_id' => $documento->id,
            'empresa_id' => $this->empresa->id,
            'texto' => 'texto qualquer, o que importa e tokens_estimados abaixo',
            'metodo' => DocumentoTexto::METODO_PDF_TEXTO,
            'status' => DocumentoTexto::STATUS_PRONTO,
            'tokens_estimados' => 950_000,
            'extraido_em' => now(),
        ]);

        $this->fakeIa(['resposta' => 'nunca deveria chegar aqui', 'citacoes' => [], 'consta' => 'nao']);
        $saldoAntes = IaCreditoService::saldo($this->empresa->id);

        $r = $this->postJson("/api/empresa/documentos/{$documento->id}/perguntar", [
            'pergunta' => 'O que diz este documento?',
        ], $this->h());

        $r->assertStatus(422);
        $this->assertSame('documento_grande_demais', $r->json('codigo'));

        Http::assertNothingSent();
        $this->assertSame($saldoAntes, IaCreditoService::saldo($this->empresa->id));
    }
}
