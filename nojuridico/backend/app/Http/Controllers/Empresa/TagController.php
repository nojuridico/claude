<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Documento;
use App\Models\NotificacaoExtrajudicial;
use App\Models\Procuracao;
use App\Models\Tag;
use App\Services\PermissaoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * CRUD do catalogo de tags da empresa e vinculo com os itens marcaveis
 * (Ajustes 09/26 -- item de PRIORIDADE ESPECIAL: os comentarios do
 * "Ajustes-09.26.pptx", slides 4/5/7, pediram tags "em quase todos os
 * itens"). Decisao do dono do produto: sistema NOVO e transversal, em
 * paralelo a "Categorias de Operação" (que continua como esta).
 *
 * Tags nao tem habilidade propria no catalogo (config/permissoes.php): elas
 * sao transversais aos tres modulos marcaveis, e inventar uma habilidade
 * nova exigiria mante-la em MAPA_MODULO_PLANO e nos seeders (ver
 * PermissaoService e CatalogoDeModulosTest) so pra decidir algo que os
 * modulos donos ja decidem sozinhos. Em vez disso:
 *
 *   - listar tags exige `visualizar` de PELO MENOS UM dos tres modulos;
 *   - criar/renomear/excluir tag (o catalogo) exige `editar` de PELO MENOS
 *     UM dos tres modulos -- quem administra qualquer um dos tipos marcaveis
 *     pode manter o catalogo compartilhado de tags;
 *   - vincular/desvincular tags EM UM ITEM exige a habilidade `editar` do
 *     modulo DONO DAQUELE item especifico (quem pode editar o documento
 *     pode etiqueta-lo -- e a mesma regra pedida no plano).
 */
class TagController extends Controller
{
    /** Apelidos do morph map (AppServiceProvider::boot) aceitos em `tipo`. */
    private const TIPOS_SUPORTADOS = [
        'documento' => Documento::class,
        'procuracao' => Procuracao::class,
        'notificacao_extrajudicial' => NotificacaoExtrajudicial::class,
    ];

    /** Habilidade de "editar" do modulo dono de cada tipo marcavel. */
    private const HABILIDADE_EDITAR_POR_TIPO = [
        'documento' => 'arquivos.editar',
        'procuracao' => 'procuracoes.editar',
        'notificacao_extrajudicial' => 'notificacoes_extrajudiciais.editar',
    ];

    /** Habilidade de "visualizar" de cada um dos tres modulos marcaveis. */
    private const HABILIDADES_VISUALIZAR = [
        'arquivos.visualizar',
        'procuracoes.visualizar',
        'notificacoes_extrajudiciais.visualizar',
    ];

    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    /**
     * Verdadeiro se o usuario tem QUALQUER uma das habilidades na empresa.
     * Nao usa PermissaoService::temAlgumaHabilidade porque ele resolve o
     * vinculo por dentro de getHabilidades() sem checar a flag `ativo` --
     * aqui cada checagem passa por PermissaoService::pode(), que usa
     * vinculoAtivo() e curto-circuita owner, igual a todo outro controller
     * do projeto.
     */
    private function podeEmAlgumModulo(Request $request, int $empresaId, array $habilidades): bool
    {
        foreach ($habilidades as $habilidade) {
            if (PermissaoService::pode($request->user(), $empresaId, $habilidade)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lista as tags da empresa com a contagem de uso (soma dos tres tipos
     * marcaveis) -- o front usa pra mostrar "usada em N itens" e pra decidir
     * se avisa antes de excluir.
     */
    public function index(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!$this->podeEmAlgumModulo($request, $empresaId, self::HABILIDADES_VISUALIZAR)) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $tags = Tag::where('empresa_id', $empresaId)
            ->withCount(['documentos', 'procuracoes', 'notificacoesExtrajudiciais'])
            ->orderBy('nome')
            ->get()
            ->map(fn (Tag $tag) => [
                'id' => $tag->id,
                'nome' => $tag->nome,
                'cor' => $tag->cor,
                'uso_total' => $tag->documentos_count + $tag->procuracoes_count + $tag->notificacoes_extrajudiciais_count,
            ]);

        return response()->json($tags);
    }

    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!$this->podeEmAlgumModulo($request, $empresaId, array_values(self::HABILIDADE_EDITAR_POR_TIPO))) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'cor' => 'nullable|string|max:7',
        ]);

        $nome = trim($validated['nome']);

        try {
            // Comparacao direta (=): a collation padrao do projeto
            // (utf8mb4_unicode_ci) ja ignora caixa, entao "Fiscal" e "fiscal"
            // colidem aqui igual colidiriam no unique index da migration.
            $existe = Tag::where('empresa_id', $empresaId)->where('nome', $nome)->exists();

            if ($existe) {
                return response()->json(['message' => 'Já existe uma tag com este nome'], 422);
            }

            $tag = Tag::create([
                'empresa_id' => $empresaId,
                'nome' => $nome,
                'cor' => $validated['cor'] ?? '#6366F1',
            ]);

            return response()->json([
                'id' => $tag->id,
                'nome' => $tag->nome,
                'cor' => $tag->cor,
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar tag: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar tag'], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $tag = Tag::findOrFail($id);

            // Checa a permissao contra a empresa DONA da tag, nao a do
            // contexto da requisicao -- mesmo padrao de
            // OperacaoCategoriaController::update: um ID de tag alheia deve
            // ser negado mesmo que, por algum motivo, o contexto bata.
            if (!$this->podeEmAlgumModulo($request, $tag->empresa_id, array_values(self::HABILIDADE_EDITAR_POR_TIPO))) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $validated = $request->validate([
                'nome' => 'sometimes|required|string|max:255',
                'cor' => 'sometimes|nullable|string|max:7',
            ]);

            if (array_key_exists('nome', $validated)) {
                $nome = trim($validated['nome']);

                $existe = Tag::where('empresa_id', $tag->empresa_id)
                    ->where('nome', $nome)
                    ->where('id', '!=', $tag->id)
                    ->exists();

                if ($existe) {
                    return response()->json(['message' => 'Já existe uma tag com este nome'], 422);
                }

                $tag->nome = $nome;
            }

            if (array_key_exists('cor', $validated) && $validated['cor']) {
                $tag->cor = $validated['cor'];
            }

            $tag->save();

            return response()->json([
                'id' => $tag->id,
                'nome' => $tag->nome,
                'cor' => $tag->cor,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Tag não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar tag: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar tag'], 500);
        }
    }

    /**
     * Exclui a tag e seus vinculos. O cascade de `taggables.tag_id` (FK na
     * migration) cuida sozinho de remover os vinculos -- nao precisa de
     * detach manual em cada um dos tres tipos.
     */
    public function destroy(Request $request, $id)
    {
        try {
            $tag = Tag::findOrFail($id);

            if (!$this->podeEmAlgumModulo($request, $tag->empresa_id, array_values(self::HABILIDADE_EDITAR_POR_TIPO))) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $tag->delete();

            return response()->json(['message' => 'Tag excluída']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Tag não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir tag: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir tag'], 500);
        }
    }

    /**
     * Substitui o CONJUNTO de tags de um item (documento, procuracao ou
     * notificacao extrajudicial) pelo conjunto enviado -- PUT idempotente,
     * nao PATCH incremental: o front manda a lista final marcada na tela,
     * e o `sync()` cuida de anexar o que entrou e remover o que saiu numa
     * chamada so.
     */
    public function vincular(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'tipo' => 'required|string|in:' . implode(',', array_keys(self::TIPOS_SUPORTADOS)),
            'id' => 'required|integer',
            'tag_ids' => 'array',
            'tag_ids.*' => 'integer',
        ]);

        $tipo = $validated['tipo'];
        $habilidade = self::HABILIDADE_EDITAR_POR_TIPO[$tipo];

        if (!PermissaoService::pode($request->user(), $empresaId, $habilidade)) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $modelClass = self::TIPOS_SUPORTADOS[$tipo];

        /** @var \Illuminate\Database\Eloquent\Model|null $item */
        $item = $modelClass::where('empresa_id', $empresaId)->find($validated['id']);

        if (!$item) {
            return response()->json(['message' => 'Item não encontrado'], 404);
        }

        $tagIds = collect($validated['tag_ids'] ?? [])->unique()->values();

        // Confere que TODAS as tags pertencem a mesma empresa do contexto --
        // sem isso, um tag_id de outra empresa entraria no vinculo (o
        // morphToMany por si so nao filtra por empresa, so pelo par
        // tag_id/taggable). E o isolamento multi-empresa do vinculo.
        $tagsValidas = Tag::where('empresa_id', $empresaId)->whereIn('id', $tagIds)->pluck('id');

        if ($tagsValidas->count() !== $tagIds->count()) {
            return response()->json(['message' => 'Uma ou mais tags não pertencem a esta empresa'], 422);
        }

        $item->tags()->sync($tagsValidas->all());

        return response()->json([
            'tags' => $item->tags()->get(['tags.id', 'tags.nome', 'tags.cor']),
        ]);
    }
}
