<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\Obrigacao;
use App\Models\User;
use Carbon\Carbon;

/**
 * Ferramenta 2: prazos/obrigacoes da empresa vencendo (ou vencidos) num periodo.
 *
 * `Obrigacao` (tabela `obrigacoes`) e o prazo generico ligado a um
 * `Documento` -- certidao, contrato, licenca etc. Nao confundir com
 * `ObrigacaoSocietaria` (App\Models\Societario\ObrigacaoSocietaria), que e
 * prazo do modulo Societario e nao entra aqui: a pergunta do cliente foi
 * generica ("prazos, contratos sociais"), e o modulo Societario e vendido a
 * parte -- misturar as duas fontes citaria prazo de um modulo que a empresa
 * pode nem ter contratado.
 *
 * ## Isolamento por empresa e sigilo
 *
 * `empresa_id` entra direto no `where()`, nunca em `$argumentos`. `Obrigacao`
 * NAO tem pasta propria -- o sigilo dela e o do `Documento` ao qual se liga
 * (`documento_id`, nullable). Por isso o filtro abaixo exige, para toda
 * obrigacao COM documento, que esse documento exista sob o global scope de
 * sigilo do proprio `Documento` (`whereHas('documento')` builda a subquery a
 * partir de `Documento::query()`, que carrega o scope de sigilo junto --
 * mesma mecanica de `PastaSigilosaScope`). Obrigacao sem documento
 * (`documento_id IS NULL`) nao tem pasta para checar e fica visivel, como em
 * qualquer outro lugar do sistema.
 */
class ConsultaPrazosFerramenta implements IaFerramentaContrato
{
    private const LIMITE_RESULTADOS = 50;

    public function nome(): string
    {
        return 'consultar_prazos';
    }

    public function habilidade(): string
    {
        // Mesma habilidade que ObrigacaoController::indexEmpresa() exige.
        return 'arquivos.visualizar';
    }

    public function definicao(): array
    {
        return [
            'name' => $this->nome(),
            'description' => 'Lista prazos/obrigacoes da empresa (vinculados a documentos e contratos) que vencem '
                . 'dentro de um periodo, incluindo os ja vencidos por padrao. Use para perguntas como '
                . '"quais prazos vencem esse mes", "tem alguma obrigacao vencida", "o que vence nos proximos 15 dias". '
                . 'NAO inclui prazo do modulo Societario nem obrigacao ligada a documento em pasta sigilosa sem acesso.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'dias' => [
                        'type' => 'integer',
                        'description' => 'Janela de dias a partir de hoje para considerar "vencendo". Padrao 30. '
                            . 'Ignorado se data_inicio ou data_fim forem informados.',
                    ],
                    'data_inicio' => [
                        'type' => 'string',
                        'description' => 'Inicio do periodo (AAAA-MM-DD). Omita para usar hoje.',
                    ],
                    'data_fim' => [
                        'type' => 'string',
                        'description' => 'Fim do periodo (AAAA-MM-DD). Omita para usar hoje + "dias".',
                    ],
                    'incluir_concluidas' => [
                        'type' => 'boolean',
                        'description' => 'Inclui obrigacoes ja concluidas no periodo. Padrao false: por padrao so as pendentes.',
                    ],
                    'incluir_vencidas' => [
                        'type' => 'boolean',
                        'description' => 'Inclui obrigacoes com prazo ja vencido (antes de hoje), mesmo fora da janela '
                            . 'futura pedida. Padrao true -- vencido costuma ser justamente o que o usuario quer saber.',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function executar(int $empresaId, User $usuario, array $argumentos): array
    {
        $hoje = Carbon::today();

        $dataInicio = $this->dataOuNull($argumentos['data_inicio'] ?? null) ?? $hoje->copy();
        $dias = is_numeric($argumentos['dias'] ?? null) ? max(0, (int) $argumentos['dias']) : 30;
        $dataFim = $this->dataOuNull($argumentos['data_fim'] ?? null) ?? $hoje->copy()->addDays($dias);

        $incluirConcluidas = (bool) ($argumentos['incluir_concluidas'] ?? false);
        $incluirVencidas = array_key_exists('incluir_vencidas', $argumentos)
            ? (bool) $argumentos['incluir_vencidas']
            : true;

        $query = Obrigacao::where('empresa_id', $empresaId)
            ->whereNotNull('data_validade') // prazo indeterminado nunca "vence"
            ->where(function ($q) {
                // O crivo de sigilo: obrigacao sem documento fica de fora do
                // filtro (nao ha pasta a checar); obrigacao COM documento so
                // entra se aquele Documento existir sob o scope de sigilo
                // (ver docblock da classe).
                $q->whereNull('documento_id')->orWhereHas('documento');
            })
            ->with('documento:id,titulo');

        if (!$incluirConcluidas) {
            $query->where('concluido', false);
        }

        $query->where(function ($q) use ($dataInicio, $dataFim, $incluirVencidas, $hoje) {
            $q->whereBetween('data_validade', [$dataInicio->toDateString(), $dataFim->toDateString()]);
            if ($incluirVencidas) {
                $q->orWhereDate('data_validade', '<', $hoje->toDateString());
            }
        });

        $totalEncontrado = (clone $query)->count();

        $itens = $query->orderBy('data_validade')
            ->limit(self::LIMITE_RESULTADOS)
            ->get()
            ->map(fn (Obrigacao $o) => [
                'descricao' => $o->descricao,
                'documento' => $o->documento?->titulo,
                'data_validade' => $o->data_validade?->format('Y-m-d'),
                'data_validade_formatada' => $o->data_validade?->format('d/m/Y'),
                'dias_restantes' => $o->dias_restantes,
                'vencida' => $o->isVencida(),
                'concluida' => (bool) $o->concluido,
            ])
            ->all();

        return [
            'total_encontrado' => $totalEncontrado,
            'mostrando' => count($itens),
            'periodo_considerado' => [
                'data_inicio' => $dataInicio->toDateString(),
                'data_fim' => $dataFim->toDateString(),
                'incluindo_vencidas' => $incluirVencidas,
            ],
            'prazos' => $itens,
            'observacao' => $totalEncontrado > count($itens)
                ? 'A lista foi limitada aos ' . self::LIMITE_RESULTADOS . ' prazos mais proximos; ha mais registros no periodo do que os listados aqui.'
                : 'Esta lista ja exclui obrigacoes de documento em pasta sigilosa sem acesso liberado para o usuario atual.',
        ];
    }

    private function dataOuNull(mixed $valor): ?Carbon
    {
        if (!is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse($valor)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
