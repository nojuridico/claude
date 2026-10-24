<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `AiService::ehModeloDeRaciocinio()` decide o payload: modelo de raciocinio
 * vai com `reasoning_effort` e sem `temperature`; modelo tradicional, o
 * contrario. A deteccao antiga por lista de prefixos (`gpt-5`, `o1`, `o3`,
 * `o4`) nao reconhecia o `gpt-6-luna` -- testado aqui pelo payload que sai,
 * nao pelo metodo protegido.
 */
class AiServiceDeteccaoDeModeloDeRaciocinioTest extends TestCase
{
    use RefreshDatabase;

    public static function modelos(): array
    {
        return [
            'gpt-6-luna' => ['gpt-6-luna', true],
            'gpt-5.6-luna' => ['gpt-5.6-luna', true],
            'gpt-5' => ['gpt-5', true],
            'geracao futura com dois digitos' => ['gpt-10', true],
            'o1-mini' => ['o1-mini', true],
            'o3' => ['o3', true],
            'gpt-4o' => ['gpt-4o', false],
            'gpt-4o-mini' => ['gpt-4o-mini', false],
            'gpt-4.1' => ['gpt-4.1', false],
            'gpt-3.5-turbo' => ['gpt-3.5-turbo', false],
        ];
    }

    #[DataProvider('modelos')]
    public function test_payload_segue_o_tipo_do_modelo(string $modelo, bool $raciocinio): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'model' => $modelo,
        ])]);

        $config = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => $modelo,
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        (new AiService($config))->gerarTexto('Oi');

        Http::assertSent(function ($request) use ($raciocinio) {
            $body = $request->data();
            if ($raciocinio) {
                $this->assertArrayHasKey('reasoning_effort', $body);
                $this->assertArrayNotHasKey('temperature', $body);
            } else {
                $this->assertArrayNotHasKey('reasoning_effort', $body);
                $this->assertArrayHasKey('temperature', $body);
            }

            return true;
        });
    }
}
