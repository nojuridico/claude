<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Estas mensagens nascem com texto fixo em ingles dentro do framework e nao
 * passam por lang/, entao so ficam em portugues se forem tratadas na
 * renderizacao. Sem teste, voltam ao ingles na primeira atualizacao do Laravel
 * sem ninguem perceber.
 */
class MensagensEmPortuguesTest extends TestCase
{
    use RefreshDatabase;

    private function semIngles(string $texto): void
    {
        foreach (['Too Many', 'Unauthenticated', 'unauthorized', 'No query results', 'more error'] as $ingles) {
            $this->assertStringNotContainsString($ingles, $texto, "Sobrou texto em inglês: {$ingles}");
        }
    }

    public function test_nao_autenticado_responde_em_portugues(): void
    {
        $r = $this->getJson('/api/me');

        $r->assertStatus(401)->assertJsonPath('codigo', 'nao_autenticado');
        $this->semIngles($r->getContent());
        $this->assertStringContainsString('Entre novamente', $r->json('message'));
    }

    public function test_excesso_de_tentativas_responde_em_portugues(): void
    {
        Cache::flush();

        $resposta = null;
        for ($i = 0; $i < 13; $i++) {
            $resposta = $this->postJson('/api/login', [
                'email' => "naoexiste{$i}@invalido.test",
                'password' => 'x',
            ]);
        }

        $resposta->assertStatus(429)->assertJsonPath('codigo', 'muitas_tentativas');
        $this->semIngles($resposta->getContent());
        $this->assertIsInt($resposta->json('segundos_restantes'));
    }

    public function test_validacao_com_varios_erros_nao_traz_sufixo_em_ingles(): void
    {
        $r = $this->postJson('/api/cadastro', []);

        $r->assertStatus(422);
        $this->semIngles($r->getContent());
        $this->assertStringContainsString('e mais', $r->json('message'));
    }

    public function test_registro_inexistente_nao_vaza_nome_de_classe(): void
    {
        Route::middleware('api')->get('/_teste/inexistente', function () {
            return User::findOrFail(999999);
        });

        $r = $this->getJson('/_teste/inexistente');

        $r->assertStatus(404)->assertJsonPath('codigo', 'nao_encontrado');
        $this->semIngles($r->getContent());
        $this->assertStringNotContainsString('App\\Models\\User', $r->getContent());
    }

    public function test_endereco_inexistente_responde_em_portugues(): void
    {
        $r = $this->getJson('/api/rota-que-nao-existe');

        $r->assertStatus(404)->assertJsonPath('codigo', 'nao_encontrado');
        $this->semIngles($r->getContent());
    }
}
