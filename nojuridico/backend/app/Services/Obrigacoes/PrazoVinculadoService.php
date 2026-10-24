<?php

namespace App\Services\Obrigacoes;

use App\Models\Obrigacao;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Obrigações com prazo vinculado" — pedido do cliente: uma obrigação (ex.:
 * "Parcela 2" de uma escritura) tem o vencimento definido em função do
 * vencimento de OUTRA obrigação ("30 dias depois da Parcela 1"), e não numa
 * data fixa.
 *
 * A data calculada é gravada direto em `data_validade` — dashboard, agenda,
 * alertas e a ferramenta de IA continuam lendo essa coluna sem saber que ela
 * é, por baixo, um cálculo.
 */
class PrazoVinculadoService
{
    /**
     * Data de vencimento efetiva de `$obrigacao`, considerando o vínculo.
     *
     * Sem vínculo, devolve a própria `data_validade` (nada a calcular). Com
     * vínculo e a base sem data ("prazo indeterminado"), devolve null — a
     * dependente fica "aguardando a data" da base.
     */
    public function calcular(Obrigacao $obrigacao): ?Carbon
    {
        if ($obrigacao->depende_de_obrigacao_id === null || $obrigacao->prazo_relativo_dias === null) {
            return $obrigacao->data_validade;
        }

        $base = $obrigacao->relationLoaded('dependeDe')
            ? $obrigacao->dependeDe
            : Obrigacao::find($obrigacao->depende_de_obrigacao_id);

        if (!$base || $base->data_validade === null) {
            return null;
        }

        return $base->data_validade->copy()->addDays($obrigacao->prazo_relativo_dias);
    }

    /**
     * Valida se `$dependente` pode passar a depender da obrigação `$baseId`.
     *
     * Regras de negócio (viram erro 422 via ValidationException):
     * - a base precisa existir e ser da mesma empresa;
     * - a base precisa estar no mesmo documento OU no mesmo contrato que a
     *   dependente (não faz sentido vincular prazos de documentos distintos);
     * - autovínculo (uma obrigação dependendo de si mesma) é recusado;
     * - ciclo (direto ou indireto, A→B→C→A) é recusado.
     *
     * `$dependente` pode ser uma obrigação ainda não persistida (id null),
     * caso de uma criação: nesse caso autovínculo e ciclo são logicamente
     * impossíveis (nada pode apontar para um id que ainda não existe), e as
     * comparações abaixo simplesmente nunca casam.
     */
    public function validarVinculo(Obrigacao $dependente, int $baseId): void
    {
        if ($dependente->id !== null && $baseId === $dependente->id) {
            throw ValidationException::withMessages([
                'depende_de_obrigacao_id' => ['Uma obrigação não pode depender de si mesma.'],
            ]);
        }

        $base = Obrigacao::where('id', $baseId)
            ->where('empresa_id', $dependente->empresa_id)
            ->first();

        if (!$base) {
            throw ValidationException::withMessages([
                'depende_de_obrigacao_id' => ['A obrigação base informada não foi encontrada.'],
            ]);
        }

        if (!$this->mesmoGrupo($dependente, $base)) {
            throw ValidationException::withMessages([
                'depende_de_obrigacao_id' => [
                    'Só é possível vincular obrigações do mesmo documento ou do mesmo contrato.',
                ],
            ]);
        }

        $this->garantirSemCiclo($dependente, $base);
    }

    /**
     * Recalcula, em cadeia, a data de todas as obrigações que dependem
     * (direta ou indiretamente) de `$base` — chamado sempre que a
     * `data_validade` de uma obrigação muda, seja por edição direta, seja
     * porque ela própria acabou de ser recalculada.
     *
     * `$visitados` é a proteção contra ciclo: `validarVinculo` já devia ter
     * impedido qualquer ciclo de existir, mas isto aqui é a rede de
     * segurança que impede um loop infinito caso um ciclo escape por outro
     * caminho (import direto no banco, dado legado, etc.).
     */
    public function recalcularDependentes(Obrigacao $base, array $visitados = []): void
    {
        if ($base->id === null || isset($visitados[$base->id])) {
            return;
        }

        $visitados[$base->id] = true;

        DB::transaction(function () use ($base, $visitados) {
            $dependentes = Obrigacao::where('depende_de_obrigacao_id', $base->id)->get();

            foreach ($dependentes as $dependente) {
                $novaData = $this->calcular($dependente);

                if (!$this->mesmaData($dependente->data_validade, $novaData)) {
                    $dependente->data_validade = $novaData;
                    // A data mudou: o alerta antigo não vale mais para a data
                    // nova. Mesmo critério do update direto — ver
                    // ObrigacaoController::update().
                    $dependente->notificado = false;
                    $dependente->save();
                }

                $this->recalcularDependentes($dependente, $visitados);
            }
        });
    }

    public function mesmaData(?Carbon $a, ?Carbon $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        return $a->isSameDay($b);
    }

    private function mesmoGrupo(Obrigacao $a, Obrigacao $b): bool
    {
        if ($a->documento_id !== null || $b->documento_id !== null) {
            return $a->documento_id !== null && $a->documento_id === $b->documento_id;
        }

        if ($a->contrato_id !== null || $b->contrato_id !== null) {
            return $a->contrato_id !== null && $a->contrato_id === $b->contrato_id;
        }

        return false;
    }

    /**
     * Sobe a cadeia de vínculos a partir de `$base` (base->depende_de->…). Se
     * o caminho alcançar `$dependente`, então `$dependente` já é, direta ou
     * indiretamente, base de `$base` — deixar `$dependente` passar a depender
     * de `$base` fecharia um ciclo.
     */
    private function garantirSemCiclo(Obrigacao $dependente, Obrigacao $base): void
    {
        $atual = $base;
        $visitados = [];

        while ($atual !== null) {
            if ($dependente->id !== null && $atual->id === $dependente->id) {
                throw ValidationException::withMessages([
                    'depende_de_obrigacao_id' => ['Esse vínculo criaria um ciclo entre obrigações.'],
                ]);
            }

            if (isset($visitados[$atual->id])) {
                break;
            }
            $visitados[$atual->id] = true;

            $atual = $atual->depende_de_obrigacao_id !== null
                ? Obrigacao::find($atual->depende_de_obrigacao_id)
                : null;
        }
    }
}
