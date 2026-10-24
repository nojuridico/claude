<?php

namespace Tests\Feature\Documentos;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

/**
 * Prova que `routes/console.php` tem as DUAS entradas independentes de
 * `documentos:extrair-textos` (`--fila=nativa` e `--fila=ocr`), cada uma com
 * o proprio `withoutOverlapping()` -- e que os MUTEXES das duas sao
 * diferentes (`Event::mutexName()` hasheia expressao + comando, e o
 * comando JA inclui `--fila=...`), o que e o que garante que um OCR longo
 * nunca segura a fila nativa. Ver o comentario em `routes/console.php` para
 * a referencia exata no framework.
 */
class ExtrairTextosDosDocumentosScheduleTest extends TestCase
{
    public function test_ha_duas_entradas_agendadas_a_cada_minuto_com_without_overlapping_e_mutexes_diferentes(): void
    {
        // routes/console.php so e carregado quando o Console Kernel
        // "bootstrapa" (registra os commands) -- um teste de Feature comum
        // (sem `$this->artisan(...)`) nunca dispara isso por conta propria.
        $this->app->make(Kernel::class)->bootstrap();

        $schedule = $this->app->make(Schedule::class);

        $eventos = collect($schedule->events())
            ->filter(fn ($evento) => str_contains((string) $evento->command, 'documentos:extrair-textos'))
            ->values();

        $this->assertCount(2, $eventos, 'esperava exatamente 2 entradas agendadas para documentos:extrair-textos');

        // O valor do parametro sai escapado pelo Symfony (aspas simples,
        // ex.: "--fila='nativa'") -- procura so a palavra, sem assumir a
        // pontuacao exata da escapagem.
        $nativa = $eventos->first(fn ($evento) => str_contains((string) $evento->command, 'nativa'));
        $ocr = $eventos->first(fn ($evento) => str_contains((string) $evento->command, 'ocr') && !str_contains((string) $evento->command, 'nativa'));

        $this->assertNotNull($nativa, 'esperava uma entrada com --fila=nativa');
        $this->assertNotNull($ocr, 'esperava uma entrada com --fila=ocr');

        foreach ([$nativa, $ocr] as $evento) {
            $this->assertTrue($evento->withoutOverlapping, "esperava withoutOverlapping em: {$evento->command}");
            $this->assertSame('* * * * *', $evento->getExpression(), "esperava everyMinute em: {$evento->command}");
        }

        // A prova central: mutexes DIFERENTES para as duas entradas -- sem
        // isso, o withoutOverlapping de uma bloquearia a outra, recriando
        // o defeito corrigido (OCR longo segurando a fila nativa).
        $this->assertNotSame($nativa->mutexName(), $ocr->mutexName());
    }
}
