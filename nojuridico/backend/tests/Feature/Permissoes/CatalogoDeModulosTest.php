<?php

namespace Tests\Feature\Permissoes;

use App\Models\Plano;
use App\Services\PermissaoService;
use ReflectionClass;
use Tests\TestCase;

/**
 * `planoPermiteHabilidade` nega a habilidade quando o modulo dela nao esta no
 * plano. Se o prefixo da habilidade nao corresponde a nenhum modulo vendavel e
 * nao tem mapeamento, a habilidade fica negada para todo nao-owner — em
 * silencio, sem erro, sem log.
 *
 * Foi assim que `notificacoes.receber` deixou o sino vazio para todas as
 * empresas e `obrigacoes.receber_aviso` nasceu inalcancavel. Este teste
 * transforma essa armadilha em falha de build.
 */
class CatalogoDeModulosTest extends TestCase
{
    private function constante(string $nome): array
    {
        return (new ReflectionClass(PermissaoService::class))->getConstant($nome);
    }

    public function test_todo_modulo_do_catalogo_alcanca_algum_plano(): void
    {
        $basicos = $this->constante('MODULOS_BASICOS');
        $mapa = $this->constante('MAPA_MODULO_PLANO');
        $vendaveis = Plano::MODULOS_DISPONIVEIS;

        $orfaos = [];

        foreach (array_keys(config('permissoes.modulos')) as $modulo) {
            if (in_array($modulo, $basicos, true)) {
                continue;
            }

            $moduloPlano = $mapa[$modulo] ?? $modulo;

            if (!in_array($moduloPlano, $vendaveis, true)) {
                $orfaos[$modulo] = $moduloPlano;
            }
        }

        $this->assertSame(
            [],
            $orfaos,
            'Modulo do catalogo que nenhum plano pode conter e nao e basico — a '
            . 'habilidade fica negada para todo nao-owner. Adicione a MODULOS_BASICOS '
            . '(faz parte do produto base), a MAPA_MODULO_PLANO (o prefixo difere do '
            . 'modulo vendido) ou a Plano::MODULOS_DISPONIVEIS (e vendavel). Orfaos: '
            . json_encode($orfaos)
        );
    }

    public function test_o_prefixo_societario_alcanca_o_modulo_societario(): void
    {
        // O modulo Societario e vendido a parte e o prefixo das habilidades e
        // igual ao nome do modulo — ou seja, ele NAO pode estar em
        // MAPA_MODULO_PLANO apontando para outro lugar, e precisa estar em
        // MODULOS_DISPONIVEIS. Sem isso, `societario.*` fica negada em silencio
        // para todo nao-owner.
        $mapa = $this->constante('MAPA_MODULO_PLANO');

        $this->assertArrayHasKey('societario', config('permissoes.modulos'));
        $this->assertSame('societario', $mapa['societario'] ?? 'societario');
        $this->assertContains('societario', Plano::MODULOS_DISPONIVEIS);
        $this->assertNotContains('societario', $this->constante('MODULOS_BASICOS'));
    }

    public function test_o_prefixo_das_notificacoes_extrajudiciais_alcanca_o_modulo_greensign(): void
    {
        // O modulo e vendido como `greensign` (o AR digital), mas o prefixo das
        // habilidades e `notificacoes_extrajudiciais` — prefixo != modulo, que e
        // exatamente o caso que MAPA_MODULO_PLANO existe para resolver. Sem a
        // linha, `notificacoes_extrajudiciais.*` fica negada para todo nao-owner,
        // sem erro e sem log, mesmo na empresa que pagou pelo GreenSign.
        $mapa = $this->constante('MAPA_MODULO_PLANO');

        $this->assertArrayHasKey('notificacoes_extrajudiciais', config('permissoes.modulos'));
        $this->assertSame('greensign', $mapa['notificacoes_extrajudiciais'] ?? null);
        $this->assertContains('greensign', Plano::MODULOS_DISPONIVEIS);
        $this->assertNotContains('notificacoes_extrajudiciais', $this->constante('MODULOS_BASICOS'));
    }

    public function test_nenhum_modulo_e_basico_e_vendavel_ao_mesmo_tempo(): void
    {
        // Modulo basico ignora o plano. Se tambem fosse vendavel, o cliente
        // pagaria por algo que ja tinha.
        $this->assertSame(
            [],
            array_values(array_intersect($this->constante('MODULOS_BASICOS'), Plano::MODULOS_DISPONIVEIS))
        );
    }
}
