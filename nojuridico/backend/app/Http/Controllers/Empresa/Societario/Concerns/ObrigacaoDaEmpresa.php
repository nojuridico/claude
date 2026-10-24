<?php

namespace App\Http\Controllers\Empresa\Societario\Concerns;

use App\Models\Societario\ObrigacaoChecklistItem;
use App\Models\Societario\ObrigacaoDocumento;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Services\Societario\ObrigacaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * O que os tres controllers da obrigacao fazem igual: escopo por empresa, a
 * barreira da obrigacao encerrada, a traducao dos erros do servico e o formato
 * das respostas.
 *
 * A obrigacao, o checklist e os documentos sao o MESMO agregado servido por
 * controllers diferentes so porque as URIs sao diferentes; sem isto a terceira
 * copia das regras envelheceria diferente da primeira.
 */
trait ObrigacaoDaEmpresa
{
    protected function getEmpresaId(Request $request): int
    {
        return (int) $request->attributes->get('empresa_id');
    }

    /** A sociedade da empresa do contexto, ou null (o chamador responde 404). */
    protected function acharSociedade(Request $request, int $id): ?Sociedade
    {
        return Sociedade::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();
    }

    /** A obrigacao da empresa do contexto, ou null. Id alheio e 404, nunca 403. */
    protected function acharObrigacao(Request $request, int $id): ?ObrigacaoSocietaria
    {
        return ObrigacaoSocietaria::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();
    }

    protected function naoEncontrado(string $mensagem): JsonResponse
    {
        return response()->json(['message' => $mensagem], 404);
    }

    protected function obrigacaoNaoEncontrada(): JsonResponse
    {
        return $this->naoEncontrado('Obrigação societária não encontrada.');
    }

    protected function erro(string $codigo, string $mensagem): JsonResponse
    {
        return response()->json(['message' => $mensagem, 'codigo' => $codigo], 422);
    }

    /**
     * Obrigacao concluida ou cancelada nao recebe mais edicao nem mexida no
     * checklist: os dois estados sao um ponto final datado e assinado na
     * trilha, e reescrever o que se cobrava depois disso apagaria o motivo pelo
     * qual a obrigacao foi encerrada daquele jeito.
     */
    protected function barrarObrigacaoEncerrada(ObrigacaoSocietaria $obrigacao): ?JsonResponse
    {
        if ($obrigacao->estaAberta()) {
            return null;
        }

        return $this->erro(
            'obrigacao_encerrada',
            $obrigacao->estaConcluida()
                ? 'Esta obrigação está concluída e não pode mais ser alterada.'
                : 'Esta obrigação está cancelada e não pode mais ser alterada.'
        );
    }

