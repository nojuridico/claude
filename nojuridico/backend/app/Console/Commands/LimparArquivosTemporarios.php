<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Varre `storage/app/temp` -- a area onde os ZIPs de download em lote
 * (notificacoes extrajudiciais, procuracoes, certidoes, documentos) sao
 * montados antes de irem para o navegador.
 *
 * No caminho feliz o proprio download apaga o arquivo depois de enviado
 * (`deleteFileAfterSend`). No caminho infeliz -- processo morto no meio da
 * montagem, cliente que fecha a aba, erro depois do `close()` -- o ZIP fica em
 * disco para sempre, e ninguem volta para limpar. Um lote de 50 notificacoes
 * com documento e laudo passa fácil de uma centena de MB por tentativa.
 *
 * A IDADE MINIMA e o ponto do comando, nao um detalhe: apagar "tudo que esta
 * na pasta" competiria com um download sendo montado neste instante e
 * entregaria ZIP truncado ao usuario. So sai o que e velho demais para ainda
 * estar em uso.
 */
class LimparArquivosTemporarios extends Command
{
    protected $signature = 'temporarios:limpar
                            {--horas=24 : Idade mínima, em horas, para um arquivo temporário ser apagado}';

    protected $description = 'Apaga os arquivos antigos de storage/app/temp (ZIPs de download em lote abandonados)';

    public function handle(): int
    {
        $pasta = storage_path('app/temp');

        // Instalacao que nunca gerou um ZIP nao tem a pasta -- e isso nao pode
        // fazer o comando agendado falhar todo dia.
        if (!is_dir($pasta)) {
            $this->info('Nada a limpar: storage/app/temp não existe.');

            return self::SUCCESS;
        }

        $horas = max(1, (int) $this->option('horas'));
        $limite = now()->subHours($horas)->getTimestamp();

        $apagados = 0;
        $bytes = 0;
        $falhas = 0;

        foreach (glob($pasta . '/*') ?: [] as $caminho) {
            if (!is_file($caminho)) {
                continue;
            }

            $modificadoEm = @filemtime($caminho);
            if ($modificadoEm === false || $modificadoEm > $limite) {
                continue;
            }

            $tamanho = @filesize($caminho) ?: 0;
            if (@unlink($caminho)) {
                $apagados++;
                $bytes += $tamanho;
            } else {
                // Arquivo sem permissao ou em uso: registra e segue -- um
                // arquivo problematico nao pode impedir a limpeza dos outros.
                $falhas++;
                Log::warning('Limpeza de temporarios: nao foi possivel apagar', ['arquivo' => $caminho]);
            }
        }

        $this->info("Temporários apagados: {$apagados} (" . round($bytes / 1048576, 2) . ' MB), com mais de ' . $horas . 'h.');
        if ($falhas > 0) {
            $this->warn("Não foi possível apagar {$falhas} arquivo(s) -- ver o log.");
        }

        return self::SUCCESS;
    }
}
