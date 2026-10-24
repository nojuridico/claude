<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use App\Services\UsuarioAvisoService;

class EmpresaController extends Controller
{
    public function index(Request $request)
    {
        $query = Empresa::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('razao_social', 'like', "%{$search}%")
                    ->orWhere('nome_fantasia', 'like', "%{$search}%")
                    ->orWhere('cnpj', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $empresas = $query->orderBy('razao_social')->paginate(15);

        return response()->json($empresas);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'tipo_pessoa' => 'required|in:PJ,PF',
            'razao_social' => 'required_if:tipo_pessoa,PJ|nullable|string|max:255',
            'nome_fantasia' => 'nullable|string|max:255',
            'cnpj' => 'required_if:tipo_pessoa,PJ|nullable|string|max:18|unique:empresas,cnpj',
            'cpf' => 'required_if:tipo_pessoa,PF|nullable|string|max:14|unique:empresas,cpf',
            'nome_completo' => 'required_if:tipo_pessoa,PF|nullable|string|max:255',
            'ie' => 'nullable|string|max:20',
            'email' => 'required|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'cep' => 'nullable|string|max:9',
            'logradouro' => 'nullable|string|max:255',
            'bairro' => 'nullable|string|max:100',
            'cidade' => 'nullable|string|max:100',
            'numero' => 'nullable|string|max:20',
            'uf' => 'nullable|string|max:2',
            'ativo' => 'nullable|boolean',
            // Campos opcionais do usuário owner
            'criar_usuario' => 'nullable|boolean',
            'usuario_nome' => 'required_if:criar_usuario,true|nullable|string|max:255',
            'usuario_email' => 'required_if:criar_usuario,true|nullable|email|max:255|unique:users,email',
            'usuario_senha' => 'required_if:criar_usuario,true|nullable|string|min:6',
        ]);

        DB::beginTransaction();

        try {
            // Cria a empresa
            $empresa = Empresa::create([
                'tipo_pessoa' => $validated['tipo_pessoa'],
                'razao_social' => $validated['razao_social'] ?? $validated['nome_completo'] ?? null,
                'nome_fantasia' => $validated['nome_fantasia'] ?? null,
                'cnpj' => $validated['cnpj'] ?? null,
                'cpf' => $validated['cpf'] ?? null,
                'nome_completo' => $validated['nome_completo'] ?? null,
                'ie' => $validated['ie'] ?? null,
                'email' => $validated['email'],
                'telefone' => $validated['telefone'] ?? null,
                'cep' => $validated['cep'] ?? null,
                'logradouro' => $validated['logradouro'] ?? null,
                'bairro' => $validated['bairro'] ?? null,
                'cidade' => $validated['cidade'] ?? null,
                'numero' => $validated['numero'] ?? null,
                'uf' => $validated['uf'] ?? null,
                'ativo' => $validated['ativo'] ?? true,
            ]);

            // Se solicitado, cria o usuário owner
            if (!empty($validated['criar_usuario'])) {
                $user = User::create([
                    'name' => $validated['usuario_nome'],
                    'email' => $validated['usuario_email'],
                    'password' => Hash::make($validated['usuario_senha']),
                    'tipo' => 'empresa',
                    'ativo' => true,
                ]);

                // Vincula o usuário à empresa como owner
                $vinculo = UserEmpresa::create([
                    'user_id' => $user->id,
                    'empresa_id' => $empresa->id,
                    'is_owner' => true,
                ]);

                // Boas-vindas por e-mail (com a senha) + aviso no sino. Aqui a
                // empresa NASCE com este usuario: nao ha equipe a quem avisar
                // ainda, e o sino fica vazio de proposito. O aviso passa pelo
                // mesmo caminho das outras duas portas para nao divergir quando
                // houver.
                UsuarioAvisoService::avisarCriacao(
                    $user,
                    $validated['usuario_senha'],
                    $empresa->razao_social,
                    [$vinculo],
                );

                $empresa->load('usuarios');
            }

            DB::commit();

            return response()->json($empresa, 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao criar empresa: ' . $e->getMessage()], 500);
        }
    }

