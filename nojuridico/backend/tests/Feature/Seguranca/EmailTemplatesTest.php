<?php

namespace Tests\Feature\Seguranca;

use App\Models\EmailTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public static function tiposNovos(): array
    {
        return [
            [EmailTemplate::TIPO_CONFIRMACAO_EMAIL],
            [EmailTemplate::TIPO_EMAIL_CONFIRMADO],
            [EmailTemplate::TIPO_CONTA_BLOQUEADA],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tiposNovos')]
    public function test_tipo_novo_tem_padrao_e_aparece_na_listagem(string $tipo): void
    {
        $this->assertArrayHasKey($tipo, EmailTemplate::TEMPLATES_PADRAO);
        $this->assertArrayHasKey($tipo, EmailTemplate::getTiposDisponiveis());
        $this->assertArrayHasKey($tipo, EmailTemplate::VARIAVEIS);

        $template = EmailTemplate::obterTemplate($tipo);
        $this->assertNotEmpty($template->assunto);
        $this->assertNotEmpty($template->corpo);
    }

    public function test_nenhum_template_usa_a_cor_de_marca_antiga(): void
    {
        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            $texto = $t['corpo'] . $t['assunto'] . ($t['rodape'] ?? '');
            $this->assertStringNotContainsString('#1e3a8a', $texto, "Template {$tipo} ainda usa o azul-marinho antigo");
        }
    }

    public function test_nenhum_gradiente_sem_cor_solida_de_fallback(): void
    {
        // Outlook desktop ignora linear-gradient. Sem background-color antes,
        // o fundo fica transparente e o texto branco some. Os templates atuais
        // usam cor solida, entao a lista de infratores tem de ficar vazia.
        $infratores = [];

        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            if (str_contains($t['corpo'], 'linear-gradient')
                && !str_contains($t['corpo'], 'background-color:#0A05A1')) {
                $infratores[] = $tipo;
            }
        }

        $this->assertSame([], $infratores, 'Templates com gradiente sem cor solida de fallback');
    }

    public function test_todo_template_traz_o_cabecalho_de_marca_do_produto(): void
    {
        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            $this->assertStringContainsString(
                '{{NOME_SISTEMA}}',
                $t['corpo'],
                "Template {$tipo} nao traz o cabecalho de marca do produto"
            );
        }
    }

    public function test_wrapper_nao_imprime_o_nome_da_empresa_cliente(): void
    {
        // A faixa com o nome da empresa cliente quebrava o e-mail: duplicava o
        // cabecalho e dava mais destaque ao cliente que ao proprio produto.
        $blade = file_get_contents(resource_path('views/emails/template-dinamico.blade.php'));

        $this->assertStringNotContainsString('$nomeEmpresa', $blade);
    }

    public function test_templates_nao_contem_aspas_simples(): void
    {
        // TEMPLATES_PADRAO sao strings PHP entre aspas simples.
        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            $this->assertStringNotContainsString("'", $t['corpo'], "Template {$tipo} tem aspa simples no HTML");
        }
    }

    public function test_confirmacao_tem_botao_e_codigo(): void
    {
        $corpo = EmailTemplate::TEMPLATES_PADRAO[EmailTemplate::TIPO_CONFIRMACAO_EMAIL]['corpo'];
        $this->assertStringContainsString('{{URL_CONFIRMACAO}}', $corpo);
        $this->assertStringContainsString('{{CODIGO}}', $corpo);
    }
}
