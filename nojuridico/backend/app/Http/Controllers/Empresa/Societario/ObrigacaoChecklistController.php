<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\ObrigacaoDaEmpresa;
use App\Http\Requests\Empresa\Societario\ObrigacaoRequest;
use App\Models\Societario\ObrigacaoChecklistItem;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * O checklist da obrigacao: adicionar, editar, remover, marcar e reordenar.
 *
 * Os itens nascem do template do tipo (`config('societario.checklists')`), mas
 * a partir da a lista e da obrigacao -- e por isso ela se edita: cada empresa
 * tem um passo a mais ou a menos, e o template so precisa acertar o comeco.
 *
 * Toda escrita aqui exige que a obrigacao esteja ABERTA: mexer no checklist de
 * uma obrigacao ja concluida reescreveria a evidencia de como ela foi cumprida.
 */
class ObrigacaoChecklistController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    use ObrigacaoDaEmpresa;

    /** Acrescenta um passo -- no fim da fila, salvo `ordem` explicita. */
    public function store(Request $request, int $obrigacaoId): JsonResponse
    {
        [$obrigacao, $erro] = $this->obrigacaoEditavel($request, $obrigacaoId);
        if ($erro) {
            return $erro;
        }

        $dados = $request->validate(ObrigacaoRequest::regrasItemNovo(), ObrigacaoRequest::mensagens());

        $item = ObrigacaoChecklistItem::create([
            'empresa_id' => $obrigacao->empresa_id,
            'obrigacao_id' => $obrigacao->id,
            'ordem' => $dados['ordem'] ?? ((int) $obrigacao->checklist()->max('ordem') + 1),
            'descricao' => $dados['descricao'],
            'concluido' => false,
        ]);

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_CHECKLIST_ALTERADO,
            $request->user(),
            "Item \"{$item->descricao}\" adicionado ao checklist.",
            ['acao' => 'adicionado', 'item_id' => $item->id, 'descricao' => $item->descricao],
        );

        return $this->respostaDoChecklist($obrigacao, 'Item adicionado ao checklist.', 201);
    }

    /** Edita a descricao (e, se vier, a posicao) de um item. */
    public function update(Request $request, int $obrigacaoId, int $itemId): JsonResponse
    {
        [$obrigacao, $erro] = $this->obrigacaoEditavel($request, $obrigacaoId);
        if ($erro) {
            return $erro;
        }

        $item = $this->acharItem($obrigacao, $itemId);
        if (! $item) {
            return $this->naoEncontrado('Item do checklist não encontrado.');
        }

        $dados = $request->validate(ObrigacaoRequest::regrasItemEdicao(), ObrigacaoRequest::mensagens());
        $antes = $item->descricao;

        $item->fill(array_intersect_key($dados, array_flip(['descricao', 'ordem'])));
        $item->save();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_CHECKLIST_ALTERADO,
            $request->user(),
            'Item do checklist editado.',
            ['acao' => 'editado', 'item_id' => $item->id, 'de' => $antes, 'para' => $item->descricao],
        );

        return $this->respostaDoChecklist($obrigacao, 'Item atualizado.');
    }

    /** Remove um passo da lista. */
    public function destroy(Request $request, int $obrigacaoId, int $itemId): JsonResponse
    {
        [$obrigacao, $erro] = $this->obrigacaoEditavel($request, $obrigacaoId);
        if ($erro) {
            return $erro;
        }

        $item = $this->acharItem($obrigacao, $itemId);
        if (! $item) {
            return $this->naoEncontrado('Item do checklist não encontrado.');
        }

        $descricao = $item->descricao;
        $item->delete();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_CHECKLIST_ALTERADO,
            $request->user(),
            "Item \"{$descricao}\" removido do checklist.",
            ['acao' => 'removido', 'item_id' => $itemId, 'descricao' => $descricao],
        );

        return $this->respostaDoChecklist($obrigacao, 'Item removido do checklist.');
    }

    /**
     * Marca ou desmarca o item.
     *
     * Desmarcar LIMPA autor e data: o par "concluido por / em" descreve a
     * conclusao que vale agora; guardar quem marcou de uma vez que foi
     * desfeita seria trilha, e trilha e o que os eventos guardam.
     */
    public function toggle(Request $request, int $obrigacaoId, int $itemId): JsonResponse
    {
        [$obrigacao, $erro] = $this->obrigacaoEditavel($request, $obrigacaoId);
        if ($erro) {
            return $erro;
        }

        $item = $this->acharItem($obrigacao, $itemId);
        if (! $item) {
            return $this->naoEncontrado('Item do checklist não encontrado.');
        }

        $concluindo = ! $item->concluido;

        $item->concluido = $concluindo;
        $item->concluido_por = $concluindo ? $request->user()?->id : null;
        $item->concluido_em = $concluindo ? now() : null;
        $item->save();

        $obrigacao->registrarEvento(
            $concluindo
                ? ObrigacaoEvento::EVENTO_CHECKLIST_ITEM_CONCLUIDO
                : ObrigacaoEvento::EVENTO_CHECKLIST_ITEM_REABERTO,
            $request->user(),
            $concluindo
                ? "Item \"{$item->descricao}\" concluído."
                : "Item \"{$item->descricao}\" reaberto.",
            ['item_id' => $item->id, 'descricao' => $item->descricao],
        );

        return $this->respostaDoChecklist(
            $obrigacao,
            $concluindo ? 'Item concluído.' : 'Item reaberto.'
        );
    }

    /**
     * Reordena pela lista de ids: posicao 1 e o primeiro id recebido.
     *
     * Id de outra obrigacao e 422 e nao 404: o pedido chegou na obrigacao
     * certa, mas descreve uma ordem que nao existe -- e nenhuma parte dele e
     * aplicada.
     */
    public function ordem(Request $request, int $obrigacaoId): JsonResponse
    {
        [$obrigacao, $erro] = $this->obrigacaoEditavel($request, $obrigacaoId);
        if ($erro) {
            return $erro;
        }

        $dados = $request->validate(ObrigacaoRequest::regrasOrdem(), ObrigacaoRequest::mensagens());
        $pedidos = array_values(array_unique(array_map('intval', $dados['itens'])));

        $meus = $obrigacao->checklist()->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (array_diff($pedidos, $meus) !== []) {
            return $this->erro(
                'itens_invalidos',
                'A lista de ordenação tem itens que não pertencem a esta obrigação.'
            );
        }

        // Os que o cliente nao citou vao para o fim, preservando a ordem atual:
        // reordenar a parte visivel da lista nao pode sumir com o resto.
        $ordenados = [...$pedidos, ...array_values(array_diff($meus, $pedidos))];

        DB::transaction(function () use ($ordenados, $obrigacao) {
            foreach ($ordenados as $posicao => $id) {
                ObrigacaoChecklistItem::where('obrigacao_id', $obrigacao->id)
                    ->where('id', $id)
                    ->update(['ordem' => $posicao + 1]);
            }
        });

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_CHECKLIST_ALTERADO,
            $request->user(),
            'Checklist reordenado.',
            ['acao' => 'reordenado', 'ordem' => $ordenados],
        );

        return $this->respostaDoChecklist($obrigacao, 'Checklist reordenado.');
    }

    // ------------------------------------------------------------ internos

    /**
     * Gate + escopo + barreira da obrigacao encerrada, numa chamada.
     *
     * @return array{0: ?ObrigacaoSocietaria, 1: ?JsonResponse}
     */
    private function obrigacaoEditavel(Request $request, int $obrigacaoId): array
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return [null, $erro];
        }

        $obrigacao = $this->acharObrigacao($request, $obrigacaoId);
        if (! $obrigacao) {
            return [null, $this->obrigacaoNaoEncontrada()];
        }

        if ($erro = $this->barrarObrigacaoEncerrada($obrigacao)) {
            return [null, $erro];
        }

        return [$obrigacao, null];
    }

    /** O item TEM de ser desta obrigacao; id de outra e 404. */
    private function acharItem(ObrigacaoSocietaria $obrigacao, int $itemId): ?ObrigacaoChecklistItem
    {
        return $obrigacao->checklist()->where('id', $itemId)->first();
    }

    /**
     * Toda mutacao devolve a mesma coisa: a lista inteira e o contador da
     * obrigacao -- a tela repinta o checklist e o "X/Y" sem uma segunda
     * chamada, e sem precisar remontar a lista por conta propria.
     */
    private function respostaDoChecklist(ObrigacaoSocietaria $obrigacao, string $mensagem, int $codigo = 200): JsonResponse
    {
        return response()->json([
            'message' => $mensagem,
            'itens' => $this->itensDaObrigacao($obrigacao),
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
        ], $codigo);
    }
}