    /** Traduz os codigos do `ObrigacaoService` em 422 com mensagem ao usuario. */
    protected function erroDoServico(RuntimeException $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'obrigacao_encerrada' => $this->erro(
                'obrigacao_encerrada',
                'Esta obrigação já está concluída ou cancelada.'
            ),
            'checklist_pendente' => $this->erro(
                'checklist_pendente',
                'Ainda há itens do checklist em aberto. Conclua-os ou use "concluir mesmo assim" com um motivo.'
            ),
            'motivo_obrigatorio' => $this->erro(
                'motivo_obrigatorio',
                'Explique o motivo em pelo menos '
                    . ObrigacaoService::MOTIVO_MINIMO . ' caracteres.'
            ),
            'ato_de_outra_sociedade' => $this->erro(
                'ato_de_outra_sociedade',
                'O ato informado é de outra sociedade e não pode cumprir esta obrigação.'
            ),
            'responsavel_invalido' => $this->erro(
                'responsavel_invalido',
                'O responsável precisa ser um usuário ativo desta empresa.'
            ),
            'status_invalido' => $this->erro(
                'status_invalido',
                'Por aqui a obrigação só anda entre "pendente" e "em andamento" — '
                    . 'para encerrar use concluir ou cancelar.'
            ),
            'tipo_imutavel' => $this->erro(
                'tipo_imutavel',
                'O tipo de uma obrigação gerada por regra não pode ser alterado.'
            ),
            default => throw $e,
        };
    }

    // ---------------------------------------------------------- respostas

    /**
     * A obrigacao como a lista, o calendario e a ficha a mostram.
     *
     * `checklist` vem como `{total, concluidos}` -- o "X/Y" da tela --, nao
     * como a lista de itens: numa pagina de 20 obrigacoes a lista inteira seria
     * carga morta. `criticidade` sai derivada, `responsavel` e `sociedade` como
     * pares id+nome, para a tabela nao precisar de uma segunda chamada.
     *
     * Prefere as contagens do `withCount` quando a query as trouxe; sem elas
     * consulta (e ai o chamador esta servindo UMA obrigacao, nao uma pagina).
     */
    protected function resumoDaObrigacao(ObrigacaoSocietaria $o): array
    {
        $sociedade = $o->relationLoaded('sociedade') ? $o->sociedade : $o->sociedade()->first();

        return [
            'id' => $o->id,
            'sociedade_id' => $o->sociedade_id,
            'sociedade' => $sociedade ? [
                'id' => $sociedade->id,
                'razao_social' => $sociedade->parte?->razao_social
                    ?: $sociedade->parte?->nome_fantasia,
            ] : null,
            'tipo' => $o->tipo,
            'titulo' => $o->titulo,
            'descricao' => $o->descricao,
            'data_limite' => $o->data_limite?->toDateString(),
            'status' => $o->status,
            'criticidade' => $o->criticidade,
            'recorrencia' => $o->recorrencia,
            'competencia' => $o->competencia,
            'origem' => $o->origem,
            'responsavel' => $this->resumoDoUsuario($o->responsavel),
            'checklist' => $this->contagemDoChecklist($o),
            'ato_id' => $o->ato_id,
            'administracao_id' => $o->administracao_id,
            'regra_origem_id' => $o->regra_origem_id,
            'alertas_dias' => $o->alertas_dias,
            'concluida_em' => $o->concluida_em?->toISOString(),
            'concluida_por' => $o->concluida_por,
            'cancelada_em' => $o->cancelada_em?->toISOString(),
            'cancelada_por' => $o->cancelada_por,
            'motivo_cancelamento' => $o->motivo_cancelamento,
            'criado_em' => $o->created_at?->toISOString(),
            'atualizado_em' => $o->updated_at?->toISOString(),
        ];
    }

    /** @return array{total: int, concluidos: int} */
    protected function contagemDoChecklist(ObrigacaoSocietaria $o): array
    {
        if ($o->checklist_total !== null) {
            return [
                'total' => (int) $o->checklist_total,
                'concluidos' => (int) ($o->checklist_concluidos ?? 0),
            ];
        }

        $itens = $o->relationLoaded('checklist') ? $o->checklist : $o->checklist()->get();

        return [
            'total' => $itens->count(),
            'concluidos' => $itens->where('concluido', true)->count(),
        ];
    }

    protected function resumoDoUsuario(mixed $usuario): ?array
    {
        if (! $usuario) {
            return null;
        }

        return ['id' => $usuario->id, 'nome' => $usuario->name];
    }

    protected function resumoDoItem(ObrigacaoChecklistItem $item): array
    {
        return [
            'id' => $item->id,
            'obrigacao_id' => $item->obrigacao_id,
            'ordem' => (int) $item->ordem,
            'descricao' => $item->descricao,
            'concluido' => (bool) $item->concluido,
            'concluido_por' => $this->resumoDoUsuario($item->concluidoPor),
            'concluido_em' => $item->concluido_em?->toISOString(),
        ];
    }

    /**
     * Um documento VINCULADO. `origem` diz de qual acervo ele veio, porque o
     * caminho de download e a tela de destino sao diferentes nos dois casos.
     */
    protected function resumoDoVinculo(ObrigacaoDocumento $vinculo): array
    {
        $documento = $vinculo->documento;
        $atoDocumento = $vinculo->atoDocumento;

        return [
            'id' => $vinculo->id,
            'obrigacao_id' => $vinculo->obrigacao_id,
            'origem' => $vinculo->documento_id ? 'documento' : 'ato_documento',
            'documento_id' => $vinculo->documento_id,
            'ato_documento_id' => $vinculo->ato_documento_id,
            'ato_id' => $atoDocumento?->ato_id,
            'titulo' => $vinculo->titulo
                ?: ($documento?->titulo ?: $atoDocumento?->nome_original),
            'nome' => $documento?->titulo ?: $atoDocumento?->nome_original,
            'papel' => $atoDocumento?->papel,
            'criado_em' => $vinculo->created_at?->toISOString(),
        ];
    }

    protected function resumoDoEvento(ObrigacaoEvento $evento): array
    {
        return [
            'id' => $evento->id,
            'tipo_evento' => $evento->tipo_evento,
            'descricao' => $evento->descricao,
            'dados' => $evento->dados,
            'criado_em' => $evento->created_at?->toISOString(),
            'user' => $this->resumoDoUsuario($evento->user),
        ];
    }

    /** O checklist inteiro, ja no formato da resposta. */
    protected function itensDaObrigacao(ObrigacaoSocietaria $obrigacao): array
    {
        return $obrigacao->checklist()
            ->with('concluidoPor:id,name')
            ->get()
            ->map(fn (ObrigacaoChecklistItem $item) => $this->resumoDoItem($item))
            ->all();
    }

    /** Os vinculos de documento, ja no formato da resposta. */
    protected function documentosDaObrigacao(ObrigacaoSocietaria $obrigacao): array
    {
        return $obrigacao->documentos()
            ->with(['documento:id,titulo', 'atoDocumento:id,ato_id,papel,nome_original'])
            ->orderBy('id')
            ->get()
            ->map(fn (ObrigacaoDocumento $v) => $this->resumoDoVinculo($v))
            ->all();
    }

    /**
     * Recarrega a obrigacao com o que o resumo precisa (sociedade, responsavel
     * e as contagens do checklist) -- uma consulta em vez de tres lazy loads.
     */
    protected function recarregarParaResumo(ObrigacaoSocietaria $obrigacao): ObrigacaoSocietaria
    {
        return $this->consultaBase()->findOrFail($obrigacao->id);
    }

    /** A query que toda resposta de obrigacao usa: eager loads + contagens. */
    protected function consultaBase(): \Illuminate\Database\Eloquent\Builder
    {
        return ObrigacaoSocietaria::query()
            ->with([
                'sociedade:id,parte_id',
                'sociedade.parte:id,razao_social,nome_fantasia',
                'responsavel:id,name',
            ])
            ->withCount([
                'checklist as checklist_total',
                'checklist as checklist_concluidos' => fn ($q) => $q->where('concluido', true),
            ]);
    }
}
