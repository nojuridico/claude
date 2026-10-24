<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PastaController extends Controller
{
    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Obter empresa_id do header ou session
     */
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }


    public function index(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar pastas.'], 403);
        }

        // Retornar todas as pastas com contagem de documentos e hierarquia
        $pastas = Pasta::where('empresa_id', $empresaId)
            ->whereNull('pasta_pai_id') // Apenas pastas raiz
            ->with([
                'children' => function ($query) {
                    $query->withCount('documentos')
                        ->with([
                            'children' => function ($q) {
                                $q->withCount('documentos');
                            }
                        ]);
                }
            ])
            ->withCount('documentos')
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get();

        // Também retornar lista flat para facilitar seleção
        $todasPastas = Pasta::where('empresa_id', $empresaId)
            ->withCount('documentos')
            ->orderBy('nome')
            ->get();

        return response()->json([
            'hierarquia' => $pastas,
            'todas' => $todasPastas,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar pastas.'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'cor' => 'nullable|string|max:20',
            'pasta_pai_id' => 'nullable|exists:pastas,id',
            'sigilosa' => 'nullable|boolean',
        ], [
            'nome.required' => 'O nome da pasta é obrigatório.',
        ]);

        try {
            DB::beginTransaction();

            $pasta = Pasta::create([
                'empresa_id' => $empresaId,
                'pasta_pai_id' => $validated['pasta_pai_id'] ?? null,
                'nome' => $validated['nome'],
                'cor' => $validated['cor'] ?? null,
                'sigilosa' => (bool) ($validated['sigilosa'] ?? false),
            ]);

            // Quem cria uma pasta sigilosa entra na lista de acesso com linha
            // propria — nao por regra implicita. Assim a pessoa nao perde
            // acesso a propria pasta, o nome aparece na tela e o owner pode
            // remover depois se quiser restringir.
            if ($pasta->sigilosa) {
                PastaAcesso::firstOrCreate([
                    'pasta_id' => $pasta->id,
                    'user_id' => $request->user()->id,
                    'grupo_id' => null,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Pasta criada com sucesso!',
                'pasta' => $pasta,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao criar pasta: ' . $e->getMessage()], 500);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar pastas.'], 403);
        }

        $pasta = Pasta::where('empresa_id', $empresaId)
            ->withCount('documentos')
            ->find($id);

        if (!$pasta) {
            return response()->json(['message' => 'Pasta não encontrada.'], 404);
        }

        return response()->json($pasta);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para editar pastas.'], 403);
        }

        $pasta = Pasta::where('empresa_id', $empresaId)->find($id);

        if (!$pasta) {
            return response()->json(['message' => 'Pasta não encontrada.'], 404);
        }

        $validated = $request->validate([
            'sigilosa' => 'nullable|boolean',
            'nome' => 'required|string|max:255',
            'cor' => 'nullable|string|max:20',
        ]);

        try {
            DB::beginTransaction();

            $eraSigilosa = (bool) $pasta->sigilosa;
            $pasta->update($validated);

            // Marcou agora: quem marcou entra na lista, pelo mesmo motivo de
            // quem cria a pasta ja sigilosa.
            if (!$eraSigilosa && $pasta->fresh()->sigilosa) {
                PastaAcesso::firstOrCreate([
                    'pasta_id' => $pasta->id,
                    'user_id' => $request->user()->id,
                    'grupo_id' => null,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Pasta atualizada com sucesso!',
                'pasta' => $pasta,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao atualizar pasta: ' . $e->getMessage()], 500);
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.excluir')) {
            return response()->json(['message' => 'Sem permissão para excluir pastas.'], 403);
        }

        $pasta = Pasta::where('empresa_id', $empresaId)
            ->withCount('documentos')
            ->find($id);

        if (!$pasta) {
            return response()->json(['message' => 'Pasta não encontrada.'], 404);
        }

        if ($pasta->documentos_count > 0) {
            return response()->json([
                'message' => 'Não é possível excluir esta pasta pois ela contém documentos.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $pasta->delete();

            DB::commit();

            return response()->json(['message' => 'Pasta excluída com sucesso!']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao excluir pasta: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Move pasta para dentro de outra pasta ou para a raiz
     * POST /empresa/pastas/{id}/mover
     */
    public function mover(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para mover pastas.'], 403);
        }

        $pasta = Pasta::where('empresa_id', $empresaId)->find($id);

        if (!$pasta) {
            return response()->json(['message' => 'Pasta não encontrada.'], 404);
        }

        $validated = $request->validate([
            'pasta_pai_id' => 'nullable|exists:pastas,id',
        ]);

        // Não pode mover para si mesma
        if ($validated['pasta_pai_id'] == $id) {
            return response()->json(['message' => 'Não é possível mover uma pasta para dentro dela mesma.'], 422);
        }

        // Verificar se pasta pai pertence à mesma empresa
        if ($validated['pasta_pai_id']) {
            $pastaPai = Pasta::where('empresa_id', $empresaId)->find($validated['pasta_pai_id']);
            if (!$pastaPai) {
                return response()->json(['message' => 'Pasta pai não encontrada.'], 404);
            }

            // Verificar se não está tentando mover para um filho (evitar loop)
            $filhos = $this->getAllChildrenIds($pasta);
            if (in_array($validated['pasta_pai_id'], $filhos)) {
                return response()->json(['message' => 'Não é possível mover uma pasta para dentro de uma subpasta dela.'], 422);
            }
        }

        try {
            DB::beginTransaction();

            $pasta->update([
                'pasta_pai_id' => $validated['pasta_pai_id'],
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Pasta movida com sucesso!',
                'pasta' => $pasta->fresh(['parent']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao mover pasta: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Retorna todos os IDs de subpastas recursivamente
     */
    private function getAllChildrenIds(Pasta $pasta): array
    {
        $ids = [];
        foreach ($pasta->children as $child) {
            $ids[] = $child->id;
            $ids = array_merge($ids, $this->getAllChildrenIds($child));
        }
        return $ids;
    }

    /**
     * Quem pode mexer no sigilo e na lista de uma pasta: o owner, ou quem ja
     * tem acesso a ela. Sem isso, alguem de fora se autoconcederia acesso.
     */
    private function podeGerenciarSigilo(Request $request, Pasta $pasta): bool
    {
        $empresaId = (int) $this->getEmpresaId($request);
        $user = $request->user();

        if (!PermissaoService::pode($user, $empresaId, 'arquivos.editar')) {
            return false;
        }

        return PastaAcessoService::podeAcessar($user, $pasta);
    }

    public function acessos(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        $pasta = Pasta::where('empresa_id', $empresaId)->findOrFail($id);

        if (!$this->podeGerenciarSigilo($request, $pasta)) {
            return response()->json(['message' => 'Sem permissão para ver os acessos desta pasta.'], 403);
        }

        $lista = PastaAcesso::with(['grupo:id,nome', 'user:id,name,email'])
            ->where('pasta_id', $pasta->id)
            ->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'tipo' => $a->grupo_id ? 'grupo' : 'usuario',
                'nome' => $a->grupo_id ? ($a->grupo->nome ?? '—') : ($a->user->name ?? $a->user->email ?? '—'),
                'grupo_id' => $a->grupo_id,
                'user_id' => $a->user_id,
            ]);

        return response()->json($lista);
    }

    public function adicionarAcesso(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        $pasta = Pasta::where('empresa_id', $empresaId)->findOrFail($id);

        if (!$this->podeGerenciarSigilo($request, $pasta)) {
            return response()->json(['message' => 'Sem permissão para liberar acesso nesta pasta.'], 403);
        }

        $validated = $request->validate([
            'grupo_id' => 'nullable|integer|exists:grupos,id',
            'user_id' => 'nullable|integer|exists:users,id',
        ]);

        $temGrupo = !empty($validated['grupo_id']);
        $temUsuario = !empty($validated['user_id']);

        if ($temGrupo === $temUsuario) {
            return response()->json([
                'message' => 'Informe um grupo OU uma pessoa, não os dois.',
                'errors' => ['grupo_id' => ['Informe um grupo ou uma pessoa.']],
            ], 422);
        }

        $acesso = PastaAcesso::firstOrCreate([
            'pasta_id' => $pasta->id,
            'grupo_id' => $validated['grupo_id'] ?? null,
            'user_id' => $validated['user_id'] ?? null,
        ]);

        PastaAcessoService::limparCache();

        return response()->json(['message' => 'Acesso liberado.', 'acesso' => $acesso], 201);
    }

    public function removerAcesso(Request $request, int $id, int $acessoId): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        $pasta = Pasta::where('empresa_id', $empresaId)->findOrFail($id);

        if (!$this->podeGerenciarSigilo($request, $pasta)) {
            return response()->json(['message' => 'Sem permissão para remover acesso nesta pasta.'], 403);
        }

        PastaAcesso::where('pasta_id', $pasta->id)->where('id', $acessoId)->delete();
        PastaAcessoService::limparCache();

        return response()->json(['message' => 'Acesso removido.']);
    }
}
