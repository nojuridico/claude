<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\CertidaoCategoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Certidoes\CatalogoTipos;
use App\Services\PermissaoService;

/**
 * `certidoes/tipos` -- C1/T4 da spec de certidoes v3: o catalogo de tipos,
 * numa tela nova (Configurações -> Tipos de certidão), SUBSTITUINDO a tela
 * antiga de categorias no menu.
 *
 * Mesma tabela (`certidao_categorias`) e mesmo controller de categorias
 * (`CertidaoCategoriaController`) continuam existindo, intactos -- a rota
 * antiga (`certidao-categorias`) e quem a tela antiga ainda usa, e nao pode
 * quebrar. Este controller so acrescenta os campos do catalogo (esfera,
 * exigida, validade padrao, ordem, palavras-chave, descricao) na mesma
 * linha.
 */
class CertidaoTipoController extends Controller
{
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            // (b) da semeadura: empresa sem NENHUM tipo ganha o catalogo
            // padrao ao abrir esta tela.
            (new CatalogoTipos())->garantirSeVazio($empresaId);

            $tipos = CertidaoCategoria::where('empresa_id', $empresaId)
                ->withCount('certidoes')
                ->orderBy('esfera')
                ->orderBy('ordem')
                ->orderBy('nome')
                ->get();

            return response()->json($tipos);
        } catch (\Exception $e) {
            Log::error('Erro ao listar tipos de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar tipos'], 500);
        }
    }

    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'ativa' => 'boolean',
            'exigida' => 'boolean',
            'esfera' => 'nullable|in:federal,estadual,municipal,trabalhista,judicial,cadastral,outra',
            'ordem' => 'nullable|integer',
            'validade_padrao_dias' => 'nullable|integer|min:1',
            'aviso_vencimento_dias' => 'nullable|integer|min:0|max:365',
            'palavras_chave' => 'nullable|array',
            'palavras_chave.*' => 'array',
            'descricao' => 'nullable|string|max:500',
        ]);

        try {
            $existe = CertidaoCategoria::where('empresa_id', $empresaId)
                ->whereRaw('LOWER(nome) = ?', [mb_strtolower($validated['nome'], 'UTF-8')])
                ->exists();

            if ($existe) {
                return response()->json(['message' => 'Já existe um tipo com este nome'], 422);
            }

            $tipo = CertidaoCategoria::create([
                ...$validated,
                'empresa_id' => $empresaId,
                'ativa' => $validated['ativa'] ?? true,
                'exigida' => $validated['exigida'] ?? false,
                'ordem' => $validated['ordem'] ?? 0,
            ]);

            return response()->json(['message' => 'Tipo criado com sucesso!', 'tipo' => $tipo], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar tipo de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar tipo'], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $tipo = CertidaoCategoria::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $tipo->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $validated = $request->validate([
                'nome' => 'sometimes|string|max:255',
                'ativa' => 'sometimes|boolean',
                'exigida' => 'sometimes|boolean',
                'esfera' => 'sometimes|nullable|in:federal,estadual,municipal,trabalhista,judicial,cadastral,outra',
                'ordem' => 'sometimes|integer',
                'validade_padrao_dias' => 'sometimes|nullable|integer|min:1',
                'aviso_vencimento_dias' => 'sometimes|nullable|integer|min:0|max:365',
                'palavras_chave' => 'sometimes|nullable|array',
                'palavras_chave.*' => 'array',
                'descricao' => 'sometimes|nullable|string|max:500',
            ]);

            if (isset($validated['nome'])) {
                $existe = CertidaoCategoria::where('empresa_id', $tipo->empresa_id)
                    ->whereRaw('LOWER(nome) = ?', [mb_strtolower($validated['nome'], 'UTF-8')])
                    ->where('id', '!=', $id)
                    ->exists();

                if ($existe) {
                    return response()->json(['message' => 'Já existe um tipo com este nome'], 422);
                }
            }

            $tipo->update($validated);

            return response()->json(['message' => 'Tipo atualizado!', 'tipo' => $tipo]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Tipo não encontrado'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Sem isto o catch generico abaixo transformava erro de
            // validacao em 500.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar tipo de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar tipo'], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $tipo = CertidaoCategoria::withCount('certidoes')->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $tipo->empresa_id, 'certidoes.excluir')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            if ($tipo->certidoes_count > 0) {
                return response()->json([
                    'message' => "Não é possível excluir. Este tipo possui {$tipo->certidoes_count} certidão(ões) vinculada(s).",
                ], 400);
            }

            $tipo->delete();

            return response()->json(['message' => 'Tipo excluído!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Tipo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir tipo de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir tipo'], 500);
        }
    }
}
