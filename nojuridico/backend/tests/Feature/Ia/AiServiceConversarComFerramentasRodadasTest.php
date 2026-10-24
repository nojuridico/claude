<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cobre a reescrita de `AiService::callOpenAIChatComFerramentas` para
 * MULTIPLAS rodadas de ferramenta (ate `AiService::MAX_RODADAS_FERRAMENTAS`,
 * mais uma ida final forcada) -- o desenho antigo (no maximo DUAS idas, a 2a
 * sempre sem `tools`) causou um defeito confirmado em staging: perguntado
 * sobre o valor do "auxílio home office" num documento, o modelo pedia
 * `buscar_em_documentos`, encontrava o documento certo, mas a 2a ida (ja sem
 * `tools`, como o desenho antigo forcava) caia no meio do fluxo de DUAS
 * ferramentas que a spec ensina (buscar, DEPOIS ler para confirmar) -- o
 * modelo queria pedir `ler_documento` e nao podia, entao devolvia "vou
 * confirmar antes de prosseguir" em vez do valor (R$ 200) que estava no
 * texto do documento.
 *
 * Testes aqui chamam `AiService::conversarComFerramentas()` DIRETO (sem
 * passar pelo IaChatController/IaExecutor) para controlar com precisao o
 * numero de rodadas, o conteudo de cada resposta fake e o tamanho do
 * resultado de ferramenta -- o mesmo padrao de `RespostaIATest`.
 */
class AiServiceConversarComFerramentasRodadasTest extends TestCase
{
    use RefreshDatabase;

