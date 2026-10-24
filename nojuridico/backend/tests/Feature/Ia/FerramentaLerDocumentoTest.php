<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Pasta;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\Ferramentas\IaFerramentaRegistro;
use App\Services\Ia\Ferramentas\LerDocumentoFerramenta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ferramenta 5 do chat de IA (Camada 2, spec `2026-09-22-ia-busca-em-documentos.md`,
 * parte D): lê o texto de UM documento, para confirmar o que
 * `buscar_em_documentos` encontrou.
 *
 * Ao contrário de `FerramentaBuscarEmDocumentosTest`, esta classe usa
 * `RefreshDatabase` (transação por teste) normalmente: `ler_documento` não
 * faz `MATCH() AGAINST()` nenhum -- é um `where()` simples por id/empresa --
 * então não depende de COMMIT nenhum para funcionar dentro do teste. O
 * sigilo de pasta ainda depende do `request()` autenticado da requisição
 * HTTP em curso (mesmo mecanismo de sempre), o que funciona igual dentro de
 * uma transação de teste.
 */
class FerramentaLerDocumentoTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function empresaComPlano(): Empresa
    {
        $this->seq++;

        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Leitura {$this->seq}",
            'cnpj' => sprintf('7%d.000.000/0001-00', $this->seq),
            'email' => "leitura{$this->seq}@exemplo.test",
        ]);

        $plano = Plano::create([
            'nome' => 'Plano Leitura ' . $this->seq, 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $empresa;
    }

    private function usuarioComHabilidades(Empresa $empresa, array $habilidades): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);

        $grupoId = null;
        if ($habilidades !== []) {
            $grupo = Grupo::forceCreate(['nome' => 'Grupo Teste', 'empresa_id' => $empresa->id, 'ativo' => true]);
            foreach ($habilidades as $nome) {
                $h = Habilidade::firstOrCreate(['nome' => $nome]);
                $grupo->habilidades()->attach($h->id);
            }
            $grupoId = $grupo->id;
        }

        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $user;
    }

    private function documentoComTexto(
        Empresa $empresa,
        ?string $texto,
        array $atributosDocumento = [],
        string $status = DocumentoTexto::STATUS_PRONTO
    ): Documento {
        $documento = Documento::forceCreate(array_merge([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento de teste',
            'status' => Documento::STATUS_RASCUNHO,
        ], $atributosDocumento));

        if ($texto !== null) {
            DocumentoTexto::create([
                'documento_id' => $documento->id,
                'empresa_id' => $empresa->id,
                'texto' => $texto,
                'metodo' => DocumentoTexto::METODO_HTML,
                'status' => $status,
                'tokens_estimados' => (int) ceil(mb_strlen($texto) / 4),
            ]);
        }

        return $documento;
    }

    // -------------------------------------------------------- leitura básica

    public function test_le_o_texto_completo_do_documento(): void
    {
        $empresa = $this->empresaComPlano();
        $documento = $this->documentoComTexto($empresa, 'CONTRATO DE LOCAÇÃO. Cláusula 1: o valor do aluguel é de R$ 1.000,00.', ['titulo' => 'Contrato de locação']);

        $resultado = (new LerDocumentoFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'documento_id' => $documento->id,
        ]);

        $this->assertTrue($resultado['encontrado']);
        $this->assertSame('Contrato de locação', $resultado['titulo']);
        $this->assertTrue($resultado['texto_disponivel']);
        $this->assertFalse($resultado['truncado']);
        $this->assertSame('CONTRATO DE LOCAÇÃO. Cláusula 1: o valor do aluguel é de R$ 1.000,00.', $resultado['texto']);
    }

    public function test_texto_maior_que_o_limite_vem_truncado_e_avisado(): void
    {
        $empresa = $this->empresaComPlano();
        $textoGigante = str_repeat('A', 250_000); // acima do LIMITE_CARACTERES (200.000)
        $documento = $this->documentoComTexto($empresa, $textoGigante, ['titulo' => 'Documento gigante']);

        $resultado = (new LerDocumentoFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'documento_id' => $documento->id,
        ]);

        $this->assertTrue($resultado['truncado']);
        $this->assertLessThan(mb_strlen($textoGigante), mb_strlen($resultado['texto']));
        $this->assertStringContainsString('CORTADO', $resultado['observacao']);
    }

    public function test_documento_sem_texto_pronto_avisa_sem_erro(): void
    {
        $empresa = $this->empresaComPlano();
        $documento = $this->documentoComTexto($empresa, 'algum texto', ['titulo' => 'Ainda processando'], DocumentoTexto::STATUS_PENDENTE);

        $resultado = (new LerDocumentoFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'documento_id' => $documento->id,
        ]);

        $this->assertTrue($resultado['encontrado']);
        $this->assertFalse($resultado['texto_disponivel']);
        $this->assertArrayNotHasKey('texto', $resultado);
    }

    public function test_documento_id_inexistente_nao_encontrado(): void
    {
        $empresa = $this->empresaComPlano();

        $resultado = (new LerDocumentoFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'documento_id' => 999999,
        ]);

        $this->assertFalse($resultado['encontrado']);
    }

    // -------------------------------------------------------- isolamento por empresa

    public function test_documento_de_outra_empresa_nao_e_encontrado(): void
    {
        $empresaA = $this->empresaComPlano();
        $empresaB = $this->empresaComPlano();
        $documentoDeB = $this->documentoComTexto($empresaB, 'Texto confidencial da empresa B.', ['titulo' => 'Doc de B']);

        $resultado = (new LerDocumentoFerramenta())->executar($empresaA->id, $this->usuarioComHabilidades($empresaA, []), [
            'documento_id' => $documentoDeB->id,
        ]);

        $this->assertFalse($resultado['encontrado']);
    }

    // -------------------------------------------------------- permissão

    public function test_ferramenta_so_e_oferecida_a_quem_tem_arquivos_visualizar(): void
    {
        $empresa = $this->empresaComPlano();
        $comHabilidade = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        $semHabilidade = $this->usuarioComHabilidades($empresa, []);

        $nomes = fn (User $u) => array_map(fn ($f) => $f->nome(), IaFerramentaRegistro::disponiveisPara($empresa->id, $u));

        $this->assertContains('ler_documento', $nomes($comHabilidade));
        $this->assertNotContains('ler_documento', $nomes($semHabilidade));
    }

    // -------------------------------------------------------- sigilo de pasta (fim-a-fim, via chat)

    private function criarAiConfigPlataforma(): void
    {
        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
    }

    private function h(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function fakeChamadaDeFerramenta(string $ferramenta, string $textoFinal, array $argumentos = []): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push([
                'id' => 'chatcmpl-1', 'model' => 'gpt-4o',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                        'id' => 'call_1', 'type' => 'function',
                        'function' => ['name' => $ferramenta, 'arguments' => json_encode($argumentos)],
                    ]]],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 20],
            ])
            ->push([
                'id' => 'chatcmpl-2', 'model' => 'gpt-4o',
                'choices' => [['message' => ['role' => 'assistant', 'content' => $textoFinal]]],
                'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 15],
            ]),
        ]);
    }

    private function conteudoDaMensagemFerramenta(): array
    {
        $encontrado = null;
        Http::assertSent(function ($request) use (&$encontrado) {
            $mensagemFerramenta = collect($request->data()['messages'] ?? [])->firstWhere('role', 'tool');
            if (!$mensagemFerramenta) {
                return false;
            }
            $encontrado = json_decode((string) $mensagemFerramenta['content'], true);

            return true;
        });
        $this->assertNotNull($encontrado);

        return $encontrado;
    }

    public function test_documento_id_de_pasta_sigilosa_sem_acesso_nao_devolve_texto(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        $documentoSigiloso = $this->documentoComTexto($empresa, 'Texto secreto que não pode vazar.', [
            'titulo' => 'Contrato sigiloso', 'pasta_id' => $pastaSigilosa->id,
        ]);

        $this->fakeChamadaDeFerramenta('ler_documento', 'Não consegui acessar esse documento.', ['documento_id' => $documentoSigiloso->id]);

        $conversaId = $this->postJson('/api/empresa/ia/conversas', [], $this->h($empresa))->json('conversa.id');
        $this->postJson("/api/empresa/ia/conversas/{$conversaId}/mensagens", [
            'conteudo' => 'Leia o documento sigiloso para mim.',
        ], $this->h($empresa))->assertSuccessful();

        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertFalse($conteudo['encontrado']);
        $this->assertArrayNotHasKey('texto', $conteudo);
    }

    public function test_owner_le_documento_de_pasta_sigilosa(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate(['user_id' => $owner->id, 'empresa_id' => $empresa->id, 'is_owner' => true, 'grupo_id' => null, 'ativo' => true]);
        Sanctum::actingAs($owner);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        $documentoSigiloso = $this->documentoComTexto($empresa, 'Texto que o owner pode ler.', [
            'titulo' => 'Contrato sigiloso', 'pasta_id' => $pastaSigilosa->id,
        ]);

        $this->fakeChamadaDeFerramenta('ler_documento', 'Aqui está o conteúdo.', ['documento_id' => $documentoSigiloso->id]);

        $conversaId = $this->postJson('/api/empresa/ia/conversas', [], $this->h($empresa))->json('conversa.id');
        $this->postJson("/api/empresa/ia/conversas/{$conversaId}/mensagens", [
            'conteudo' => 'Leia o documento sigiloso para mim.',
        ], $this->h($empresa))->assertSuccessful();

        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertTrue($conteudo['encontrado']);
        $this->assertSame('Texto que o owner pode ler.', $conteudo['texto']);
    }
}
