<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\IaConsumo;
use App\Models\IaConversa;
use App\Models\Obrigacao;
use App\Models\Pasta;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fim-a-fim: chat nativo usando o function calling FECHADO para consultar
 * dado real da plataforma (ver App\Services\Ia\Ferramentas). Cobre as duas
 * provas de seguranca que o pedido exigiu -- "usuário de outra empresa não
 * obtém dado" e "usuário sem acesso a pasta sigilosa não vê documento dela
 * na resposta da ferramenta" -- alem do preco em creditos e do rodape
 * `fontes` que o frontend usa.
 *
 * As asserções de sigilo/isolamento inspecionam o CONTEÚDO da mensagem
 * `tool` que este backend manda de volta ao modelo na 2a chamada — é
 * literalmente o texto que "chegaria" à IA, o ponto que a spec pede para
 * nunca vazar dado que o usuário não pode ver.
 */
class ChatComFerramentasTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function empresaComPlano(array $modulos = ['contratos', 'ia']): Empresa
    {
        $this->seq++;

        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Ferramentas {$this->seq}",
            'cnpj' => sprintf('9%d.000.000/0001-00', $this->seq),
            'email' => "ferramentas{$this->seq}@exemplo.test",
        ]);

        $plano = Plano::create([
            'nome' => 'Plano ' . $this->seq, 'valor' => 100, 'duracao' => 30,
            'modulos' => $modulos, 'creditos_ia_mensais' => 1000,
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

    /**
     * Usuario NAO-owner com as habilidades dadas (via grupo). De proposito
     * nao-owner: owner ignora sigilo de pasta (PastaAcessoService::podeAcessar),
     * entao o teste de sigilo precisa de um usuario comum para exercitar a
     * regra de verdade.
     */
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

    private function criarConversa(Empresa $empresa): IaConversa
    {
        $r = $this->postJson('/api/empresa/ia/conversas', [], $this->h($empresa));
        $r->assertCreated();

        return IaConversa::find($r->json('conversa.id'));
    }

    /** 1a resposta pede a ferramenta $ferramenta; 2a devolve o texto final. Duas idas ao provedor. */
    private function fakeChamadaDeFerramenta(string $ferramenta, string $textoFinal, array $argumentos = []): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push([
                'id' => 'chatcmpl-1',
                'model' => 'gpt-4o',
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => $ferramenta, 'arguments' => json_encode($argumentos)],
                        ]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 20],
            ])
            ->push([
                'id' => 'chatcmpl-2',
                'model' => 'gpt-4o',
                'choices' => [['message' => ['role' => 'assistant', 'content' => $textoFinal]]],
                'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 15],
            ]),
        ]);
    }

    /**
     * Acha, entre todas as chamadas HTTP feitas, a que carrega a mensagem
     * `tool` (a 2a ida) e devolve o `content` dela ja decodificado -- ou seja,
     * exatamente o que a ferramenta mandou de volta para o modelo.
     */
    private function conteudoDaMensagemFerramenta(): array
    {
        $encontrado = null;

        Http::assertSent(function ($request) use (&$encontrado) {
            $mensagens = $request->data()['messages'] ?? [];
            $mensagemFerramenta = collect($mensagens)->firstWhere('role', 'tool');

            if (!$mensagemFerramenta) {
                return false;
            }

            $encontrado = json_decode((string) $mensagemFerramenta['content'], true);

            return true;
        });

        $this->assertNotNull($encontrado, 'Nenhuma chamada HTTP continha uma mensagem "tool" com o resultado da ferramenta.');

        return $encontrado;
    }

    // ---------------------------------------------------------- fidelidade / preco

    public function test_ferramenta_e_chamada_gasta_o_dobro_de_credito_e_grava_a_fonte_consultada(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Doc 1', 'status' => 'rascunho']);
        Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Doc 2', 'status' => 'rascunho']);
        Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Doc 3', 'status' => 'rascunho']);

        $this->fakeChamadaDeFerramenta('consultar_documentos', 'Você tem 3 documentos cadastrados.');

        $conversa = $this->criarConversa($empresa);
        $saldoAntes = IaCreditoService::saldo($empresa->id);

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Quantos documentos temos?',
        ], $this->h($empresa));

        $r->assertSuccessful();
        $this->assertSame('Você tem 3 documentos cadastrados.', $r->json('mensagem_assistente.conteudo'));
        $this->assertSame(['consultar_documentos'], $r->json('mensagem_assistente.fontes'));
        // chat_com_ferramentas custa o DOBRO de chat (2, nao 1) — config/ia.php.
        $this->assertSame($saldoAntes - 2, $r->json('saldo'));

        $consumo = IaConsumo::where('empresa_id', $empresa->id)->where('acao', 'chat_com_ferramentas')->first();
        $this->assertNotNull($consumo);
        $this->assertSame(2, $consumo->creditos);
        // Soma das DUAS idas ao provedor (300+400 entrada, 20+15 saida) — o
        // gasto real, usado para medir margem em custo_centavos.
        $this->assertSame(700, $consumo->tokens_entrada);
        $this->assertSame(35, $consumo->tokens_saida);

        Http::assertSentCount(2);
    }

    /**
     * Item 6 do pedido "IA que busca/lê documentos, múltiplas rodadas": os
     * `documentos_referenciados` que `IaFerramentaRegistro::executar()`
     * devolve (consumidos pela closure `$executarFerramenta` do
     * `IaChatController`) precisam se acumular em TODAS as rodadas de
     * ferramenta desta conversa, não só na primeira -- exatamente como
     * `fontes` já cobre no teste acima. Duas chamadas de `ler_documento`,
     * em DUAS rodadas diferentes, sobre DOIS documentos diferentes: os dois
     * ids têm que aparecer em `fontes_documentos`, não só o da 1a rodada.
     *
     * (Antes desta mudança, `AiService::conversarComFerramentas` fazia no
     * máximo DUAS idas -- a 2a já sem `tools` -- então uma 3a ida como esta
     * simplesmente não existia; este teste teria sido impossível de escrever
     * antes, o que por si só evidencia que o controller nunca precisou de
     * ajuste: ele já delega para o executor a cada chamada, seja qual for a
     * rodada.)
     */
    public function test_ferramenta_chamada_em_duas_rodadas_diferentes_acumula_fontes_e_documentos_referenciados(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        $docA = Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Contrato A', 'status' => 'rascunho']);
        $docB = Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Contrato B', 'status' => 'rascunho']);

        DocumentoTexto::forceCreate([
            'documento_id' => $docA->id, 'empresa_id' => $empresa->id,
            'texto' => 'Cláusula 1: texto do contrato A.', 'status' => DocumentoTexto::STATUS_PRONTO,
        ]);
        DocumentoTexto::forceCreate([
            'documento_id' => $docB->id, 'empresa_id' => $empresa->id,
            'texto' => 'Cláusula 1: texto do contrato B.', 'status' => DocumentoTexto::STATUS_PRONTO,
        ]);

        // 1a rodada pede ler_documento(A), 2a rodada pede ler_documento(B),
        // 3a rodada responde em texto -- 3 idas ao todo.
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push([
                'id' => 'chatcmpl-1', 'model' => 'gpt-4o',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                        'id' => 'call_1', 'type' => 'function',
                        'function' => ['name' => 'ler_documento', 'arguments' => json_encode(['documento_id' => $docA->id])],
                    ]]],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10],
            ])
            ->push([
                'id' => 'chatcmpl-2', 'model' => 'gpt-4o',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                        'id' => 'call_2', 'type' => 'function',
                        'function' => ['name' => 'ler_documento', 'arguments' => json_encode(['documento_id' => $docB->id])],
                    ]]],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 150, 'completion_tokens' => 12],
            ])
            ->push([
                'id' => 'chatcmpl-3', 'model' => 'gpt-4o',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Os dois contratos têm a mesma cláusula 1.']]],
                'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 20],
            ]),
        ]);

        $conversa = $this->criarConversa($empresa);

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Compare a cláusula 1 dos contratos A e B',
        ], $this->h($empresa));

        $r->assertSuccessful();
        $this->assertSame('Os dois contratos têm a mesma cláusula 1.', $r->json('mensagem_assistente.conteudo'));
        $this->assertSame(['ler_documento'], $r->json('mensagem_assistente.fontes'));

        $documentosReferenciados = collect($r->json('mensagem_assistente.fontes_documentos'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$docA->id, $docB->id], $documentosReferenciados);

        // Preco fixo (2 creditos) mesmo com 3 idas em vez de 2 -- ver
        // comentario de chat_com_ferramentas em config/ia.php.
        $consumo = IaConsumo::where('empresa_id', $empresa->id)->where('acao', 'chat_com_ferramentas')->first();
        $this->assertSame(2, $consumo->creditos);
        // Soma das TRES idas ao provedor.
        $this->assertSame(100 + 150 + 200, $consumo->tokens_entrada);
        $this->assertSame(10 + 12 + 20, $consumo->tokens_saida);

        Http::assertSentCount(3);
    }

    public function test_sem_ferramenta_disponivel_usa_chat_simples_no_preco_normal(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano(['ia']); // sem 'contratos' nem 'societario'
        $user = $this->usuarioComHabilidades($empresa, []); // nenhuma habilidade
        Sanctum::actingAs($user);

        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Oi! Como posso ajudar?']]],
            'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10],
            'model' => 'gpt-4o',
        ])]);

        $conversa = $this->criarConversa($empresa);
        $saldoAntes = IaCreditoService::saldo($empresa->id);

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Oi',
        ], $this->h($empresa));

        $r->assertSuccessful();
        $this->assertNull($r->json('mensagem_assistente.fontes'));
        $this->assertSame($saldoAntes - 1, $r->json('saldo'));
        $this->assertSame(1, IaConsumo::where('empresa_id', $empresa->id)->where('acao', 'chat')->count());
        $this->assertSame(0, IaConsumo::where('empresa_id', $empresa->id)->where('acao', 'chat_com_ferramentas')->count());

        // Uma unica ida ao provedor: sem ferramenta oferecida, nao ha por que
        // haver uma 2a chamada.
        Http::assertSentCount(1);
    }

    // ---------------------------------------------------------- isolamento por empresa

    public function test_usuario_de_outra_empresa_nao_obtem_dado_desta_empresa(): void
    {
        $this->criarAiConfigPlataforma();
        $empresaA = $this->empresaComPlano();
        $empresaB = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresaA, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        Documento::forceCreate(['empresa_id' => $empresaA->id, 'titulo' => 'Doc de A', 'status' => 'rascunho']);
        Documento::forceCreate(['empresa_id' => $empresaB->id, 'titulo' => 'Doc de B 1', 'status' => 'rascunho']);
        Documento::forceCreate(['empresa_id' => $empresaB->id, 'titulo' => 'Doc de B 2', 'status' => 'rascunho']);

        $this->fakeChamadaDeFerramenta('consultar_documentos', 'Você tem 1 documento.');
        $conversa = $this->criarConversa($empresaA);

        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Quantos documentos temos?',
        ], $this->h($empresaA))->assertSuccessful();

        // O que a ferramenta mandou ao modelo so pode contar o documento de A
        // -- os 2 documentos de B nunca aparecem, mesmo existindo no banco.
        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertSame(1, $conteudo['total_encontrado']);
    }

    // ---------------------------------------------------------- sigilo de pasta

    public function test_usuario_sem_acesso_a_pasta_sigilosa_nao_ve_documento_dela_na_resposta_da_ferramenta(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        // Documento sigiloso: usuario NAO tem pasta_acessos para esta pasta.
        Documento::forceCreate([
            'empresa_id' => $empresa->id, 'pasta_id' => $pastaSigilosa->id,
            'titulo' => 'Contrato sigiloso', 'status' => 'rascunho',
        ]);
        Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Contrato visível 1', 'status' => 'rascunho']);
        Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Contrato visível 2', 'status' => 'rascunho']);

        $this->fakeChamadaDeFerramenta('consultar_documentos', 'Você tem 2 documentos visíveis.');
        $conversa = $this->criarConversa($empresa);

        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Quantos documentos temos?',
        ], $this->h($empresa))->assertSuccessful();

        // 2, nao 3: o documento da pasta sigilosa nunca chega a ser contado
        // na ferramenta, entao nunca chega ao modelo.
        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertSame(2, $conteudo['total_encontrado']);
    }

    public function test_usuario_sem_acesso_a_pasta_sigilosa_nao_ve_prazo_do_documento_sigiloso(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        $docSigiloso = Documento::forceCreate([
            'empresa_id' => $empresa->id, 'pasta_id' => $pastaSigilosa->id,
            'titulo' => 'Contrato sigiloso', 'status' => 'rascunho',
        ]);
        $docVisivel = Documento::forceCreate(['empresa_id' => $empresa->id, 'titulo' => 'Contrato visível', 'status' => 'rascunho']);

        Obrigacao::create([
            'empresa_id' => $empresa->id, 'documento_id' => $docSigiloso->id,
            'descricao' => 'Prazo do contrato sigiloso', 'data_validade' => now()->addDays(5),
        ]);
        Obrigacao::create([
            'empresa_id' => $empresa->id, 'documento_id' => $docVisivel->id,
            'descricao' => 'Prazo do contrato visível', 'data_validade' => now()->addDays(5),
        ]);

        $this->fakeChamadaDeFerramenta('consultar_prazos', 'Você tem 1 prazo vencendo em breve.');
        $conversa = $this->criarConversa($empresa);

        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Quais prazos vencem essa semana?',
        ], $this->h($empresa))->assertSuccessful();

        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertSame(1, $conteudo['total_encontrado']);
        $this->assertSame('Prazo do contrato visível', $conteudo['prazos'][0]['descricao']);
    }

    public function test_owner_tem_acesso_a_pasta_sigilosa_e_documento_aparece_na_contagem(): void
    {
        // Contraste com o teste anterior: owner ignora sigilo de pasta
        // (PastaAcessoService::podeAcessar), entao o mesmo documento que
        // sumiu para o usuario comum aparece para o dono da empresa.
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $owner->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($owner);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        Documento::forceCreate([
            'empresa_id' => $empresa->id, 'pasta_id' => $pastaSigilosa->id,
            'titulo' => 'Contrato sigiloso', 'status' => 'rascunho',
        ]);

        $this->fakeChamadaDeFerramenta('consultar_documentos', 'Você tem 1 documento.');
        $conversa = $this->criarConversa($empresa);

        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Quantos documentos temos?',
        ], $this->h($empresa))->assertSuccessful();

        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertSame(1, $conteudo['total_encontrado']);
    }
}
