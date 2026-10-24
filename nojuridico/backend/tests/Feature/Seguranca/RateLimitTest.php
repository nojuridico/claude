<?php

namespace Tests\Feature\Seguranca;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Cache array persiste no processo do PHPUnit; sem limpar, contagens
        // de outros testes vazariam para dentro deste.
        \Illuminate\Support\Facades\Cache::flush();
    }

    public function test_limiters_estao_registrados(): void
    {
        $nomes = ['login', 'cadastro', 'recuperacao-senha', 'verificacao-email', 'cadastro-parte', 'cadastro-parte-upload'];

        foreach ($nomes as $nome) {
            $this->assertNotNull(RateLimiter::limiter($nome), "Limiter {$nome} nao registrado");
        }
    }

    public function test_login_bloqueia_por_ip_apos_muitas_tentativas(): void
    {
        // 11 tentativas do mesmo IP com e-mails diferentes: o limite por conta
        // nao pega, so o limite por IP.
        for ($i = 0; $i < 11; $i++) {
            $resposta = $this->postJson('/api/login', [
                'email' => "pessoa{$i}@exemplo.com",
                'password' => 'x',
            ]);
        }

        $this->assertSame(429, $resposta->getStatusCode());
    }

    /**
     * Cadastro externo de parte: rota PUBLICA, sem `auth:sanctum`, que aceita
     * arquivo de ate 100 MB. Quem tem o token de uma parte podia repetir o
     * envio a vontade -- a unica contencao era o token com expiracao, a
     * whitelist de MIME e o teto por arquivo.
     *
     * O balde que morde e por token, nao por IP: o throttle tem de barrar quem
     * repete o envio da MESMA parte.
     */
    public function test_upload_do_cadastro_externo_bloqueia_o_excesso(): void
    {
        $token = str_repeat('a', 64);

        for ($i = 0; $i < 21; $i++) {
            $resposta = $this->postJson("/api/cadastro-parte/{$token}/upload", [
                'tipo_documento' => 'documento_rg_cnh',
            ]);
        }

        $this->assertSame(429, $resposta->getStatusCode());
    }

    /**
     * A folga e parte do requisito, nao sobra.
     *
     * Do outro lado esta o cliente final: quatro documentos, as vezes
     * reenviando o que falhou no meio do caminho. Um throttle apertado demais
     * quebra cadastro legitimo, o que e pior que o abuso que ele previne.
     */
    public function test_upload_do_cadastro_externo_aguenta_o_reenvio_legitimo(): void
    {
        $token = str_repeat('b', 64);

        // Os 4 documentos do formulario, cada um reenviado ate duas vezes.
        for ($i = 0; $i < 12; $i++) {
            $resposta = $this->postJson("/api/cadastro-parte/{$token}/upload", [
                'tipo_documento' => 'documento_rg_cnh',
            ]);

            $this->assertNotSame(429, $resposta->getStatusCode(), "Envio legitimo #{$i} foi barrado pelo throttle");
        }
    }

    /**
     * O balde do token e do TOKEN -- trocar de IP nao devolve envios.
     *
     * Enquanto o IP entrava na chave junto com o token, o limite valia por par
     * (token, IP): quem ja tinha o token contornava os 20 girando IP, que e
     * proxy ou VPN, exatamente o perfil de quem abusaria. Compor o IP ali nao
     * somava protecao -- o balde por IP, isolado, ja cobre sozinho o caso do
     * IP corporativo compartilhado.
     *
     * Os 21 envios saem de 21 IPs diferentes, um cada: nenhum balde de IP
     * chega perto do proprio limite, entao so o balde do token pode barrar.
     */
    public function test_upload_do_cadastro_externo_compartilha_o_balde_entre_ips(): void
    {
        $token = str_repeat('c', 64);

        for ($i = 1; $i <= 21; $i++) {
            $resposta = $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson("/api/cadastro-parte/{$token}/upload", [
                    'tipo_documento' => 'documento_rg_cnh',
                ]);
        }

        $this->assertSame(429, $resposta->getStatusCode());
    }

    /**
     * O formulario do cadastro externo (leitura e gravacao) tambem tem teto.
     *
     * Nao ha rede por baixo: `bootstrap/app.php` nao registra `throttle:api`,
     * entao sem limiter proprio estas duas rotas publicas ficavam sem limite
     * nenhum -- destoando das vizinhas do mesmo arquivo sem motivo.
     *
     * O balde e um so para as duas: o GET e o POST sao o mesmo cliente
     * preenchendo o mesmo formulario.
     */
    public function test_formulario_do_cadastro_externo_bloqueia_o_excesso(): void
    {
        $token = str_repeat('d', 64);

        for ($i = 0; $i < 30; $i++) {
            $this->getJson("/api/cadastro-parte/{$token}");
        }

        for ($i = 0; $i < 30; $i++) {
            $resposta = $this->postJson("/api/cadastro-parte/{$token}", ['tipo' => 'pf']);
        }

        // 60 chamadas: o cliente final que recarrega a pagina e salva de novo
        // continua passando.
        $this->assertNotSame(429, $resposta->getStatusCode(), 'Uso legitimo do formulario foi barrado');

        $this->assertSame(429, $this->postJson("/api/cadastro-parte/{$token}", ['tipo' => 'pf'])->getStatusCode());
    }
}
