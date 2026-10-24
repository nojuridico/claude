<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCampo;
use App\Models\ModeloAdminCategoria;
use App\Services\AdocaoModeloService;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ModeloAdminController extends Controller
{
    /**
     * Listar modelos do admin (master templates).
     */
    public function index(Request $request)
    {
        try {
            $query = ModeloAdmin::with(['criadoPor'])
                ->withCount('copias');

            if ($request->filled('categoria')) {
                $query->where('categoria', $request->categoria);
            }

            if ($request->filled('ativo')) {
                $query->where('ativo', $request->boolean('ativo'));
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('nome', 'like', "%{$search}%")
                        ->orWhere('descricao', 'like', "%{$search}%")
                        ->orWhere('categoria', 'like', "%{$search}%");
                });
            }

            return response()->json($query->orderBy('nome')->get());
        } catch (\Exception $e) {
            Log::error('Erro ao listar modelos admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar modelos'], 500);
        }
    }

    /**
     * Listar categorias cadastradas (para o select do form).
     * Retorna nomes das categorias ativas + nomes em uso (caso existam strings legadas).
     */
    public function categorias()
    {
        $cadastradas = ModeloAdminCategoria::where('ativa', true)
            ->orderBy('nome')
            ->pluck('nome');

        $emUso = ModeloAdmin::query()
            ->whereNotNull('categoria')
            ->where('categoria', '!=', '')
            ->distinct()
            ->pluck('categoria');

        return response()->json($cadastradas->merge($emUso)->unique()->values());
    }

    public function show(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::with(['criadoPor', 'campos'])
                ->withCount('copias')
                ->findOrFail($id);

            return response()->json($modelo);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'categoria' => 'nullable|string|max:100',
            'descricao' => 'nullable|string',
            'partes_labels' => 'nullable|string',
            'tipo_template' => 'nullable|string|in:docx,html',
            'conteudo_html' => 'nullable|string',
            'arquivo' => 'nullable|file|mimes:docx|max:51200',
            'versao' => 'nullable|string|max:20',
            'ativo' => 'boolean',
        ]);

        $tipoTemplate = $validated['tipo_template'] ?? 'docx';

        if ($tipoTemplate === 'docx' && !$request->hasFile('arquivo')) {
            return response()->json(['message' => 'O arquivo DOCX é obrigatório para modelos do tipo DOCX.'], 422);
        }
        if ($tipoTemplate === 'html' && empty($validated['conteudo_html'])) {
            return response()->json(['message' => 'O conteúdo HTML é obrigatório para modelos do tipo HTML.'], 422);
        }

        try {
            $modelo = DB::transaction(function () use ($request, $validated, $tipoTemplate) {
                $path = null;

                if ($request->hasFile('arquivo')) {
                    $arquivo = $request->file('arquivo');
                    $extensao = $arquivo->getClientOriginalExtension();
                    $nomeArquivo = 'modelo_admin_' . time() . '_' . uniqid() . '.' . $extensao;
                    $path = $arquivo->storeAs('modelos_admin', $nomeArquivo, 'public');
                }

                return ModeloAdmin::create([
                    'nome' => $validated['nome'],
                    'categoria' => $validated['categoria'] ?? null,
                    'categoria_id' => ModeloAdminCategoria::idParaNome($validated['categoria'] ?? null),
                    'descricao' => $validated['descricao'] ?? null,
                    'partes_labels' => isset($validated['partes_labels']) ? json_decode($validated['partes_labels'], true) : null,
                    'arquivo_docx' => $path,
                    'tipo_template' => $tipoTemplate,
                    'conteudo_html' => $tipoTemplate === 'html' ? ($validated['conteudo_html'] ?? null) : null,
                    'versao' => $validated['versao'] ?? '1.0',
                    'ativo' => $validated['ativo'] ?? true,
                    'created_by' => $request->user()->id,
                ]);
            });

            return response()->json([
                'message' => 'Modelo criado com sucesso!',
                'modelo' => $modelo->load('criadoPor'),
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar modelo. Tente novamente.'], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::findOrFail($id);

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
                'categoria' => 'nullable|string|max:100',
                'descricao' => 'nullable|string',
                'partes_labels' => 'nullable',
                'versao' => 'nullable|string|max:20',
                'ativo' => 'boolean',
                'tipo_template' => 'nullable|string|in:docx,html',
                'conteudo_html' => 'nullable|string',
                'arquivo' => 'sometimes|file|mimes:docx|max:51200',
            ]);

            DB::transaction(function () use ($request, $modelo, $validated) {
                if ($request->hasFile('arquivo')) {
                    $arquivo = $request->file('arquivo');

                    if ($modelo->arquivo_docx && Storage::disk('public')->exists($modelo->arquivo_docx)) {
                        Storage::disk('public')->delete($modelo->arquivo_docx);
                    }

                    $extensao = $arquivo->getClientOriginalExtension();
                    $nomeArquivo = 'modelo_admin_' . time() . '_' . uniqid() . '.' . $extensao;
                    $path = $arquivo->storeAs('modelos_admin', $nomeArquivo, 'public');
                    if ($path) {
                        $modelo->arquivo_docx = $path;
                    }
                }

                $partesLabels = $validated['partes_labels'] ?? $modelo->partes_labels;
                if (is_string($partesLabels)) {
                    $partesLabels = json_decode($partesLabels, true);
                }

                $modelo->update([
                    'nome' => $validated['nome'],
                    'categoria' => $validated['categoria'] ?? null,
                    'categoria_id' => ModeloAdminCategoria::idParaNome($validated['categoria'] ?? null),
                    'descricao' => $validated['descricao'] ?? null,
                    'partes_labels' => $partesLabels,
                    'tipo_template' => $validated['tipo_template'] ?? $modelo->tipo_template,
                    'conteudo_html' => $validated['conteudo_html'] ?? $modelo->conteudo_html,
                    'versao' => $validated['versao'] ?? $modelo->versao,
                    'ativo' => $validated['ativo'] ?? $modelo->ativo,
                ]);
            });

            return response()->json([
                'message' => 'Modelo atualizado com sucesso!',
                'modelo' => $modelo->fresh(['criadoPor', 'campos']),
                'copias_count' => $modelo->copias()->count(),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar modelo. Tente novamente.'], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::findOrFail($id);

            DB::transaction(function () use ($modelo) {
                if ($modelo->arquivo_docx) {
                    $fullPath = Storage::disk('public')->path($modelo->arquivo_docx);
                    if (file_exists($fullPath)) {
                        unlink($fullPath);
                    }
                }
                $modelo->delete();
            });

            return response()->json(['message' => 'Modelo excluído com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir modelo. Tente novamente.'], 500);
        }
    }

    /**
     * Upload de arquivo DOCX (substitui o atual).
     */
    public function uploadArquivo(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::findOrFail($id);

            $request->validate([
                'arquivo' => 'required|file|mimes:docx|max:51200',
            ]);

            $arquivo = $request->file('arquivo');
            if (!$arquivo->isValid()) {
                return response()->json(['message' => 'Arquivo inválido ou corrompido'], 422);
            }

            if ($modelo->arquivo_docx) {
                $fullPath = Storage::disk('public')->path($modelo->arquivo_docx);
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }

            $extensao = $arquivo->getClientOriginalExtension();
            $nomeArquivo = 'modelo_admin_' . $modelo->id . '_' . time() . '.' . $extensao;
            $path = $arquivo->storeAs('modelos_admin', $nomeArquivo, 'public');

            if (!$path) {
                return response()->json(['message' => 'Falha ao salvar arquivo'], 500);
            }

            $modelo->arquivo_docx = $path;
            $modelo->save();

            return response()->json([
                'message' => 'Arquivo atualizado com sucesso!',
                'path' => $path,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao enviar arquivo modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao enviar arquivo.'], 500);
        }
    }

    /**
     * Download do arquivo do modelo master.
     */
    public function download(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::findOrFail($id);

            if (!$modelo->arquivo_docx) {
                return response()->json(['message' => 'Este modelo não possui arquivo anexado.'], 404);
            }

            $fullPath = Storage::disk('public')->path($modelo->arquivo_docx);
            if (!file_exists($fullPath)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor.'], 404);
            }

            $filename = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $modelo->nome) . '.docx';
            return response()->download($fullPath, $filename);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao baixar modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao baixar modelo.'], 500);
        }
    }

    /**
     * Salvar campos do modelo master.
     */
    public function salvarCampos(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::findOrFail($id);

            $validated = $this->validarCamposDoModelo($request);

            DB::transaction(function () use ($modelo, $validated) {
                $modelo->campos()->delete();

                foreach ($validated['campos'] as $index => $campo) {
                    ModeloAdminCampo::create([
                        'modelo_admin_id' => $modelo->id,
                        'variavel' => $campo['variavel'],
                        'label' => $campo['label'],
                        'texto_ajuda' => $campo['texto_ajuda'] ?? null,
                        'tipo' => $campo['tipo'],
                        'mascara' => $campo['mascara'] ?? 'nenhuma',
                        'tamanho' => $campo['tamanho'] ?? 50,
                        'obrigatorio' => $campo['obrigatorio'] ?? true,
                        'origem' => $campo['origem'],
                        'tabela_origem' => $campo['tabela_origem'] ?? null,
                        'campo_origem' => $campo['campo_origem'] ?? null,
                        'papel_parte' => $campo['papel_parte'] ?? null,
                        'opcoes' => $campo['opcoes'] ?? null,
                        'formula' => $campo['formula'] ?? null,
                        'valor_padrao' => $campo['valor_padrao'] ?? null,
                        'ordem' => $campo['ordem'] ?? $index,
                    ]);
                }
            });

            return response()->json([
                'message' => 'Campos salvos com sucesso!',
                'campos' => $modelo->fresh()->campos,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao salvar campos modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao salvar campos.'], 500);
        }
    }

    /**
     * Mesma validacao de App\Http\Controllers\Empresa\ModeloController — ver
     * o comentario la para o motivo do `after()` (select/radio precisam de
     * opcoes, calculado precisa de formula).
     */
    private function validarCamposDoModelo(Request $request): array
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'campos' => 'required|array',
            'campos.*.variavel' => 'required|string|max:100',
            'campos.*.label' => 'required|string|max:255',
            'campos.*.texto_ajuda' => 'nullable|string|max:1000',
            'campos.*.tipo' => 'required|in:texto,numero,moeda,data,textarea,select,assinatura,multiselect,checkbox,radio,percentual,calculado',
            'campos.*.mascara' => 'nullable|in:nenhuma,cpf,cnpj,cep,telefone,celular,moeda',
            'campos.*.tamanho' => 'nullable|integer|min:25|max:100',
            'campos.*.obrigatorio' => 'boolean',
            'campos.*.origem' => 'required|in:avulsa,sistema',
            'campos.*.tabela_origem' => 'nullable|string|max:100',
            'campos.*.campo_origem' => 'nullable|string|max:100',
            'campos.*.papel_parte' => 'nullable|string|max:50',
            'campos.*.opcoes' => 'nullable|array',
            'campos.*.opcoes.*' => 'nullable|string|max:255',
            'campos.*.formula' => 'nullable|string|max:500',
            'campos.*.valor_padrao' => 'nullable|string|max:255',
            'campos.*.ordem' => 'integer',
        ]);

        $validator->after(function ($validator) use ($request) {
            foreach ((array) $request->input('campos', []) as $index => $campo) {
                $tipo = $campo['tipo'] ?? null;

                if (in_array($tipo, ['select', 'multiselect', 'radio'], true)) {
                    $qtdOpcoes = count(array_filter((array) ($campo['opcoes'] ?? []), fn ($o) => trim((string) $o) !== ''));
                    if ($qtdOpcoes < 2) {
                        $validator->errors()->add("campos.{$index}.opcoes", 'Campos de seleção (dropdown, múltipla escolha ou rádio) precisam de pelo menos 2 opções.');
                    }
                }

                if ($tipo === 'calculado' && trim((string) ($campo['formula'] ?? '')) === '') {
                    $validator->errors()->add("campos.{$index}.formula", 'Campos calculados precisam de uma fórmula.');
                }
            }
        });

        return $validator->validate();
    }

    /**
     * Listar empresas que já receberam (têm cópia) deste modelo.
     */
    public function copiasEmpresas(Request $request, $id)
    {
        $modelo = ModeloAdmin::findOrFail($id);

        // 'modeloAdmin:id,versao' e 'origem_versao' evitam N+1: o accessor
        // `desatualizado` do Modelo (em $appends) faz lazy load de modeloAdmin
        // por linha quando ele nao vem pre-carregado, e precisa de origem_versao.
        $empresasComCopia = $modelo->copias()
            ->with(['empresa:id,nome_fantasia,razao_social', 'modeloAdmin:id,versao'])
            ->get(['id', 'empresa_id', 'modelo_admin_id', 'origem_versao', 'updated_at']);

        return response()->json($empresasComCopia);
    }

    /**
     * Enviar (criar) este modelo nas empresas selecionadas.
     * Pula empresas que já tenham cópia (modelo_admin_id = X).
     */
    public function enviarParaEmpresas(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::with('campos')->findOrFail($id);

            $validated = $request->validate([
                'empresa_ids' => 'required|array|min:1',
                'empresa_ids.*' => 'integer|exists:empresas,id',
            ]);

            $criadas = [];
            $puladas = [];

            DB::transaction(function () use ($modelo, $validated, $request, &$criadas, &$puladas) {
                foreach ($validated['empresa_ids'] as $empresaId) {
                    if (AdocaoModeloService::jaAdotado($modelo, $empresaId)) {
                        $puladas[] = $empresaId;
                        continue;
                    }

                    AdocaoModeloService::adotar($modelo, $empresaId, $request->user());
                    $criadas[] = $empresaId;
                }
            });

            return response()->json([
                'message' => count($criadas) . ' empresa(s) receberam o modelo. ' . count($puladas) . ' já possuíam.',
                'criadas' => $criadas,
                'puladas' => $puladas,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao enviar modelo para empresas: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao enviar modelo. Tente novamente.'], 500);
        }
    }

    /**
     * Propagar atualização do modelo master para as cópias das empresas.
     * Sobrescreve nome, categoria, descricao, partes_labels, conteudo_html,
     * arquivo_docx, tipo_template, versao e re-cria os campos.
     */
    public function propagarAtualizacao(Request $request, $id)
    {
        try {
            $modelo = ModeloAdmin::with('campos')->findOrFail($id);

            $validated = $request->validate([
                'empresa_ids' => 'nullable|array',
                'empresa_ids.*' => 'integer|exists:empresas,id',
            ]);

            $copiasQuery = Modelo::where('modelo_admin_id', $modelo->id);
            if (!empty($validated['empresa_ids'])) {
                $copiasQuery->whereIn('empresa_id', $validated['empresa_ids']);
            }

            $atualizadas = [];

            DB::transaction(function () use ($modelo, $copiasQuery, &$atualizadas) {
                $copias = $copiasQuery->get();

                foreach ($copias as $copia) {
                    // Copia primeiro, apaga o antigo so depois do update() bem
                    // sucedido. Com o throw de copiarArquivo(), uma falha de
                    // copia agora desfaz a transacao sem ter apagado nada — a
                    // ordem inversa deixava a copia da empresa apontando para
                    // caminho vazio.
                    $arquivoAntigo = $copia->arquivo_docx;

                    $novoPath = AdocaoModeloService::copiarArquivo($modelo->arquivo_docx, $copia->empresa_id);

                    $copia->update([
                        'nome' => $modelo->nome,
                        'categoria' => $modelo->categoria,
                        'descricao' => $modelo->descricao,
                        'partes_labels' => $modelo->partes_labels,
                        'arquivo_docx' => $novoPath,
                        'tamanho_bytes' => $novoPath ? Storage::disk('public')->size($novoPath) : null,
                        'tipo_template' => $modelo->tipo_template,
                        'conteudo_html' => $modelo->conteudo_html,
                        'versao' => $modelo->versao,
                        'origem_versao' => $modelo->versao,
                    ]);

                    if ($arquivoAntigo && $arquivoAntigo !== $novoPath) {
                        $oldPath = Storage::disk('public')->path($arquivoAntigo);
                        if (file_exists($oldPath)) {
                            @unlink($oldPath);
                        }
                    }

                    $copia->campos()->delete();
                    AdocaoModeloService::copiarCampos($modelo, $copia);

                    $atualizadas[] = $copia->empresa_id;
                }
            });

            return response()->json([
                'message' => count($atualizadas) . ' empresa(s) tiveram o modelo atualizado.',
                'atualizadas' => $atualizadas,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao propagar atualização modelo admin: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao propagar atualização. Tente novamente.'], 500);
        }
    }

    /**
     * Analisa um arquivo (DOCX/PDF) e sugere metadados de modelo (nome/categoria/descricao) via IA.
     * Usa a configuracao de IA global do admin.
     */
    public function analisarMetadadosIa(Request $request)
    {
        try {
            $request->validate([
                'arquivo' => 'required|file|mimes:pdf,doc,docx|max:51200',
            ]);

            $arquivo = $request->file('arquivo');
            $fullPath = $arquivo->getRealPath();
            $mimeType = $arquivo->getMimeType();
            $extensao = strtolower($arquivo->getClientOriginalExtension() ?: '');
            $isDocx = in_array($extensao, ['doc', 'docx']) || in_array($mimeType, [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/msword',
            ]);

            $systemPrompt = <<<SYSTEM
Voce e um assistente juridico que ajuda a catalogar modelos de contratos brasileiros.
Analise o documento e extraia metadados para cadastro do MODELO no sistema.

Responda APENAS em JSON valido, sem markdown, sem blocos de codigo. Use o formato:
{
    "nome": "Nome curto e descritivo do modelo (ex: 'Contrato de Prestacao de Servicos')",
    "categoria": "Categoria juridica curta (ex: 'Prestacao de Servicos', 'Locacao', 'NDA', 'Compra e Venda')",
    "descricao": "Descricao em 1-2 frases sobre o objetivo e uso deste modelo"
}

Regras:
- O nome deve ser generico (sem nomes de partes especificas), pois e um modelo reutilizavel.
- A categoria deve ser curta (1-3 palavras) e padronizada.
- A descricao deve explicar QUANDO usar o modelo, sem repetir o nome.
- Se nao conseguir identificar algum campo, use null.
SYSTEM;

            if ($isDocx) {
                try {
                    $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
                    $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
                    ob_start();
                    $htmlWriter->save('php://output');
                    $html = ob_get_clean() ?: '';
                } catch (\Throwable $e) {
                    Log::error('Falha ao ler DOCX para analise IA do modelo admin', ['error' => $e->getMessage()]);
                    return response()->json([
                        'success' => false,
                        'message' => 'Nao foi possivel ler este arquivo Word. Tente converter para PDF.',
                    ], 422);
                }

                $texto = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $texto = preg_replace('/\s+/', ' ', $texto);
                if (mb_strlen($texto) > 12000) {
                    $texto = mb_substr($texto, 0, 12000);
                }
                if (empty($texto)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Documento sem texto suficiente para analisar.',
                    ], 422);
                }

                $prompt = "Texto extraido do documento Word:\n\n" . $texto;
                $resultado = IaExecutor::executar(
                    null, $request->user(), 'analisar_metadados',
                    fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
                )->texto;
            } else {
                $prompt = 'Analise este documento e retorne os metadados do modelo em JSON.';
                $resultado = IaExecutor::executar(
                    null, $request->user(), 'analisar_metadados',
                    fn (AiService $s) => $s->analisarDocumento($fullPath, $mimeType, $prompt, $systemPrompt)
                )->texto;
            }

            $resultado = preg_replace('/^```json?\s*/i', '', $resultado);
            $resultado = preg_replace('/\s*```\s*$/', '', $resultado);
            $resultado = trim($resultado);

            $dados = json_decode($resultado, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                Log::warning('IA retornou JSON invalido em analisarMetadadosIa admin', ['resultado' => $resultado]);
                return response()->json([
                    'success' => false,
                    'message' => 'A IA nao conseguiu analisar o documento corretamente. Tente novamente.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'dados' => $dados,
            ]);
        } catch (\Throwable $e) {
            Log::error('Erro ao analisar metadados de modelo admin com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao analisar documento: ' . $e->getMessage(),
            ], 500);
        }
    }
}
