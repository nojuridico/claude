<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Services\AdocaoModeloService;
use App\Services\DocxHtmlService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A biblioteca de minutas, do ponto de vista da empresa.
 *
 * So leitura e adocao. A curadoria continua sendo do admin — esta tela nao
 * cria, edita nem apaga nada em `modelos_admin`.
 */
class BibliotecaController extends Controller
{
    private function empresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    public function index(Request $request): JsonResponse
    {
        $empresaId = $this->empresaId($request);

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para ver a biblioteca.'], 403);
        }

        $query = ModeloAdmin::where('ativo', true)->with('categoriaRel:id,nome');

        if ($request->filled('busca')) {
            $busca = $request->input('busca');
            $query->where(function ($q) use ($busca) {
                $q->where('nome', 'like', "%{$busca}%")
                    ->orWhere('descricao', 'like', "%{$busca}%");
            });
        }

        if ($request->filled('categoria_id')) {
            $query->where('categoria_id', $request->integer('categoria_id'));
        }

        $pagina = $query->orderBy('nome')->paginate(24);

        // Uma consulta so para saber o que a empresa ja tem, em vez de uma por
        // linha da vitrine.
        $adotados = Modelo::where('empresa_id', $empresaId)
            ->whereIn('modelo_admin_id', $pagina->pluck('id'))
            ->pluck('id', 'modelo_admin_id');

        $pagina->getCollection()->transform(fn (ModeloAdmin $m) => [
            'id' => $m->id,
            'nome' => $m->nome,
            'descricao' => $m->descricao,
            'categoria' => $m->categoriaRel?->nome ?? $m->categoria,
            'categoria_id' => $m->categoria_id,
            'versao' => $m->versao,
            'ja_adotado' => $adotados->has($m->id),
            'modelo_id' => $adotados->get($m->id),
        ]);

        return response()->json($pagina);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->empresaId($request);

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para ver a biblioteca.'], 403);
        }

        $modelo = ModeloAdmin::where('ativo', true)->with('categoriaRel:id,nome')->findOrFail($id);
        $adotado = AdocaoModeloService::jaAdotado($modelo, $empresaId);

        return response()->json([
            'id' => $modelo->id,
            'nome' => $modelo->nome,
            'descricao' => $modelo->descricao,
            'categoria' => $modelo->categoriaRel?->nome ?? $modelo->categoria,
            'versao' => $modelo->versao,
            'partes_labels' => $modelo->partes_labels,
            'conteudo_html' => DocxHtmlService::conteudo(
                $modelo->tipo_template,
                $modelo->conteudo_html,
                $modelo->arquivo_docx
            ),
            'ja_adotado' => $adotado !== null,
            'modelo_id' => $adotado?->id,
        ]);
    }

    public function adotar(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->empresaId($request);

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para adicionar modelos.'], 403);
        }

        $modelo = ModeloAdmin::where('ativo', true)->findOrFail($id);
        $jaExistia = AdocaoModeloService::jaAdotado($modelo, $empresaId) !== null;

        $copia = AdocaoModeloService::adotar($modelo, $empresaId, $request->user());

        return response()->json([
            'modelo' => $copia,
            'ja_existia' => $jaExistia,
            'message' => $jaExistia
                ? 'Este modelo já estava nos seus modelos.'
                : 'Modelo adicionado aos seus modelos.',
        ]);
    }
}
