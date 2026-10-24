<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Services\AiService;
use App\Services\Ia\RespostaIA;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RespostaIATest extends TestCase
{
    use RefreshDatabase;

    private function config(): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096,
            'temperature' => 0.7,
        ]);
    }

    public function test_gerar_texto_devolve_texto_e_consumo(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Contrato gerado.']]],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 340, 'total_tokens' => 460],
            'model' => 'gpt-4o-2024-08-06',
        ])]);

        $r = (new AiService($this->config()))->gerarTexto('Gere um contrato', 'Você é jurídico');

        $this->assertInstanceOf(RespostaIA::class, $r);
        $this->assertSame('Contrato gerado.', $r->texto);
        $this->assertSame(120, $r->tokensEntrada);
        $this->assertSame(340, $r->tokensSaida);
        $this->assertSame(460, $r->totalTokens());
        $this->assertTrue($r->medicaoDoProvedor);
    }

    public function test_resposta_sem_usage_marca_medicao_estimada(): void
    {
        // Se o usage nao vier e gravarmos zero, a NoJuridico paga a OpenAI e
        // nao debita ninguem. Estimar e marcar e melhor que zero silencioso.
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Resposta curta.']]],
        ])]);

        $r = (new AiService($this->config()))->gerarTexto('Oi');

        $this->assertFalse($r->medicaoDoProvedor);
        $this->assertGreaterThan(0, $r->totalTokens(), 'estimativa nunca pode ser zero');
    }

    public function test_erro_do_provedor_continua_lancando(): void
    {
        Http::fake(['*/chat/completions' => Http::response(['error' => 'nope'], 500)]);

        $this->expectException(\RuntimeException::class);
        (new AiService($this->config()))->gerarTexto('Oi');
    }

    public function test_o_modelo_usado_vem_na_resposta(): void
    {
        // Necessario para conciliar custo quando o modelo mudar.
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'x']]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
            'model' => 'gpt-4o-mini',
        ])]);

        $this->assertSame('gpt-4o-mini', (new AiService($this->config()))->gerarTexto('Oi')->modelo);
    }

    // --------------------------------------------------- Luna (modelo de raciocinio)

    private function configLuna(): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-5.6-luna',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096,
            'temperature' => 0.7,
        ]);
    }

    /**
     * Modelo de raciocinio (prefixo `gpt-5`, `o1`, `o3`, `o4` -- ver
     * `AiService::ehModeloDeRaciocinio`): a API da OpenAI recusa
     * `temperature` fora do padrao nesses modelos, entao o payload nao pode
     * mandar a chave. `reasoning_effort` entra no lugar, com o padrao `low`
     * quando a acao nao tem entrada em `config/ia.php`
     * (`reasoning_effort_por_acao`).
     */
    public function test_modelo_de_raciocinio_nao_manda_temperature_e_manda_reasoning_effort_low_por_padrao(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'model' => 'gpt-5.6-luna',
        ])]);

        (new AiService($this->configLuna()))->gerarTexto('Oi');

        Http::assertSent(function ($request) {
            $body = $request->data();
            $this->assertArrayNotHasKey('temperature', $body, 'modelo de raciocinio nao aceita temperature');
            $this->assertSame('low', $body['reasoning_effort'] ?? null);
            $this->assertArrayHasKey('max_completion_tokens', $body);
            $this->assertArrayNotHasKey('max_tokens', $body, 'max_tokens e o nome legado — so max_completion_tokens deve ser enviado');

            return true;
        });
    }

    /**
     * O nome legado `max_tokens` some do payload em QUALQUER modelo -- a
     * troca por `max_completion_tokens` nao e condicionada a raciocinio, e o
     * gpt-4o continua recebendo `temperature` normalmente (reversibilidade:
     * so o nome do modelo muda para voltar ao comportamento antigo).
     */
    public function test_modelo_tradicional_continua_mandando_temperature_e_tambem_usa_max_completion_tokens(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'ok']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'model' => 'gpt-4o',
        ])]);

        (new AiService($this->config()))->gerarTexto('Oi');

        Http::assertSent(function ($request) {
            $body = $request->data();
            $this->assertSame(0.7, $body['temperature']);
            $this->assertArrayNotHasKey('reasoning_effort', $body, 'modelo tradicional nao usa reasoning_effort');
            $this->assertArrayHasKey('max_completion_tokens', $body);
            $this->assertArrayNotHasKey('max_tokens', $body);

            return true;
        });
    }

    /**
     * `reasoning_effort_por_acao` (config/ia.php) permite `medium` nas duas
     * acoes societarias que redigem/conferem documento -- a acao vem de
     * `paraAcao()`, o mesmo mecanismo que `IaExecutor` usa em toda chamada
     * real.
     */
    public function test_reasoning_effort_vem_de_config_por_acao(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'ok']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'model' => 'gpt-5.6-luna',
        ])]);

        $this->assertSame('medium', config('ia.reasoning_effort_por_acao.societario_gerar_alteracao'));

        (new AiService($this->configLuna()))
            ->paraAcao('societario_gerar_alteracao')
            ->gerarTexto('Oi');

        Http::assertSent(fn ($request) => ($request->data()['reasoning_effort'] ?? null) === 'medium');
    }

    /**
     * `usage.prompt_tokens_details.cached_tokens` e
     * `usage.completion_tokens_details.reasoning_tokens` (so no Luna) sao
     * extraidos para `RespostaIA` -- usados na margem
     * (`IaCreditoServiceTest::test_custo_em_centavos_usa_preco_de_cache_
     * quando_informado`) e no diagnostico `ia:testar-modelo`.
     */
    public function test_uso_detalhado_do_luna_e_extraido_para_a_resposta(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => 1000,
                'completion_tokens' => 500,
                'prompt_tokens_details' => ['cached_tokens' => 400],
                'completion_tokens_details' => ['reasoning_tokens' => 120],
            ],
            'model' => 'gpt-5.6-luna',
        ])]);

        $r = (new AiService($this->configLuna()))->gerarTexto('Oi');

        $this->assertSame(400, $r->tokensCacheEntrada);
        $this->assertSame(120, $r->tokensRaciocinio);
        $this->assertSame('stop', $r->finishReason);
    }

    public function test_sem_detalhe_de_uso_os_campos_novos_ficam_null(): void
    {
        // gpt-4o (ou qualquer resposta sem os blocos `*_details`): os campos
        // novos ficam null, nao zero -- zero afirmaria "sem cache/raciocinio
        // de verdade", que e mais forte do que "o provedor nao informou".
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'ok']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'model' => 'gpt-4o',
        ])]);

        $r = (new AiService($this->config()))->gerarTexto('Oi');

        $this->assertNull($r->tokensCacheEntrada);
        $this->assertNull($r->tokensRaciocinio);
    }
}
