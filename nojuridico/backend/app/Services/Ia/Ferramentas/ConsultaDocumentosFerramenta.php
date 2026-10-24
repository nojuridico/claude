<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\Documento;
use App\Models\User;
use Carbon\Carbon;

/**
 * Ferramenta 1: contagem/status/tipo/periodo de documentos e contratos.
 *
 * Responde exatamente ao que o cliente pediu no print da proposta
 * ("Quantos contratos temos na plataforma?"). `Documento` e o modelo vivo de
 * contrato/arquivo da plataforma -- `Contrato`/`contratos` e tabela legada,
 * sem rota ativa (ver routes/api.php, bloco comentado), entao nao e usada
 * aqui.
 *
 * ## Isolamento por empresa e sigilo
 *
 * `empresa_id` entra direto no `where()`, nunca em `$argumentos` (ver
 * IaFerramentaContrato::executar). O sigilo de pasta e automatico: `Documento`
 * usa a trait `RespeitaPastaSigilosa`, que registra um global scope
 * (`PastaSigilosaScope`) aplicado a QUALQUER query em `Documento::`, dentro
 * do mesmo request HTTP autenticado em que esta ferramenta roda -- exatamente
 * o mesmo mecanismo que `DocumentoController::stats()` usa. Documento dentro
 * de pasta sigilosa sem liberacao para o usuario simplesmente nao aparece na
 * contagem nem nos agrupamentos abaixo; nao ha filtro extra a escrever aqui.
 */
class ConsultaDocumentosFerramenta implements IaFerramentaContrato
{
    public function nome(): string
    {
        return 'consultar_documentos';
    }

    public function habilidade(): string
    {
        // Mesma habilidade que `DocumentoController::stats()`/`estatisticas()`
        // exige para os mesmos numeros na tela -- a ferramenta nao pode ver
        // mais do que a tela ja mostra.
        return 'arquivos.visualizar';
    }

    public function definicao(): array
    {
        return [
            'name' => $this->nome(),
            'description' => 'Conta e resume os documentos/contratos cadastrados na plataforma para a empresa atual: '
                . 'total, quebra por status, quebra por tipo de operacao ou por periodo de criacao. '
                . 'Use para perguntas como "quantos contratos temos", "quantos documentos estao em execucao", '
                . '"quantos contratos de locacao existem" ou "quantos documentos foram criados este mes". '
                . 'NAO inclui documentos dentro de pasta sigilosa a que o usuario atual nao tem acesso -- eles ja '
                . 'saem de fora da contagem antes de chegar aqui.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'status' => [
                        'type' => 'string',
                        'enum' => array_keys(Documento::getStatusOptions()),
                        'description' => 'Filtra pelo status do documento. Omita para contar todos os status.',
                    ],
                    'tipo_operacao' => [
                        'type' => 'string',
                        'description' => 'Filtra pelo tipo de operacao/contrato cadastrado pela empresa (texto livre, '
                            . 'ex.: "Locação", "Prestação de serviço"). Omita para nao filtrar por tipo.',
                    ],
                    'data_inicio' => [
                        'type' => 'string',
                        'description' => 'Data inicial (AAAA-MM-DD) do periodo de CRIACAO do documento a considerar. Omita para nao limitar o inicio.',
                    ],
                    'data_fim' => [
                        'type' => 'string',
                        'description' => 'Data final (AAAA-MM-DD) do periodo de CRIACAO do documento a considerar. Omita para nao limitar o fim.',
                    ],
                    'agrupar_por' => [
                        'type' => 'string',
                        'enum' => ['status', 'tipo_operacao'],
                        'description' => 'Quando informado, alem do total devolve a contagem quebrada por esta dimensao.',
                    ],
                ],
                // Nenhum campo obrigatorio: "quantos documentos temos" sem
                // nenhum filtro e uma pergunta valida e deve devolver o total.
                'required' => [],
            ],
        ];
    }

    public function executar(int $empresaId, User $usuario, array $argumentos): array
    {
        $query = Documento::where('empresa_id', $empresaId);

        $status = $this->stringOuNull($argumentos['status'] ?? null);
        if ($status !== null && array_key_exists($status, Documento::getStatusOptions())) {
            $query->where('status', $status);
        }

        $tipoOperacao = $this->stringOuNull($argumentos['tipo_operacao'] ?? null);
        if ($tipoOperacao !== null) {
            $query->where('tipo_operacao', $tipoOperacao);
        }

        $dataInicio = $this->dataOuNull($argumentos['data_inicio'] ?? null);
        if ($dataInicio !== null) {
            $query->whereDate('created_at', '>=', $dataInicio->toDateString());
        }

        $dataFim = $this->dataOuNull($argumentos['data_fim'] ?? null);
        if ($dataFim !== null) {
            $query->whereDate('created_at', '<=', $dataFim->toDateString());
        }

        $total = (clone $query)->count();

        $resultado = [
            'total_encontrado' => $total,
            'filtros_aplicados' => [
                'status' => $status,
                'tipo_operacao' => $tipoOperacao,
                'data_inicio' => $dataInicio?->toDateString(),
                'data_fim' => $dataFim?->toDateString(),
            ],
            // Diz explicitamente ao modelo que o sigilo ja foi aplicado --
            // e para a fidelidade do numero (requisito 4), nao para o
            // modelo "confiar cegamente": ele so pode citar o que esta aqui.
            'observacao' => 'A contagem ja exclui documentos em pasta sigilosa sem acesso liberado para o usuario atual.',
        ];

        $agruparPor = $this->stringOuNull($argumentos['agrupar_por'] ?? null);
        if ($agruparPor === 'status') {
            $resultado['por_status'] = (clone $query)
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->get()
                ->mapWithKeys(fn ($linha) => [
                    (Documento::getStatusOptions()[$linha->status] ?? $linha->status) => (int) $linha->total,
                ]);
        } elseif ($agruparPor === 'tipo_operacao') {
            $resultado['por_tipo_operacao'] = (clone $query)
                ->selectRaw('tipo_operacao, count(*) as total')
                ->groupBy('tipo_operacao')
                ->get()
                ->mapWithKeys(fn ($linha) => [($linha->tipo_operacao ?: 'Não definido') => (int) $linha->total]);
        }

        return $resultado;
    }

    private function stringOuNull(mixed $valor): ?string
    {
        if (!is_string($valor) || trim($valor) === '') {
            return null;
        }

        return trim($valor);
    }

    /**
     * Data que o modelo mandou, ou null se estiver ausente/ilegivel. Uma
     * data que o modelo escreveu errado NAO pode virar erro 500 nem travar a
     * conversa -- so significa "sem filtro nesse campo".
     */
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