    private function config(string $modelo = 'gpt-5.6-luna'): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => $modelo,
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096,
            'temperature' => 0.7,
        ]);
    }

    /** @return array<int, array{name: string, description: string, parameters: array<string, mixed>}> */
    private function ferramentasDeDocumento(): array
    {
        return [
            [
                'name' => 'buscar_em_documentos',
                'description' => 'Busca candidatos por palavra-chave.',
                'parameters' => ['type' => 'object', 'properties' => ['termos' => ['type' => 'string']], 'required' => ['termos']],
            ],
            [
                'name' => 'ler_documento',
                'description' => 'Le o texto de um documento.',
                'parameters' => ['type' => 'object', 'properties' => ['documento_id' => ['type' => 'integer']], 'required' => ['documento_id']],
            ],
        ];
    }

    /** Resposta fake do provedor pedindo UMA chamada de ferramenta. */
    private function respostaPedindoFerramenta(string $ferramenta, array $argumentos, string $callId, array $usage = ['prompt_tokens' => 100, 'completion_tokens' => 10]): array
    {
        return [
            'id' => 'chatcmpl-' . $callId,
            'model' => 'gpt-5.6-luna',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => $callId,
                        'type' => 'function',
                        'function' => ['name' => $ferramenta, 'arguments' => json_encode($argumentos)],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => $usage,
        ];
    }

    /** Resposta fake do provedor respondendo em texto (sem tool_calls). */
    private function respostaEmTexto(string $texto, array $usage = ['prompt_tokens' => 200, 'completion_tokens' => 30]): array
    {
        return [
            'id' => 'chatcmpl-texto',
            'model' => 'gpt-5.6-luna',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => $texto],
                'finish_reason' => 'stop',
            ]],
            'usage' => $usage,
        ];
    }

    /**
     * Acha, entre as chamadas HTTP registradas (em ORDEM), o payload da
     * chamada de indice `$posicao` (0-based) -- para inspecionar campos como
     * `tools`/`messages` de uma ida especifica (ex.: a ultima).
     */
    private function payloadDaChamada(int $posicao): array
    {
        $gravadas = Http::recorded()->values();
        $this->assertTrue($gravadas->count() > $posicao, "Esperava pelo menos " . ($posicao + 1) . " chamada(s) HTTP, houve {$gravadas->count()}.");

        return $gravadas[$posicao][0]->data();
    }

    // ---------------------------------------------------------- cenario do defeito

    public function test_busca_depois_leitura_depois_texto_sao_tres_idas_com_as_duas_ferramentas_nas_fontes(): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'auxílio home office'], 'call_1'))
            ->push($this->respostaPedindoFerramenta('ler_documento', ['documento_id' => 42], 'call_2'))
            ->push($this->respostaEmTexto('O auxílio home office é de R$ 200, conforme a Side Letter.')),
        ]);

        $chamadas = [];
        $executor = function (string $nome, array $argumentos) use (&$chamadas) {
            $chamadas[] = $nome;

            if ($nome === 'buscar_em_documentos') {
                return ['total_candidatos' => 1, 'candidatos' => [['documento_id' => 42, 'trecho' => 'auxílio home office']]];
            }

            return ['encontrado' => true, 'documento_id' => 42, 'texto' => 'Cláusula 5: o auxílio home office é de R$ 200 mensais.'];
        };

        $r = (new AiService($this->config()))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Algum documento trata de auxílio home office? Qual o valor?']],
            'system',
            $this->ferramentasDeDocumento(),
            $executor
        );

        $this->assertSame('O auxílio home office é de R$ 200, conforme a Side Letter.', $r->texto);
        $this->assertSame(['buscar_em_documentos', 'ler_documento'], $r->fontesConsultadas);
        $this->assertSame(['buscar_em_documentos', 'ler_documento'], $chamadas);
        Http::assertSentCount(3);
    }

    /**
     * Recusa real da OpenAI no staging, que a API simulada nunca reproduziria:
     * "Function tools with reasoning_effort are not supported for
     * gpt-5.6-luna in /v1/chat/completions ... set reasoning_effort to
     * 'none'". Toda ida do loop — com `tools` e a final forçada, que ainda
     * carrega mensagens de ferramenta no histórico — tem que ir com `none`.
     */
    public function test_modelo_de_raciocinio_vai_com_reasoning_effort_none_em_todas_as_idas_com_ferramentas(): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'multa'], 'call_1'))
            ->push($this->respostaPedindoFerramenta('ler_documento', ['documento_id' => 42], 'call_2'))
            ->push($this->respostaPedindoFerramenta('ler_documento', ['documento_id' => 43], 'call_3'))
            ->push($this->respostaEmTexto('Resposta final.')),
        ]);

        (new AiService($this->config()))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Algum contrato prevê multa?']],
            'system',
            $this->ferramentasDeDocumento(),
            fn (string $nome, array $argumentos) => ['ok' => true]
        );

        Http::assertSentCount(4);
        foreach (range(0, 3) as $ida) {
            $this->assertSame('none', $this->payloadDaChamada($ida)['reasoning_effort'] ?? null, "A ida {$ida} foi sem reasoning_effort=none.");
        }
        $this->assertArrayNotHasKey('tools', $this->payloadDaChamada(3), 'A ida final forçada não pode levar tools.');
    }

    /** O `gpt-6-luna` tem a mesma restricao do 5.6 no chat completions. */
    public function test_gpt6_luna_tambem_vai_com_reasoning_effort_none_nas_idas_com_ferramentas(): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'multa'], 'call_1'))
            ->push($this->respostaEmTexto('Resposta final.')),
        ]);

        (new AiService($this->config('gpt-6-luna')))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Algum contrato prevê multa?']],
            'system',
            $this->ferramentasDeDocumento(),
            fn (string $nome, array $argumentos) => ['ok' => true]
        );

        Http::assertSentCount(2);
        foreach (range(0, 1) as $ida) {
            $payload = $this->payloadDaChamada($ida);
            $this->assertSame('gpt-6-luna', $payload['model']);
            $this->assertSame('none', $payload['reasoning_effort'] ?? null, "A ida {$ida} foi sem reasoning_effort=none.");
            $this->assertArrayNotHasKey('temperature', $payload);
        }
    }

    public function test_modelo_que_responde_direto_sem_ferramenta_continua_sendo_uma_ida_so(): void
    {
        Http::fake(['*/chat/completions' => Http::response($this->respostaEmTexto('Oi! Como posso ajudar?'))]);

        $r = (new AiService($this->config()))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Oi']],
            'system',
            $this->ferramentasDeDocumento(),
            fn () => $this->fail('Nenhuma ferramenta deveria ser executada.')
        );

        $this->assertSame('Oi! Como posso ajudar?', $r->texto);
        $this->assertSame([], $r->fontesConsultadas);
        Http::assertSentCount(1);
    }

    // ---------------------------------------------------------- teto de rodadas

    public function test_teto_de_rodadas_atingido_forca_ida_final_sem_tools_com_instrucao(): void
    {
        // Modelo pede a MESMA ferramenta em todas as MAX_RODADAS_FERRAMENTAS
        // (3) rodadas -- nunca responde em texto sozinho -- entao a 4a ida
        // tem que ser a forcada, sem `tools`.
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'a'], 'call_1'))
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'b'], 'call_2'))
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'c'], 'call_3'))
            ->push($this->respostaEmTexto('Não encontrei uma confirmação definitiva, mas veja o que já levantei.')),
        ]);

        $r = (new AiService($this->config()))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Pergunta difícil']],
            'system',
            $this->ferramentasDeDocumento(),
            fn (string $nome, array $args) => ['total_candidatos' => 0, 'candidatos' => []]
        );

        Http::assertSentCount(4);
        $this->assertSame('Não encontrei uma confirmação definitiva, mas veja o que já levantei.', $r->texto);

        // A 4a (ultima) chamada nao oferece `tools` -- e a ida forcada.
        $payloadFinal = $this->payloadDaChamada(3);
        $this->assertArrayNotHasKey('tools', $payloadFinal);

        // ... e carrega a instrucao curta pedindo resposta AGORA, sem
        // prometer acao futura -- exatamente o comportamento que faltava no
        // defeito original ("vou confirmar antes de prosseguir").
        $mensagens = $payloadFinal['messages'] ?? [];
        $ultimaMensagem = end($mensagens);
        $this->assertSame('system', $ultimaMensagem['role'] ?? null);
        $this->assertStringContainsString('Responda AGORA', $ultimaMensagem['content'] ?? '');
    }

    // ---------------------------------------------------------- orcamento de caracteres

    public function test_orcamento_de_caracteres_estourado_intercepta_a_proxima_ferramenta_e_termina_com_texto(): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push($this->respostaPedindoFerramenta('ler_documento', ['documento_id' => 1], 'call_1'))
            ->push($this->respostaPedindoFerramenta('ler_documento', ['documento_id' => 2], 'call_2'))
            ->push($this->respostaEmTexto('Com base no que consegui ler, seguem as informações disponíveis.')),
        ]);

        $execucoesReais = 0;
        // 650.000 caracteres no PRIMEIRO resultado -- ja estoura, sozinho, o
        // teto de 600.000 (AiService::ORCAMENTO_CARACTERES_FERRAMENTAS).
        $textoGrande = str_repeat('a', 650_000);

        $executor = function (string $nome, array $argumentos) use (&$execucoesReais, $textoGrande) {
            $execucoesReais++;

            return ['encontrado' => true, 'texto' => $textoGrande];
        };

        $r = (new AiService($this->config()))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Leia dois documentos grandes']],
            'system',
            $this->ferramentasDeDocumento(),
            $executor
        );

        // So a 1a chamada de ferramenta realmente executou -- a 2a foi
        // interceptada pelo orcamento, sem chegar a chamar o executor.
        $this->assertSame(1, $execucoesReais);
        $this->assertSame(['ler_documento'], $r->fontesConsultadas);
        $this->assertSame('Com base no que consegui ler, seguem as informações disponíveis.', $r->texto);

        // 3 idas: 1a executa a ferramenta (estoura o orcamento), 2a pede
        // outra ferramenta (interceptada) e ja forca a ida final, 3a e a
        // final sem `tools`.
        Http::assertSentCount(3);

        $payloadFinal = $this->payloadDaChamada(2);
        $this->assertArrayNotHasKey('tools', $payloadFinal);

        // O conteudo mandado ao modelo na chamada de ferramenta que veio
        // DEPOIS de estourar o orcamento precisa dizer que ele acabou -- e o
        // aviso que substitui o resultado de verdade. So aparece no payload
        // da IDA FINAL (a 3a, forcada): e ela quem carrega, no historico
        // `messages`, a mensagem `tool` que a 2a rodada gerou.
        $mensagensDaIdaFinal = $payloadFinal['messages'] ?? [];
        $mensagensTool = array_values(array_filter($mensagensDaIdaFinal, fn ($m) => ($m['role'] ?? null) === 'tool'));
        $ultimoAvisoDeFerramenta = json_decode((string) end($mensagensTool)['content'], true);
        $this->assertTrue($ultimoAvisoDeFerramenta['orcamento_excedido'] ?? false);
    }

    // ---------------------------------------------------------- tokens somados

    public function test_tokens_de_todas_as_idas_sao_somados(): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push($this->respostaPedindoFerramenta('buscar_em_documentos', ['termos' => 'x'], 'call_1', [
                'prompt_tokens' => 100, 'completion_tokens' => 10,
                'prompt_tokens_details' => ['cached_tokens' => 5],
                'completion_tokens_details' => ['reasoning_tokens' => 2],
            ]))
            ->push($this->respostaPedindoFerramenta('ler_documento', ['documento_id' => 1], 'call_2', [
                'prompt_tokens' => 200, 'completion_tokens' => 20,
                'prompt_tokens_details' => ['cached_tokens' => 15],
                'completion_tokens_details' => ['reasoning_tokens' => 4],
            ]))
            ->push($this->respostaEmTexto('Resposta final confirmada.', [
                'prompt_tokens' => 300, 'completion_tokens' => 30,
                'prompt_tokens_details' => ['cached_tokens' => 25],
                'completion_tokens_details' => ['reasoning_tokens' => 6],
            ])),
        ]);

        $r = (new AiService($this->config()))->conversarComFerramentas(
            [['role' => 'user', 'content' => 'Pergunta']],
            'system',
            $this->ferramentasDeDocumento(),
            fn (string $nome, array $args) => ['ok' => true]
        );

        $this->assertTrue($r->medicaoDoProvedor);
        $this->assertSame(100 + 200 + 300, $r->tokensEntrada);
        $this->assertSame(10 + 20 + 30, $r->tokensSaida);
        $this->assertSame(5 + 15 + 25, $r->tokensCacheEntrada);
        $this->assertSame(2 + 4 + 6, $r->tokensRaciocinio);
    }
}
