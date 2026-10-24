<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Motor de obrigacoes societarias — 06:30, UMA HORA ANTES dos alertas.
// A ordem importa: a obrigacao da competencia nova precisa existir antes de
// `societario:alertar-obrigacoes` poder avisar alguem sobre ela. O comando e
// idempotente (chave `sociedade + tipo + competencia`), entao repetir nao
// duplica — o withoutOverlapping aqui e por custo, nao por correcao.
Schedule::command('societario:gerar-obrigacoes')->dailyAt('06:30')->withoutOverlapping();

// Disparar criacao das notificacoes (sem email) — 07:30 diariamente
// withoutOverlapping evita que o mesmo alerta/digest rode 2x (ex: cron duplicado
// no servidor ou execucao anterior ainda em andamento), o que gerava emails duplicados.
Schedule::command('procuracoes:alertar-vencimento')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('obrigacoes:alertar-vencimento')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('certidoes:alertar-vencimento')->dailyAt('07:30')->withoutOverlapping();
// Obrigacoes societarias: uma hora depois do motor (06:30) que as cria.
Schedule::command('societario:alertar-obrigacoes')->dailyAt('07:30')->withoutOverlapping();
// Prazos de notificacao extrajudicial: mesmo horario dos demais alertas, para
// cair no digest das 08:00 do mesmo dia.
Schedule::command('notificacoes-extrajudiciais:alertar-prazos')->dailyAt('07:30')->withoutOverlapping();

// Digest diario: agrupa todas as notificacoes pendentes e envia 1 email por
// usuario as 08:00 (depois dos commands acima ja terem rodado).
Schedule::command('notificacoes:enviar-digest-diario')->dailyAt('08:00')->withoutOverlapping();

// Sincronizar status de assinaturas ClickSign/ZapSign/DocuSign pendentes.
// A cada 15 min (nao horario): o unico jeito de saber que o cliente assinou
// sem depender de webhook (DocuSign Connect nao esta configurado ainda) e
// esse polling — quanto mais espacado, mais tempo o documento fica com
// status desatualizado ate o usuario notar e clicar em "Atualizar status".
Schedule::command('assinaturas:sincronizar-status')->everyFifteenMinutes()->withoutOverlapping();

// Sincronizar status AR digital GreenSign (a cada 1 hora)
Schedule::command('ar-digital:sincronizar-status')->hourly()->withoutOverlapping();

// Camada 0 da IA que le e busca dentro dos documentos (spec
// 2026-09-22-ia-busca-em-documentos.md): producao nao tem worker de fila
// (ver "Sem worker de fila" em docs/DEPLOY.md), entao a extracao de texto
// (que le arquivo do disco e pode acionar OCR local ou pelo modelo) nunca
// roda dentro de uma requisicao -- so aqui.
//
// DUAS ENTRADAS (uma por fila, ver ExtrairTextosDosDocumentos::class),
// cada uma A CADA MINUTO e com o PROPRIO withoutOverlapping -- corrige o
// defeito de ter as duas ondas dentro do MESMO processo/mutex: antes, um
// OCR local longo (agora com timeout proporcional as paginas, ate ~37 min
// para o maior documento do backlog, config/documentos.php) segurava,
// pelo mesmo mutex, a extracao nativa de um upload novo (Word, PDF nativo)
// por todo esse tempo -- contradizendo o pedido do cliente de "quando
// subir um novo doc, ja processar".
//
// A prova de que isto funciona: `Illuminate\Console\Scheduling\Event::
// mutexName()` (vendor/laravel/framework/src/Illuminate/Console/Scheduling/
// Event.php:809-818) calcula o mutex como
// `sha1($this->expression . $this->normalizeCommand($this->command))`, e
// `$this->command` JA INCLUI os parametros compilados por
// `Schedule::exec()` (vendor/laravel/framework/src/Illuminate/Console/
// Scheduling/Schedule.php:296-303, via `compileParameters()` na mesma
// classe, linha 358) -- ou seja, o texto completo "documentos:extrair-
// textos --fila=nativa" e "documentos:extrair-textos --fila=ocr" SAO
// STRINGS DIFERENTES antes do sha1, logo geram arquivos de lock diferentes
// em storage/framework/schedule-*. As duas entradas nunca disputam o mesmo
// mutex: uma execucao de OCR presa no timeout NUNCA atrasa a fila nativa.
Schedule::command('documentos:extrair-textos', ['--fila' => 'nativa'])->everyMinute()->withoutOverlapping();

// Fila de OCR: no maximo `--limite-ocr` (padrao 1, ver
// ExtrairTextosDosDocumentos::LIMITE_OCR_PADRAO) documento por execucao --
// cada processo de OCR local usa ~1,5 GB de RAM medidos em producao, e o
// servidor (7,8 GB, sem GPU) roda producao e staging juntos: nunca vale a
// pena arriscar dois processos de OCR ao mesmo tempo, e 1 por minuto ja
// esvazia o backlog medido (25 PDFs escaneados, 342 paginas no total) em
// pouco tempo.
Schedule::command('documentos:extrair-textos', ['--fila' => 'ocr'])->everyMinute()->withoutOverlapping();

// Faxina dos ZIPs de download em lote abandonados em storage/app/temp — 03:00,
// na madrugada, onde a chance de competir com um download em andamento e
// menor. O comando so apaga o que tem mais de 24h, entao mesmo um download
// iniciado a essa hora esta a salvo.
Schedule::command('temporarios:limpar')->dailyAt('03:00')->withoutOverlapping();
