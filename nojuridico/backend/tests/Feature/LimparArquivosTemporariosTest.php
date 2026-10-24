<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * `storage/app/temp` e onde os ZIPs de download em lote (notificacoes,
 * procuracoes, certidoes, documentos) sao montados antes de irem para o
 * navegador. O caminho feliz apaga o arquivo depois do envio
 * (`deleteFileAfterSend`); o caminho infeliz -- processo morto no meio, cliente
 * que desiste do download -- deixa o arquivo em disco para sempre.
 *
 * O que este teste fixa e a fronteira do comando: arquivo VELHO some, arquivo
 * RECENTE fica. Apagar por "esta na pasta" competiria com um download em
 * andamento e entregaria ZIP truncado ao usuario.
 */
class LimparArquivosTemporariosTest extends TestCase
{
    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pasta = storage_path('app/temp');
        File::ensureDirectoryExists($this->pasta);
    }

    private function criarArquivo(string $nome, int $horasDeIdade): string
    {
        $caminho = $this->pasta . '/' . $nome;
        file_put_contents($caminho, 'conteudo');
        touch($caminho, now()->subHours($horasDeIdade)->getTimestamp());

        return $caminho;
    }

    public function test_apaga_o_temporario_velho_e_preserva_o_recente(): void
    {
        $velho = $this->criarArquivo('teste-velho-' . uniqid() . '.zip', 30);
        $recente = $this->criarArquivo('teste-recente-' . uniqid() . '.zip', 2);

        $this->artisan('temporarios:limpar')->assertSuccessful();

        $this->assertFileDoesNotExist($velho);
        $this->assertFileExists($recente);

        @unlink($recente);
    }

    public function test_a_idade_minima_e_configuravel(): void
    {
        $arquivo = $this->criarArquivo('teste-4h-' . uniqid() . '.zip', 4);

        // Com o padrao de 24h ele fica; pedindo 3h, ele sai.
        $this->artisan('temporarios:limpar')->assertSuccessful();
        $this->assertFileExists($arquivo);

        $this->artisan('temporarios:limpar --horas=3')->assertSuccessful();
        $this->assertFileDoesNotExist($arquivo);
    }

    public function test_pasta_inexistente_nao_e_erro(): void
    {
        // Instalacao nova nunca gerou um ZIP: o comando agendado nao pode
        // falhar todo dia por causa disso.
        File::deleteDirectory($this->pasta);

        $this->artisan('temporarios:limpar')->assertSuccessful();
    }
}
