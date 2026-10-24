<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Parte;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use App\Services\PermissaoService;

class ParteController extends Controller
{
    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Obter empresa_id da sessão/request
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


    /**
     * Mantem o cadastro funcionando mesmo quando uma migration nova ainda nao
     * foi aplicada no banco em producao.
     */
    private function filtrarColunasPartes(array $dados): array
    {
        static $colunas = null;

        $colunas ??= array_flip(Schema::getColumnListing('partes'));

        return array_intersect_key($dados, $colunas);
    }

    /**
     * Listar partes da empresa
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'partes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar partes'], 403);
            }

            $query = Parte::where('empresa_id', $empresaId);

            // Esconder partes "placeholder" geradas apenas pelo link mas ainda nao preenchidas pelo destinatario.
            // Sao registros vazios criados pelo "Gerar Link" que nunca foram submetidos.
            $query->where(function ($q) {
                $q->where('status_cadastro', '!=', 'pendente')
                    ->orWhereNotNull('nome_fantasia')
                    ->orWhereNotNull('razao_social')
                    ->orWhereNotNull('documento')
                    ->orWhereNotNull('email');
            });

            // Filtros
            if ($request->filled('tipo')) {
                $query->where('tipo', $request->tipo);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('nome_fantasia', 'like', "%{$search}%")
                        ->orWhere('razao_social', 'like', "%{$search}%")
                        ->orWhere('documento', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            }

            $partes = $query->orderBy('nome_fantasia')
                ->orderBy('razao_social')
                ->get();

            return response()->json($partes);
        } catch (\Exception $e) {
            Log::error('Erro ao listar partes: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar partes'], 500);
        }
    }

    /**
     * Criar nova parte
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar partes'], 403);
        }

        $validated = $request->validate([
            'tipo' => 'required|in:pf,pj',
            'documento' => 'nullable|string|max:20',
            'nome_fantasia' => 'nullable|string|max:255',
            'razao_social' => 'nullable|string|max:255',
            'representante_legal_nome' => 'nullable|string|max:255',
            'documento_representante_legal' => 'nullable|string|max:20',
            'email_representante' => 'nullable|email|max:255',
            'telefone_representante' => 'nullable|string|max:20',
            'cep' => 'nullable|string|max:10',
            'logradouro' => 'nullable|string|max:255',
            'numero' => 'nullable|string|max:20',
            'bairro' => 'nullable|string|max:255',
            'cidade' => 'nullable|string|max:255',
            'uf' => 'nullable|string|max:2',
            'complemento' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'estado_civil' => 'nullable|string|max:40',
            'regime_casamento' => 'nullable|string|max:60',
            'profissao' => 'nullable|string|max:120',
            'nacionalidade' => 'nullable|string|max:60',
            'conjuge' => 'boolean',
            'conjuge_nome' => 'nullable|string|max:255',
            'conjuge_documento' => 'nullable|string|max:20',
            'conjuge_telefone' => 'nullable|string|max:20',
            'conjuge_email' => 'nullable|email|max:255',
            'conjuge_endereco_diferente' => 'boolean',
            'conjuge_cep' => 'nullable|string|max:10',
            'conjuge_logradouro' => 'nullable|string|max:255',
            'conjuge_numero' => 'nullable|string|max:20',
            'conjuge_complemento' => 'nullable|string|max:255',
            'conjuge_bairro' => 'nullable|string|max:255',
            'conjuge_cidade' => 'nullable|string|max:255',
            'conjuge_uf' => 'nullable|string|max:2',
            'conjuge_nacionalidade' => 'nullable|string|max:60',
            'conjuge_profissao' => 'nullable|string|max:120',
            'ativo' => 'boolean',
        ]);

        // Validar que tem pelo menos nome_fantasia ou razao_social
        if (empty($validated['nome_fantasia']) && empty($validated['razao_social'])) {
            return response()->json(['message' => 'Informe o Nome Fantasia ou Razão Social'], 422);
        }

        try {
            $parte = DB::transaction(function () use ($validated, $empresaId) {
                $dados = [
                    ...$validated,
                    'empresa_id' => $empresaId,
                    'ativo' => $validated['ativo'] ?? true,
                    'conjuge' => $validated['conjuge'] ?? false,
                ];

                return Parte::create($this->filtrarColunasPartes($dados));
            });

            return response()->json([
                'message' => 'Parte criada com sucesso!',
                'parte' => $parte
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar parte: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar parte. Tente novamente.'], 500);
        }
    }

    /**
     * Exibir uma parte
     */
    public function show(Request $request, $id)
    {
        try {
            $parte = Parte::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $parte->empresa_id, 'partes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar esta parte'], 403);
            }

            return response()->json($parte);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Parte não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar parte: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar parte'], 500);
        }
    }

    /**
     * Atualizar parte
     */
    public function update(Request $request, $id)
    {
        try {
            $parte = Parte::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $parte->empresa_id, 'partes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta parte'], 403);
            }

            $validated = $request->validate([
                'tipo' => 'required|in:pf,pj',
                'documento' => 'nullable|string|max:20',
                'nome_fantasia' => 'nullable|string|max:255',
                'razao_social' => 'nullable|string|max:255',
                'representante_legal_nome' => 'nullable|string|max:255',
                'documento_representante_legal' => 'nullable|string|max:20',
                'email_representante' => 'nullable|email|max:255',
                'telefone_representante' => 'nullable|string|max:20',
                'cep' => 'nullable|string|max:10',
                'logradouro' => 'nullable|string|max:255',
                'numero' => 'nullable|string|max:20',
                'bairro' => 'nullable|string|max:255',
                'cidade' => 'nullable|string|max:255',
                'uf' => 'nullable|string|max:2',
                'complemento' => 'nullable|string|max:255',
                'email' => 'nullable|email|max:255',
                'telefone' => 'nullable|string|max:20',
                'documento_rg_cnh' => 'nullable|string',
                'documento_cartao_cnpj' => 'nullable|string',
                'documento_contrato_social' => 'nullable|string',
                'documento_representante' => 'nullable|string',
                'estado_civil' => 'nullable|string|max:40',
                'regime_casamento' => 'nullable|string|max:60',
                'profissao' => 'nullable|string|max:120',
                'nacionalidade' => 'nullable|string|max:60',
                'conjuge' => 'boolean',
                'conjuge_nome' => 'nullable|string|max:255',
                'conjuge_documento' => 'nullable|string|max:20',
                'conjuge_telefone' => 'nullable|string|max:20',
                'conjuge_email' => 'nullable|email|max:255',
                'conjuge_endereco_diferente' => 'boolean',
                'conjuge_cep' => 'nullable|string|max:10',
                'conjuge_logradouro' => 'nullable|string|max:255',
                'conjuge_numero' => 'nullable|string|max:20',
                'conjuge_complemento' => 'nullable|string|max:255',
                'conjuge_bairro' => 'nullable|string|max:255',
                'conjuge_cidade' => 'nullable|string|max:255',
                'conjuge_uf' => 'nullable|string|max:2',
                'conjuge_nacionalidade' => 'nullable|string|max:60',
                'conjuge_profissao' => 'nullable|string|max:120',
                'ativo' => 'boolean',
            ]);

            // Validar que tem pelo menos nome_fantasia ou razao_social
            if (empty($validated['nome_fantasia']) && empty($validated['razao_social'])) {
                return response()->json(['message' => 'Informe o Nome Fantasia ou Razão Social'], 422);
            }

            DB::transaction(function () use ($parte, $validated) {
                $parte->update($this->filtrarColunasPartes($validated));
            });

            return response()->json([
                'message' => 'Parte atualizada com sucesso!',
                'parte' => $parte->fresh()
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Parte não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar parte: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar parte. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir parte
     */
    public function destroy(Request $request, $id)
    {
        try {
            $parte = Parte::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $parte->empresa_id, 'partes.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir esta parte'], 403);
            }

            DB::transaction(function () use ($parte) {
                $parte->delete();
            });

            return response()->json(['message' => 'Parte excluída com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Parte não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir parte: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir parte. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir varias partes em massa.
     * Apenas partes SEM vinculos (documentos/procuracoes) sao excluidas; as demais sao
     * retornadas no array `bloqueadas` com o motivo, sem afetar a transacao.
     */
    public function excluirEmMassa(Request $request)
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:partes,id',
        ]);

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.excluir')) {
            return response()->json(['message' => 'Sem permissão para excluir partes'], 403);
        }

        $partes = Parte::where('empresa_id', $empresaId)
            ->whereIn('id', $request->input('ids'))
            ->get();

        $excluidas = [];
        $bloqueadas = [];

        DB::transaction(function () use ($partes, &$excluidas, &$bloqueadas) {
            foreach ($partes as $parte) {
                $temDocumento = DB::table('documento_partes')
                    ->where('parte_id', $parte->id)
                    ->exists();
                $temProcuracao = DB::table('procuracoes')
                    ->where(function ($q) use ($parte) {
                        $q->where('parte_outorgante_id', $parte->id)
                          ->orWhere('parte_outorgado_id', $parte->id);
                    })
                    ->exists();

                if ($temDocumento || $temProcuracao) {
                    $bloqueadas[] = [
                        'id' => $parte->id,
                        'nome' => $parte->nome_fantasia ?: $parte->razao_social ?: 'Sem nome',
                        'motivo' => 'Possui vínculos com documentos ou procurações',
                    ];
                    continue;
                }

                $parte->delete();
                $excluidas[] = $parte->id;
            }
        });

        return response()->json([
            'message' => count($excluidas) . ' parte(s) excluída(s).'
                . (count($bloqueadas) > 0
                    ? ' ' . count($bloqueadas) . ' não puderam ser excluídas (com vínculos).'
                    : ''),
            'excluidas' => $excluidas,
            'bloqueadas' => $bloqueadas,
        ]);
    }

    /**
     * Upload de documento
     */
    public function uploadDocumento(Request $request, $id)
    {
        try {
            $parte = Parte::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $parte->empresa_id, 'partes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta parte'], 403);
            }

            $request->validate([
                'tipo_documento' => 'required|in:documento_rg_cnh,documento_cartao_cnpj,documento_contrato_social,documento_representante',
                'arquivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:102400', // 100MB
            ]);

            $tipoDocumento = $request->tipo_documento;
            $arquivo = $request->file('arquivo');

            if (!$arquivo->isValid()) {
                return response()->json(['message' => 'Arquivo inválido ou corrompido'], 422);
            }

            // Gerar nome único mantendo extensão original
            $extensao = $arquivo->getClientOriginalExtension();
            $nomeArquivo = $parte->id . '_' . $tipoDocumento . '_' . time() . '.' . $extensao;

            // Diretório de destino
            $diretorio = 'partes/' . $parte->empresa_id;

            // Salvar arquivo no disco public
            $path = $arquivo->storeAs($diretorio, $nomeArquivo, 'public');

            if (!$path) {
                Log::error('Falha ao salvar arquivo para parte: ' . $parte->id);
                return response()->json(['message' => 'Falha ao salvar arquivo'], 500);
            }

            // Gerar URL completa
            $url = asset('storage/' . $path);

            // Atualizar parte com o caminho
            $parte->update([
                $tipoDocumento => $url
            ]);

            Log::info('Documento enviado com sucesso', [
                'parte_id' => $parte->id,
                'tipo' => $tipoDocumento,
                'path' => $path,
                'url' => $url
            ]);

            return response()->json([
                'message' => 'Documento enviado com sucesso!',
                'url' => $url
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Parte não encontrada'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao enviar documento: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json(['message' => 'Erro ao enviar documento. Tente novamente.'], 500);
        }
    }

    /**
     * Remover documento
     */
    public function removeDocumento(Request $request, $id)
    {
        try {
            $parte = Parte::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $parte->empresa_id, 'partes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta parte'], 403);
            }

            $request->validate([
                'tipo_documento' => 'required|in:documento_rg_cnh,documento_cartao_cnpj,documento_contrato_social,documento_representante',
            ]);

            $tipoDocumento = $request->tipo_documento;
            $urlAtual = $parte->{$tipoDocumento};

            if ($urlAtual) {
                // Extrair path do arquivo a partir da URL
                $path = str_replace(asset('storage/'), '', $urlAtual);

                // Deletar arquivo do storage
                if (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                    Log::info('Documento removido do storage', [
                        'parte_id' => $parte->id,
                        'tipo' => $tipoDocumento,
                        'path' => $path
                    ]);
                }
            }

            // Limpar campo no banco
            $parte->update([
                $tipoDocumento => null
            ]);

            return response()->json([
                'message' => 'Documento removido com sucesso!'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Parte não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao remover documento: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao remover documento. Tente novamente.'], 500);
        }
    }

    /**
     * Download de documento
     */
    public function downloadDocumento(Request $request, $id, $tipo)
    {
        try {
            $parte = Parte::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $parte->empresa_id, 'partes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar esta parte'], 403);
            }

            $tiposValidos = ['documento_rg_cnh', 'documento_cartao_cnpj', 'documento_contrato_social', 'documento_representante'];
            if (!in_array($tipo, $tiposValidos)) {
                return response()->json(['message' => 'Tipo de documento inválido'], 422);
            }

            $url = $parte->{$tipo};
            if (!$url) {
                return response()->json(['message' => 'Documento não encontrado'], 404);
            }

            // Extrair path do arquivo a partir da URL
            $path = str_replace(asset('storage/'), '', $url);
            $fullPath = storage_path('app/public/' . $path);

            if (!file_exists($fullPath)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor'], 404);
            }

            // Obter nome do arquivo
            $nomeArquivo = basename($path);

            // Retornar download
            return response()->download($fullPath, $nomeArquivo);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Parte não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao baixar documento: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao baixar documento. Tente novamente.'], 500);
        }
    }

    /**
     * Download da planilha modelo para importação
     */
    public function modeloPlanilha()
    {
        $headers = [
            'tipo',
            'documento',
            'nome_fantasia',
            'razao_social',
            'representante_legal_nome',
            'documento_representante_legal',
            'email_representante',
            'telefone_representante',
            'cep',
            'logradouro',
            'numero',
            'bairro',
            'cidade',
            'uf',
            'complemento',
            'email',
            'telefone',
        ];

        $exemplo = [
            'pf',
            '12345678900',
            'João da Silva',
            '',
            '',
            '',
            '',
            '(11)99999-0000',
            '01001-000',
            'Rua Exemplo',
            '100',
            'Centro',
            'São Paulo',
            'SP',
            'Sala 1',
            'joao@email.com',
            '(11)99999-0000',
        ];

        $csv = "\xEF\xBB\xBF"; // BOM UTF-8
        $csv .= implode(';', $headers) . "\n";
        $csv .= implode(';', $exemplo) . "\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename=modelo_partes.csv',
        ]);
    }

    /**
     * Importar partes via planilha CSV
     */
    public function importar(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar partes'], 403);
        }

        $request->validate([
            'arquivo' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $arquivo = $request->file('arquivo');
        $conteudo = file_get_contents($arquivo->getRealPath());

        // Remove BOM
        $conteudo = preg_replace('/^\xEF\xBB\xBF/', '', $conteudo);

        $linhas = preg_split('/\r\n|\r|\n/', $conteudo);
        $linhas = array_filter($linhas, fn($l) => trim($l) !== '');

        if (count($linhas) < 2) {
            return response()->json(['message' => 'Planilha vazia ou sem dados (apenas cabeçalho).'], 422);
        }

        // Detectar delimitador
        $headerLine = $linhas[0];
        $delimitador = substr_count($headerLine, ';') >= substr_count($headerLine, ',') ? ';' : ',';

        $headers = array_map('trim', str_getcsv(array_shift($linhas), $delimitador));

        $camposPermitidos = [
            'tipo',
            'documento',
            'nome_fantasia',
            'razao_social',
            'representante_legal_nome',
            'documento_representante_legal',
            'email_representante',
            'telefone_representante',
            'cep',
            'logradouro',
            'numero',
            'bairro',
            'cidade',
            'uf',
            'complemento',
            'email',
            'telefone',
        ];

        $importados = 0;
        $erros = [];

        foreach ($linhas as $index => $linha) {
            $numLinha = $index + 2; // +1 header, +1 base-1
            $valores = array_map('trim', str_getcsv($linha, $delimitador));

            if (count($valores) < 2)
                continue;

            $dados = [];
            foreach ($headers as $i => $header) {
                $header = mb_strtolower(trim($header));
                if (in_array($header, $camposPermitidos) && isset($valores[$i])) {
                    $dados[$header] = $valores[$i] ?: null;
                }
            }

            // Limpar documento (remover pontos, traços, barras)
            if (!empty($dados['documento'])) {
                $dados['documento'] = preg_replace('/\D/', '', $dados['documento']);
            }
            if (!empty($dados['documento_representante_legal'])) {
                $dados['documento_representante_legal'] = preg_replace('/\D/', '', $dados['documento_representante_legal']);
            }

            // Inferir tipo pelo tamanho do documento se não informado
            if (empty($dados['tipo']) && !empty($dados['documento'])) {
                $dados['tipo'] = strlen($dados['documento']) <= 11 ? 'pf' : 'pj';
            }
            $dados['tipo'] = $dados['tipo'] ?? 'pf';

            // Validar nome mínimo
            if (empty($dados['nome_fantasia']) && empty($dados['razao_social'])) {
                $erros[] = "Linha {$numLinha}: Nome Fantasia ou Razão Social é obrigatório.";
                continue;
            }

            try {
                Parte::create([
                    ...$dados,
                    'empresa_id' => $empresaId,
                    'ativo' => true,
                ]);
                $importados++;
            } catch (\Exception $e) {
                $erros[] = "Linha {$numLinha}: " . $e->getMessage();
            }
        }

        return response()->json([
            'message' => "{$importados} parte(s) importada(s) com sucesso!",
            'importados' => $importados,
            'erros' => $erros,
        ]);
    }

    /**
     * Gerar link de cadastro externo (cria parte vazia com token)
     */
    public function gerarLinkCadastro(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para esta ação.'], 403);
        }

        $semExpiracao = $request->boolean('sem_expiracao');
        $horasValidade = $semExpiracao ? null : (int) $request->input('horas_validade', 48);

        $parte = Parte::create([
            'empresa_id' => $empresaId,
            'tipo' => 'pf',
            'status_cadastro' => 'pendente',
        ]);

        $token = $parte->gerarToken($horasValidade);

        $frontendUrl = rtrim(config('app.frontend_url', request()->getSchemeAndHttpHost()), '/');
        $link = "{$frontendUrl}/cadastro-parte/{$token}";

        return response()->json([
            'message' => 'Link de cadastro gerado com sucesso!',
            'link' => $link,
            'token' => $token,
            'expira_em' => $parte->token_expira_em,
            'sem_expiracao' => $semExpiracao,
            'parte_id' => $parte->id,
        ]);
    }

    /**
     * Gerar/renovar link para parte existente (atualização de dados)
     */
    public function gerarLinkParte(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.editar')) {
            return response()->json(['message' => 'Sem permissão para esta ação.'], 403);
        }

        $semExpiracao = $request->boolean('sem_expiracao');
        $horasValidade = $semExpiracao ? null : (int) $request->input('horas_validade', 48);

        $parte = Parte::where('empresa_id', $empresaId)->findOrFail($id);
        $token = $parte->gerarToken($horasValidade);

        $frontendUrl = rtrim(config('app.frontend_url', request()->getSchemeAndHttpHost()), '/');
        $link = "{$frontendUrl}/cadastro-parte/{$token}";

        return response()->json([
            'message' => 'Link de atualização gerado!',
            'link' => $link,
            'token' => $token,
            'expira_em' => $parte->token_expira_em,
            'sem_expiracao' => $semExpiracao,
        ]);
    }

    /**
     * Aprovar cadastro de parte
     */
    public function aprovar(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.editar')) {
            return response()->json(['message' => 'Sem permissão para esta ação.'], 403);
        }

        $parte = Parte::where('empresa_id', $empresaId)->findOrFail($id);
        $parte->update([
            'status_cadastro' => 'aprovada',
            'observacao_status' => null,
        ]);

        return response()->json(['message' => 'Parte aprovada com sucesso!']);
    }

    /**
     * Reprovar cadastro de parte
     */
    public function reprovar(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!PermissaoService::pode($request->user(), $empresaId, 'partes.editar')) {
            return response()->json(['message' => 'Sem permissão para esta ação.'], 403);
        }

        $request->validate([
            'observacao' => 'nullable|string|max:1000',
        ]);

        $parte = Parte::where('empresa_id', $empresaId)->findOrFail($id);
        $parte->update([
            'status_cadastro' => 'reprovada',
            'observacao_status' => $request->input('observacao', 'Cadastro reprovado'),
        ]);

        return response()->json(['message' => 'Parte reprovada.']);
    }
}
