<?php

namespace App\Services\Certidoes;

use App\Models\Certidao;

/**
 * C3 da spec de certidoes v3: por titular + tipo existe UMA certidao
 * vigente. Ao salvar outra do MESMO titular+tipo, a anterior vira
 * `substituida_por_id` -- nunca e apagada, so sai da lista de vigentes
 * (`?vigentes=1`) e dos totais da situacao/regularidade.
 *
 * So age quando a certidao tem AMBOS titular (`parte_id`) e tipo
 * (`categoria_id`) -- sem os dois nao ha "mesmo titular+tipo" para comparar
 * contra.
 */
class VigenciaCertidoes
{
    /**
     * Chamado depois de criar/atualizar uma certidao (dentro da mesma
     * transacao do controller). Verifica as demais certidoes vigentes do
     * MESMO titular+tipo (normalmente uma so, pela propria invariante que
     * este metodo mantem) e substitui a que a nova certidao supera.
     *
     * Regra exata da spec: substitui quando `nova.data_emissao >=
     * vigente.data_emissao`, OU quando a vigente nao tem data de emissao
     * (nao ha base pra dizer que a nova e "mais antiga"). Nunca substitui
     * quando a nova e mais antiga que uma vigente com emissao conhecida --
     * as duas ficam vigentes ao mesmo tempo (histerese aceitavel: quem
     * ordena depois, no dossie/matriz, pega a de emissao mais recente).
     */
    public function aplicarSubstituicao(Certidao $certidao): void
    {
        if ($certidao->parte_id === null || $certidao->categoria_id === null) {
            return;
        }

        $candidatas = Certidao::where('empresa_id', $certidao->empresa_id)
            ->where('parte_id', $certidao->parte_id)
            ->where('categoria_id', $certidao->categoria_id)
            ->where('id', '!=', $certidao->id)
            ->whereNull('substituida_por_id')
            ->get();

        foreach ($candidatas as $vigenteAnterior) {
            if ($this->substitui($certidao, $vigenteAnterior)) {
                $vigenteAnterior->update(['substituida_por_id' => $certidao->id]);
            }
        }
    }

    /**
     * A condicao pura da regra (extraida de `aplicarSubstituicao` para ser
     * reaproveitada por `certidoes:organizar`, que precisa aplica-la numa
     * ÚNICA varredura ordenada -- ver o comentario la sobre o empate de
     * `data_emissao`, que chamar este metodo para TODO par simetricamente
     * produziria substituicao mutua/ciclica): `$novaCandidata` substitui
     * `$vigenteAnterior` quando `$vigenteAnterior` nao tem data de emissao,
     * ou quando `$novaCandidata.data_emissao >= $vigenteAnterior.data_emissao`.
     */
    public function substitui(Certidao $novaCandidata, Certidao $vigenteAnterior): bool
    {
        return $vigenteAnterior->data_emissao === null
            || ($novaCandidata->data_emissao !== null && $novaCandidata->data_emissao->gte($vigenteAnterior->data_emissao));
    }

    /**
     * A vigente "de fato" entre candidatas com `substituida_por_id` nulo --
     * usado quando mais de uma sobrevive vigente ao mesmo tempo (ver o
     * comentario de `aplicarSubstituicao`): a de emissao mais recente
     * (desempate pelo id mais alto).
     *
     * @param  \Illuminate\Support\Collection<int, Certidao>  $vigentes
     */
    public function maisRecente(\Illuminate\Support\Collection $vigentes): ?Certidao
    {
        return $vigentes
            ->sortBy(fn (Certidao $c) => [$c->data_emissao?->timestamp ?? -1, $c->id])
            ->last();
    }
}
