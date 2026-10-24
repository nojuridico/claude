<?php

namespace Tests\Feature\PastasSigilosas;

use Tests\TestCase;

/**
 * O escape hatch e o unico jeito de ler documento sigiloso ignorando o filtro.
 * Ele existe para casos legitimos, mas cada novo uso e uma porta a mais — por
 * isso a contagem e fixa e mudar exige decisao consciente.
 */
class EscapeHatchTest extends TestCase
{
    private const USOS_ESPERADOS = 0;

    public function test_o_escape_hatch_nao_se_espalha_sem_decisao(): void
    {
        $usos = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $arquivo) {
            if ($arquivo->getExtension() !== 'php') {
                continue;
            }
            $conteudo = file_get_contents($arquivo->getPathname());
            $n = substr_count($conteudo, 'semFiltroDePasta(');
            if ($n > 0 && !str_contains($arquivo->getPathname(), 'Concerns')) {
                $usos[str_replace(app_path() . '/', '', $arquivo->getPathname())] = $n;
            }
        }

        $total = array_sum($usos);

        $this->assertSame(
            self::USOS_ESPERADOS,
            $total,
            "Usos de semFiltroDePasta() mudaram para {$total}. Se for intencional, "
            . 'ajuste USOS_ESPERADOS e justifique no comentário do chamador. Locais: '
            . json_encode($usos)
        );
    }
}