    public function show(Empresa $empresa)
    {
        $empresa->load('usuarios');
        return response()->json($empresa);
    }

    public function update(Request $request, Empresa $empresa)
    {
        $validated = $request->validate([
            'tipo_pessoa' => 'required|in:PJ,PF',
            'razao_social' => 'required_if:tipo_pessoa,PJ|nullable|string|max:255',
            'nome_fantasia' => 'nullable|string|max:255',
            'cnpj' => 'required_if:tipo_pessoa,PJ|nullable|string|max:18|unique:empresas,cnpj,' . $empresa->id,
            'cpf' => 'required_if:tipo_pessoa,PF|nullable|string|max:14|unique:empresas,cpf,' . $empresa->id,
            'nome_completo' => 'required_if:tipo_pessoa,PF|nullable|string|max:255',
            'ie' => 'nullable|string|max:20',
            'email' => 'required|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'cep' => 'nullable|string|max:9',
            'logradouro' => 'nullable|string|max:255',
            'bairro' => 'nullable|string|max:100',
            'cidade' => 'nullable|string|max:100',
            'numero' => 'nullable|string|max:20',
            'uf' => 'nullable|string|max:2',
            'ativo' => 'nullable|boolean',
        ]);

        if ($validated['tipo_pessoa'] === 'PF') {
            $validated['razao_social'] = $validated['razao_social'] ?? $validated['nome_completo'] ?? $empresa->razao_social;
        }

        $empresa->update($validated);

        return response()->json($empresa);
    }

    public function destroy(Empresa $empresa)
    {
        // Verificar se há assinaturas vinculadas
        $assinaturasCount = \App\Models\Assinatura::where('empresa_id', $empresa->id)->count();
        if ($assinaturasCount > 0) {
            return response()->json([
                'message' => "Não é possível excluir esta empresa. Existem {$assinaturasCount} assinatura(s) vinculada(s)."
            ], 422);
        }

        // Verificar se há usuários vinculados
        $usuariosCount = \App\Models\UserEmpresa::where('empresa_id', $empresa->id)->count();
        if ($usuariosCount > 0) {
            return response()->json([
                'message' => "Não é possível excluir esta empresa. Existem {$usuariosCount} usuário(s) vinculado(s)."
            ], 422);
        }

        $empresa->delete();

        return response()->json(['message' => 'Empresa excluída com sucesso.']);
    }

    /**
     * Inicia a exportacao dos dados da empresa (dump SQL + arquivos anexados
     * organizados em pastas, num ZIP). Roda em segundo plano (depois da
     * resposta ser enviada) pra empresas com muitos dados nao estourarem o
     * timeout da requisicao — o admin acompanha o status e baixa quando
     * estiver pronto.
     */
    public function exportar(Empresa $empresa)
    {
        $exportacao = \App\Models\ExportacaoEmpresa::create([
            'empresa_id' => $empresa->id,
            'status' => 'pendente',
        ]);

        \App\Jobs\ExportarEmpresaJob::dispatch($exportacao->id)->afterResponse();

        return response()->json($exportacao, 202);
    }

    /**
     * Lista as exportacoes recentes da empresa (pra acompanhar o status).
     */
    public function exportacoes(Empresa $empresa)
    {
        $exportacoes = \App\Models\ExportacaoEmpresa::where('empresa_id', $empresa->id)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return response()->json($exportacoes);
    }

    /**
     * Baixa o ZIP de uma exportacao ja concluida.
     */
    public function baixarExportacao(\App\Models\ExportacaoEmpresa $exportacao)
    {
        if ($exportacao->status !== 'concluido' || !$exportacao->caminho_arquivo || !file_exists($exportacao->caminho_arquivo)) {
            return response()->json(['message' => 'Exportação ainda não está pronta.'], 404);
        }

        return response()->download($exportacao->caminho_arquivo, $exportacao->nome_arquivo ?: 'exportacao.zip');
    }
}
