<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\ObrigacaoDaEmpresa;
use App\Http\Requests\Empresa\Societario\RegraRequest;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Models\Societario\Sociedade;
use App\Services\Societario\ObrigacaoGeradorService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * As regras societarias (secao 9) e o motor que gera obrigacoes a partir delas.
 *
 * A regra e 1:1 com a sociedade, entao nao ha `store` separado: o PUT e um
 * upsert -- a tela mostra o formulario preenchido com os padroes antes mesmo de
 * existir linha no banco, e salvar cria ou atualiza sem o front precisar saber
 * em qual dos dois casos esta.
 *
 * Salvar TAMBEM roda o motor (criterio 1 da spec): configurar as regras e
 * esperar ate a madrugada seguinte para ver a primeira obrigacao seria o mesmo
 * que a tela nao ter funcionado.
 *
 * `societario.gerenciar` guarda a escrita; `societario.visualizar`, a leitura
 * e a previa (que nao grava nada).
 */
class RegraController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    // Reusa `acharSociedade`, `naoEncontrado`, `erro`, `consultaBase` e o
    // `resumoDaObrigacao` -- a obrigacao criada pelo motor tem de chegar a tela
    // no MESMO formato da criada a mao.
    use ObrigacaoDaEmpresa;

    /** As regras da sociedade -- ou os padroes, quando ainda nao foram salvas. */
    public function show(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (! $sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        return response()->json($this->respostaDaRegra($sociedade));
    }

    /**
     * Upsert da regra + geracao imediata.
     *
     * Corpo parcial e valido: o que nao vem fica como esta. Na criacao, o que
     * nao vem cai nos defaults do model, que espelham os do banco.
     */
    public function update(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.gerenciar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (! $sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $dados = $request->validate(RegraRequest::regras(), RegraRequest::mensagens());

        $regra = $sociedade->regra ?: new RegraSocietaria([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
        ]);

        $regra->fill($dados);

        // Alertas sempre normalizados (int, sem repetidos, do maior para o
        // menor): o comando de alertas percorre em ordem e a tela mostra a
        // mesma lista que o motor usa.
        if (array_key_exists('alertas_dias', $dados)) {
            $regra->alertas_dias = $dados['alertas_dias'] === null
                ? null
                : RegraSocietaria::normalizarAlertas($dados['alertas_dias']);
        }

        // Conselho ligado sem periodicidade nao gera nada e nao avisa ninguem:
        // seria uma caixa marcada sem efeito. A checagem e aqui porque depende
        // do estado JA SALVO, que a validacao de forma nao enxerga.
        if ($regra->possui_conselho && ! $regra->periodicidade_conselho) {
            return $this->erro(
                'periodicidade_obrigatoria',
                'Escolha a periodicidade das reuniões de conselho.'
            );
        }

        $regra->empresa_id = $sociedade->empresa_id;
        $regra->sociedade_id = $sociedade->id;
        $regra->save();

        $sociedade->setRelation('regra', $regra);

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today(), $request->user());

        return response()->json([
            'message' => 'Regras salvas com sucesso!',
            ...$this->respostaDaRegra($sociedade),
            'criadas' => $this->resumoDasCriadas($criadas),
        ]);
    }

    /** "Gerar obrigações agora" -- o botao da aba Regras. */
    public function gerar(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.gerenciar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (! $sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        if (! $sociedade->regra) {
            return $this->erro(
                'regra_inexistente',
                'Salve as regras desta sociedade antes de gerar as obrigações.'
            );
        }

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today(), $request->user());

        return response()->json([
            'message' => $criadas->isEmpty()
                ? 'Nenhuma competência nova a gerar — tudo em dia.'
                : $criadas->count() . ' obrigação(ões) gerada(s).',
            'criadas' => $this->resumoDasCriadas($criadas),
        ]);
    }

    /**
     * O que o motor faria, sem gravar nada.
     *
     * Devolve o plano inteiro com `ja_existe` por item: a tela mostra as
     * proximas competencias e marca as que ja viraram obrigacao. `novas` e a
     * contagem do que o botao "gerar agora" criaria.
     */
    public function previa(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (! $sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $previa = ObrigacaoGeradorService::previa($sociedade, Carbon::today());

        return response()->json([
            'previa' => $previa,
            'total' => count($previa),
            'novas' => count(array_filter($previa, fn (array $item) => ! $item['ja_existe'])),
            'existe_regra' => $sociedade->regra !== null,
        ]);
    }

    // ------------------------------------------------------------ respostas

    /** @return array{regra: array<string, mixed>, existe: bool, opcoes: array<string, mixed>} */
    private function respostaDaRegra(Sociedade $sociedade): array
    {
        $regra = $sociedade->regra;
        $existe = $regra !== null;

        // Sem linha no banco, o formulario ainda precisa de valores: o model
        // recem-instanciado ja carrega os mesmos defaults do banco.
        $regra ??= new RegraSocietaria([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
        ]);

        return [
            'regra' => [
                'id' => $regra->id,
                'sociedade_id' => $sociedade->id,
                'aprovacao_contas_obrigatoria' => (bool) $regra->aprovacao_contas_obrigatoria,
                'prazo_aprovacao_contas_meses' => (int) $regra->prazo_aprovacao_contas_meses,
                'possui_conselho' => (bool) $regra->possui_conselho,
                'periodicidade_conselho' => $regra->periodicidade_conselho,
                'mandato_administradores_anos' => $regra->mandato_administradores_anos,
                'gerar_demonstracoes_financeiras' => (bool) $regra->gerar_demonstracoes_financeiras,
                'horizonte_meses' => $regra->horizonteEfetivo(),
                // O override cru e a cascata resolvida, como no `show` da
                // obrigacao: o formulario edita o primeiro e mostra o segundo.
                'alertas_dias' => $regra->alertas_dias,
                'alertas_efetivos' => $regra->alertasEfetivos(),
                'criado_em' => $regra->created_at?->toISOString(),
                'atualizado_em' => $regra->updated_at?->toISOString(),
            ],
            'existe' => $existe,
            'opcoes' => [
                'periodicidades' => RegraSocietaria::PERIODICIDADES,
                'alertas_padrao' => (array) config('societario.alertas_padrao', []),
            ],
        ];
    }

    /**
     * As obrigacoes criadas, no mesmo formato da lista -- a tela acrescenta na
     * tabela sem recarregar.
     *
     * @param Collection<int, ObrigacaoSocietaria> $criadas
     */
    private function resumoDasCriadas(Collection $criadas): array
    {
        if ($criadas->isEmpty()) {
            return [];
        }

        return $this->consultaBase()
            ->whereIn('id', $criadas->pluck('id'))
            ->orderBy('data_limite')
            ->orderBy('id')
            ->get()
            ->map(fn (ObrigacaoSocietaria $o) => $this->resumoDaObrigacao($o))
            ->all();
    }
}
