<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Modelo;
use App\Models\ModeloCampo;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\AiService;
use App\Services\DocxHtmlService;
use App\Services\Ia\IaExecutor;
use App\Services\PermissaoService;

class ModeloController extends Controller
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
     * Listar modelos da empresa
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar modelos'], 403);
            }

            $query = Modelo::with(['criadoPor', 'modeloAdmin:id,versao'])
                ->where('empresa_id', $empresaId);

            // Filtros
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

            $modelos = $query->orderBy('nome', 'asc')
                ->get();

            return response()->json($modelos);
        } catch (\Exception $e) {
            Log::error('Erro ao listar modelos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar modelos'], 500);
        }
    }

    /**
     * Criar novo modelo
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar modelos'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'categoria' => 'nullable|string|max:100',
            'descricao' => 'nullable|string',
            'partes_labels' => 'nullable|string',
            'tipo_template' => 'nullable|string|in:docx,html',
            'conteudo_html' => 'nullable|string',
            'arquivo' => 'nullable|file|mimes:docx|max:51200', // 50MB max
            'versao' => 'nullable|string|max:20',
            'ativo' => 'boolean',
        ], [
            'nome.required' => 'O nome do modelo é obrigatório.',
            'arquivo.mimes' => 'O arquivo deve ser um documento Word (.docx).',
            'arquivo.max' => 'O arquivo não pode ter mais que 50MB.',
        ]);

        $tipoTemplate = $validated['tipo_template'] ?? 'docx';

        // Validate: must have either arquivo OR conteudo_html
        if ($tipoTemplate === 'docx' && !$request->hasFile('arquivo')) {
            return response()->json(['message' => 'O arquivo DOCX é obrigatório para modelos do tipo DOCX.'], 422);
        }
        if ($tipoTemplate === 'html' && empty($validated['conteudo_html'])) {
            return response()->json(['message' => 'O conteúdo HTML é obrigatório para modelos criados no editor.'], 422);
        }

        if ($request->hasFile('arquivo')) {
            $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($empresaId, $request->file('arquivo')->getSize());
            if (!$espaco['permitido']) {
                return response()->json(['message' => $espaco['mensagem']], 422);
            }
        }

        try {
            $modelo = DB::transaction(function () use ($request, $validated, $empresaId, $tipoTemplate) {
                $path = null;
                $tamanhoBytes = null;

                if ($request->hasFile('arquivo')) {
                    $arquivo = $request->file('arquivo');

                    // Gerar nome único
                    $extensao = $arquivo->getClientOriginalExtension();
                    $nomeArquivo = 'modelo_' . time() . '_' . uniqid() . '.' . $extensao;

                    // Diretório de destino
                    $diretorio = 'modelos/' . $empresaId;

                    $tamanhoBytes = $arquivo->getSize();

                    // Salvar arquivo
                    $path = $arquivo->storeAs($diretorio, $nomeArquivo, 'public');

                    if (!$path) {
                        throw new \Exception('Falha ao salvar arquivo');
                    }
                }

                // Salvar apenas o path relativo (não URL)
                return Modelo::create([
                    'empresa_id' => $empresaId,
                    'nome' => $validated['nome'],
                    'categoria' => $validated['categoria'] ?? null,
                    'descricao' => $validated['descricao'] ?? null,
                    'partes_labels' => isset($validated['partes_labels']) ? json_decode($validated['partes_labels'], true) : null,
                    'arquivo_docx' => $path,
                    'tamanho_bytes' => $tamanhoBytes,
                    'tipo_template' => $tipoTemplate,
                    'conteudo_html' => $tipoTemplate === 'html' ? ($validated['conteudo_html'] ?? null) : null,
                    'versao' => $validated['versao'] ?? '1.0',
                    'ativo' => $validated['ativo'] ?? true,
                    'created_by' => $request->user()->id,
                ]);
            });

            return response()->json([
                'message' => 'Modelo criado com sucesso!',
                'modelo' => $modelo->load('criadoPor')
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar modelo. Tente novamente.'], 500);
        }
    }

    /**
     * Exibir um modelo com seus campos
     */
    public function show(Request $request, $id)
    {
        try {
            $modelo = Modelo::with(['criadoPor', 'campos' => function ($q) {
                $q->whereNotIn('variavel', ['se_inicio', 'se_fim']);
            }])->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar este modelo'], 403);
            }

            return response()->json($modelo);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar modelo'], 500);
        }
    }

    /**
     * Atualizar modelo
     */
    public function update(Request $request, $id)
    {
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.editar')) {
                return response()->json(['message' => 'Sem permissão para editar este modelo'], 403);
            }

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
                'categoria' => 'nullable|string|max:100',
                'descricao' => 'nullable|string',
                'partes_labels' => 'nullable',
                'versao' => 'nullable|string|max:20',
                'ativo' => 'boolean',
                'tipo_template' => 'nullable|string|in:docx,html',
                'conteudo_html' => 'nullable|string',
                'arquivo' => 'sometimes|file|mimes:docx|max:51200', // 50MB max
            ], [
                'nome.required' => 'O nome do modelo é obrigatório.',
                'arquivo.mimes' => 'O arquivo deve ser um documento Word (.docx).',
                'arquivo.max' => 'O arquivo não pode ter mais que 50MB.',
            ]);

            if ($request->hasFile('arquivo')) {
                $tamanhoLiquido = $request->file('arquivo')->getSize() - (int) ($modelo->tamanho_bytes ?? 0);
                if ($tamanhoLiquido > 0) {
                    $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($modelo->empresa_id, $tamanhoLiquido);
                    if (!$espaco['permitido']) {
                        return response()->json(['message' => $espaco['mensagem']], 422);
                    }
                }
            }

            DB::transaction(function () use ($request, $modelo, $validated) {
                // Se enviou novo arquivo, substituir o antigo
                if ($request->hasFile('arquivo')) {
                    $arquivo = $request->file('arquivo');

                    // Remover arquivo antigo
                    if ($modelo->arquivo_docx && Storage::disk('public')->exists($modelo->arquivo_docx)) {
                        Storage::disk('public')->delete($modelo->arquivo_docx);
                    }

                    // Gerar nome único
                    $extensao = $arquivo->getClientOriginalExtension();
                    $nomeArquivo = 'modelo_' . time() . '_' . uniqid() . '.' . $extensao;

                    // Diretório de destino
                    $diretorio = 'modelos/' . $modelo->empresa_id;

                    // Salvar arquivo
                    $path = $arquivo->storeAs($diretorio, $nomeArquivo, 'public');

                    if ($path) {
                        $modelo->arquivo_docx = $path;
                        $modelo->tamanho_bytes = $arquivo->getSize();
                    }
                }

                // Tratar partes_labels que pode vir como string JSON ou array
                $partesLabels = $validated['partes_labels'] ?? $modelo->partes_labels;
                if (is_string($partesLabels)) {
                    $partesLabels = json_decode($partesLabels, true);
                }

                $modelo->update([
                    'nome' => $validated['nome'],
                    'categoria' => $validated['categoria'] ?? null,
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
                'modelo' => $modelo->fresh(['criadoPor', 'campos'])
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar modelo. Tente novamente.'], 500);
        }
    }

    /**
     * Converte um modelo baseado em HTML para um arquivo .docx real, para poder
     * ser aberto/editado no OnlyOffice. A partir daqui o modelo passa a se
     * comportar como um modelo DOCX (o conteudo_html e limpo).
     */
    public function converterParaDocx(Request $request, $id)
    {
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.editar')) {
                return response()->json(['message' => 'Sem permissão para editar este modelo'], 403);
            }

            if ($modelo->arquivo_docx) {
                return response()->json(['message' => 'Este modelo já possui um arquivo DOCX.'], 422);
            }

            $arquivo = $this->gerarArquivoDocxDeHtml($modelo->conteudo_html ?: '<p></p>', $modelo->empresa_id, $modelo->id);

            $modelo->arquivo_docx = $arquivo['path'];
            $modelo->tamanho_bytes = $arquivo['tamanho'];
            $modelo->tipo_template = 'docx';
            $modelo->conteudo_html = null;
            $modelo->save();

            return response()->json([
                'message' => 'Modelo convertido para DOCX com sucesso!',
                'modelo' => $modelo->fresh(['criadoPor', 'campos']),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao converter modelo para DOCX: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao converter modelo para DOCX. Tente novamente.'], 500);
        }
    }

    /**
     * POST /empresa/modelos/{id}/regenerar-docx
     * Reconstroi o .docx do modelo a partir de um novo HTML (ex: conteudo
     * recem-gerado pela IA), substituindo o arquivo atual — ao contrario de
     * converterParaDocx(), funciona mesmo se o modelo ja tiver um .docx
     * (necessario pra quando o editor OnlyOffice ja esta aberto e a IA gera
     * um conteudo novo pra dentro dele).
     */
    public function regenerarDocx(Request $request, $id)
    {
        $validated = $request->validate([
            'conteudo_html' => 'required|string',
        ]);

        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.editar')) {
                return response()->json(['message' => 'Sem permissão para editar este modelo'], 403);
            }

            $arquivoAntigo = $modelo->arquivo_docx;

            $arquivo = $this->gerarArquivoDocxDeHtml($validated['conteudo_html'], $modelo->empresa_id, $modelo->id);

            $modelo->arquivo_docx = $arquivo['path'];
            $modelo->tamanho_bytes = $arquivo['tamanho'];
            $modelo->tipo_template = 'docx';
            $modelo->conteudo_html = null;
            $modelo->save();

            if ($arquivoAntigo && $arquivoAntigo !== $arquivo['path']) {
                Storage::disk('public')->delete($arquivoAntigo);
            }

            return response()->json([
                'message' => 'Modelo regenerado com sucesso!',
                'modelo' => $modelo->fresh(['criadoPor', 'campos']),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao regenerar DOCX do modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao regenerar o documento. Tente novamente.'], 500);
        }
    }

    /**
     * GET /empresa/modelos/{id}/conteudo-html-atual
     * Retorna o conteudo atual do modelo em HTML — direto de conteudo_html
     * quando o tipo e 'html', ou convertido do .docx salvo (via PhpWord)
     * quando o tipo e 'docx'. Usado pelo assistente de IA (adicionar
     * clausula, melhorar, resumir) pra trabalhar em cima do conteudo real
     * e atualizado, em vez de um estado do frontend que pode estar
     * desatualizado assim que o modelo vira .docx e passa a ser editado
     * direto no OnlyOffice.
     */
    public function conteudoHtmlAtual(Request $request, $id)
    {
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            return response()->json([
                'html' => DocxHtmlService::conteudo(
                    $modelo->tipo_template,
                    $modelo->conteudo_html,
                    $modelo->arquivo_docx
                ),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao obter conteudo HTML atual do modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao ler o conteúdo atual do documento.'], 500);
        }
    }

    /**
     * Converte HTML (do editor rich-text ou gerado pela IA) num .docx real via
     * PhpWord, salvo no disco publico. Retorna o path relativo e o tamanho.
     */
    private function gerarArquivoDocxDeHtml(string $html, int $empresaId, int $modeloId): array
    {
        // Converte HTML para XHTML limpo que o PhpWord consegue interpretar
        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();

        $body = $dom->getElementsByTagName('body')->item(0);
        $cleanHtml = '';
        if ($body) {
            foreach ($body->childNodes as $child) {
                $cleanHtml .= $dom->saveXML($child);
            }
        }
        $cleanHtml = preg_replace('/<\?xml[^?]*\?>/', '', $cleanHtml);
        if (trim(strip_tags($cleanHtml)) === '') {
            $cleanHtml = '<p> </p>';
        }
        $cleanHtml = preg_replace('/\s+colspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
        $cleanHtml = preg_replace('/\s+rowspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
        $cleanHtml = preg_replace('/\s+bgcolor\s*=\s*"[^"]*"/i', '', $cleanHtml);
        $cleanHtml = preg_replace('/\s+data-[a-z-]+\s*=\s*"[^"]*"/i', '', $cleanHtml);
        $cleanHtml = preg_replace('/<\/?colgroup[^>]*>/i', '', $cleanHtml);
        $cleanHtml = preg_replace('/<col[^>]*\/?>/i', '', $cleanHtml);

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $phpWord->setDefaultFontName('Calibri');
        $phpWord->setDefaultFontSize(11);

        $section = $phpWord->addSection([
            'marginTop' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
            'marginBottom' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
            'marginLeft' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
            'marginRight' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
        ]);

        \PhpOffice\PhpWord\Shared\Html::addHtml($section, '<body>' . $cleanHtml . '</body>', false, false);

        $diretorio = 'modelos/' . $empresaId;
        $nomeArquivo = 'modelo_' . $modeloId . '_' . time() . '.docx';
        $fullDir = Storage::disk('public')->path($diretorio);
        if (!is_dir($fullDir)) {
            mkdir($fullDir, 0755, true);
        }
        $fullPath = $fullDir . '/' . $nomeArquivo;

        $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($fullPath);

        return [
            'path' => $diretorio . '/' . $nomeArquivo,
            'tamanho' => filesize($fullPath) ?: null,
        ];
    }

    /**
     * Excluir modelo
     */
    public function destroy(Request $request, $id)
    {
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir este modelo'], 403);
            }

            DB::transaction(function () use ($modelo) {
                // Remover arquivo DOCX se existir
                if ($modelo->arquivo_docx) {
                    // arquivo_docx agora é path relativo
                    $fullPath = Storage::disk('public')->path($modelo->arquivo_docx);
                    if (file_exists($fullPath)) {
                        unlink($fullPath);
                    }
                }

                // Os campos são deletados automaticamente via cascade
                $modelo->delete();
            });

            return response()->json(['message' => 'Modelo excluído com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir modelo. Tente novamente.'], 500);
        }
    }

    /**
     * Upload/Atualizar arquivo DOCX do modelo
     */
    public function uploadArquivo(Request $request, $id)
    {
        Log::info("uploadArquivo chamado para modelo #{$id}", [
            'has_file' => $request->hasFile('arquivo'),
            'all_files' => array_keys($request->allFiles()),
        ]);
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.editar')) {
                Log::warning("uploadArquivo: sem permissão para modelo #{$id}");
                return response()->json(['message' => 'Sem permissão para editar este modelo'], 403);
            }

            Log::info("uploadArquivo: permissão OK, validando arquivo...");

            $request->validate([
                'arquivo' => 'required|file|mimes:docx|max:51200', // 50MB
            ], [
                'arquivo.required' => 'O arquivo DOCX é obrigatório.',
                'arquivo.mimes' => 'O arquivo deve ser um documento Word (.docx).',
                'arquivo.max' => 'O arquivo não pode ter mais que 50MB.',
            ]);

            $arquivo = $request->file('arquivo');

            if (!$arquivo->isValid()) {
                Log::warning("uploadArquivo: arquivo inválido");
                return response()->json(['message' => 'Arquivo inválido ou corrompido'], 422);
            }

            $tamanhoLiquido = $arquivo->getSize() - (int) ($modelo->tamanho_bytes ?? 0);
            if ($tamanhoLiquido > 0) {
                $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($modelo->empresa_id, $tamanhoLiquido);
                if (!$espaco['permitido']) {
                    return response()->json(['message' => $espaco['mensagem']], 422);
                }
            }

            Log::info("uploadArquivo: arquivo válido, path antigo: " . ($modelo->arquivo_docx ?? 'nenhum'));

            // Remover arquivo anterior se existir
            if ($modelo->arquivo_docx) {
                $fullPath = Storage::disk('public')->path($modelo->arquivo_docx);
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                    Log::info("uploadArquivo: arquivo antigo removido: {$fullPath}");
                }
            }

            // Gerar nome único
            $extensao = $arquivo->getClientOriginalExtension();
            $nomeArquivo = 'modelo_' . $modelo->id . '_' . time() . '.' . $extensao;

            // Diretório de destino
            $diretorio = 'modelos/' . $modelo->empresa_id;

            // Salvar arquivo
            $path = $arquivo->storeAs($diretorio, $nomeArquivo, 'public');

            if (!$path) {
                Log::error("uploadArquivo: falha ao salvar arquivo no disco");
                return response()->json(['message' => 'Falha ao salvar arquivo'], 500);
            }

            Log::info("uploadArquivo: arquivo salvo em: {$path}");

            // Atualizar modelo com path relativo
            $modelo->arquivo_docx = $path;
            $modelo->tamanho_bytes = $arquivo->getSize();
            $modelo->save();

            Log::info("uploadArquivo: BD atualizado, novo arquivo_docx: " . $modelo->fresh()->arquivo_docx);

            return response()->json([
                'message' => 'Arquivo atualizado com sucesso!',
                'path' => $path
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error('uploadArquivo: validação falhou: ' . json_encode($e->errors()));
            return response()->json(['message' => 'Arquivo inválido: ' . implode(', ', $e->validator->errors()->all())], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao enviar arquivo: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['message' => 'Erro ao enviar arquivo. Tente novamente.'], 500);
        }
    }

    /**
     * Download do arquivo DOCX do modelo
     */
    public function download(Request $request, $id)
    {
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para baixar este modelo'], 403);
            }

            if (!$modelo->arquivo_docx) {
                return response()->json(['message' => 'Este modelo não possui arquivo anexado.'], 404);
            }

            // arquivo_docx agora é path relativo (ex: modelos/1/arquivo.docx)
            // Para retrocompatibilidade, verificar se é path ou URL
            $arquivoDocx = $modelo->arquivo_docx;

            // Se for URL, extrair o path
            if (strpos($arquivoDocx, 'http') === 0) {
                if (preg_match('#/storage/(.+)$#', $arquivoDocx, $matches)) {
                    $path = $matches[1];
                } elseif (strpos($arquivoDocx, 'modelos/') !== false) {
                    $path = substr($arquivoDocx, strpos($arquivoDocx, 'modelos/'));
                } else {
                    return response()->json(['message' => 'Caminho do arquivo inválido.'], 404);
                }
            } else {
                // Já é path relativo
                $path = $arquivoDocx;
            }

            $fullPath = Storage::disk('public')->path($path);

            Log::info("download modelo #{$id}: arquivo_docx={$modelo->arquivo_docx}, path_resolvido={$path}, fullPath={$fullPath}, existe=" . (file_exists($fullPath) ? 'sim' : 'não'));

            if (!file_exists($fullPath)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor.'], 404);
            }

            // Sanitizar o nome do arquivo
            $filename = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $modelo->nome);
            $filename = $filename . '.docx';

            return response()->download($fullPath, $filename);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao baixar modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao baixar modelo.'], 500);
        }
    }

    /**
     * Salvar/Atualizar campos do modelo
     */
    public function salvarCampos(Request $request, $id)
    {
        try {
            $modelo = Modelo::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $modelo->empresa_id, 'modelos.editar')) {
                return response()->json(['message' => 'Sem permissão para editar este modelo'], 403);
            }

            $validated = $this->validarCamposDoModelo($request);

            // Variáveis reservadas para blocos condicionais — nunca devem virar campos
            $variaveisCondicionais = ['se_inicio', 'se_fim'];

            DB::transaction(function () use ($modelo, $validated, $variaveisCondicionais) {
                // Remover campos existentes
                $modelo->campos()->delete();

                // Criar novos campos (excluindo variáveis condicionais)
                foreach ($validated['campos'] as $index => $campo) {
                    if (in_array($campo['variavel'], $variaveisCondicionais)) continue;
                    ModeloCampo::create([
                        'empresa_id' => $modelo->empresa_id,
                        'modelo_id' => $modelo->id,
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
                'campos' => $modelo->fresh()->campos
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Modelo não encontrado'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Precisa vir antes do catch(\Exception) generico abaixo — sem isso
            // toda falha de validacao (ex.: select sem opcoes, calculado sem
            // formula) virava 500 "Erro ao salvar campos" em vez do 422 com o
            // motivo especifico por campo.
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao salvar campos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao salvar campos. Tente novamente.'], 500);
        }
    }

    /**
     * Valida o payload de campos do modelo (empresa). Alem das regras basicas,
     * o `after()` cobre validacoes que dependem de mais de um atributo do
     * mesmo campo (ex.: select/multiselect/radio exige opcoes; calculado
     * exige formula) — coisa que a sintaxe `in:`/`required_if` simples do
     * Laravel nao expressa bem quando o campo condicionante e um indice de
     * array (`campos.*.tipo`).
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
        ], [
            'campos.required' => 'Os campos são obrigatórios.',
            'campos.*.variavel.required' => 'O nome da variável é obrigatório.',
            'campos.*.label.required' => 'O label do campo é obrigatório.',
            'campos.*.tipo.required' => 'O tipo do campo é obrigatório.',
            'campos.*.origem.required' => 'A origem do campo é obrigatória.',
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
     * Obter campos disponíveis do sistema (para selects no frontend)
     */
    public function camposDisponiveis(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        // Campos disponíveis de Partes
        $camposPartes = [
            [
                'grupo' => 'Identificação',
                'campos' => [
                    ['campo' => 'tipo', 'label' => 'Tipo (PF/PJ)'],
                    ['campo' => 'documento', 'label' => 'CPF/CNPJ'],
                    ['campo' => 'nome_fantasia', 'label' => 'Nome Fantasia'],
                    ['campo' => 'razao_social', 'label' => 'Razão Social'],
                ]
            ],
            [
                'grupo' => 'Representante Legal',
                'campos' => [
                    ['campo' => 'representante_legal_nome', 'label' => 'Nome do Representante'],
                    ['campo' => 'documento_representante_legal', 'label' => 'CPF do Representante'],
                    ['campo' => 'email_representante', 'label' => 'Email do Representante'],
                    ['campo' => 'telefone_representante', 'label' => 'Telefone do Representante'],
                ]
            ],
            [
                'grupo' => 'Endereço',
                'campos' => [
                    ['campo' => 'cep', 'label' => 'CEP'],
                    ['campo' => 'logradouro', 'label' => 'Logradouro'],
                    ['campo' => 'numero', 'label' => 'Número'],
                    ['campo' => 'bairro', 'label' => 'Bairro'],
                    ['campo' => 'cidade', 'label' => 'Cidade'],
                    ['campo' => 'uf', 'label' => 'UF'],
                    ['campo' => 'complemento', 'label' => 'Complemento'],
                ]
            ],
            [
                'grupo' => 'Contato',
                'campos' => [
                    ['campo' => 'email', 'label' => 'Email'],
                    ['campo' => 'telefone', 'label' => 'Telefone'],
                ]
            ],
        ];

        // Campos disponíveis de Procurações
        $camposProcuracoes = [
            [
                'grupo' => 'Procuração',
                'campos' => [
                    ['campo' => 'poderes_outorgados', 'label' => 'Poderes Outorgados'],
                    ['campo' => 'data_emissao', 'label' => 'Data de Emissão'],
                    ['campo' => 'data_validade', 'label' => 'Data de Validade'],
                    ['campo' => 'risco', 'label' => 'Nível de Risco'],
                ]
            ],
        ];

        // Campos disponíveis de Certidões
        $camposCertidoes = [
            [
                'grupo' => 'Certidão',
                'campos' => [
                    ['campo' => 'nome', 'label' => 'Nome da Certidão'],
                    ['campo' => 'categoria', 'label' => 'Categoria'],
                    ['campo' => 'orgao_emissor', 'label' => 'Órgão Emissor'],
                    ['campo' => 'data_emissao', 'label' => 'Data de Emissão'],
                    ['campo' => 'data_vencimento', 'label' => 'Data de Vencimento'],
                ]
            ],
        ];

        return response()->json([
            'partes' => $camposPartes,
            'procuracoes' => $camposProcuracoes,
            'certidoes' => $camposCertidoes,
        ]);
    }

    /**
     * Analisa um arquivo (DOCX/PDF) e sugere metadados de modelo: nome, categoria, descricao.
     * Nao persiste — apenas devolve as sugestoes para o frontend pre-preencher os campos.
     */
    public function analisarMetadadosIa(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
            }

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
                    Log::error('Falha ao ler DOCX para analise IA do modelo', ['error' => $e->getMessage()]);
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
                    $empresaId, $request->user(), 'analisar_metadados',
                    fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
                )->texto;
            } else {
                $prompt = 'Analise este documento e retorne os metadados do modelo em JSON.';
                $resultado = IaExecutor::executar(
                    $empresaId, $request->user(), 'analisar_metadados',
                    fn (AiService $s) => $s->analisarDocumento($fullPath, $mimeType, $prompt, $systemPrompt)
                )->texto;
            }

            $resultado = preg_replace('/^```json?\s*/i', '', $resultado);
            $resultado = preg_replace('/\s*```\s*$/', '', $resultado);
            $resultado = trim($resultado);

            $dados = json_decode($resultado, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                Log::warning('IA retornou JSON invalido em analisarMetadadosIa', ['resultado' => $resultado]);
                return response()->json([
                    'success' => false,
                    'message' => 'A IA nao conseguiu analisar o documento corretamente. Tente novamente.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'dados' => $dados,
            ]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao analisar metadados de modelo com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao analisar documento: ' . $e->getMessage(),
            ], 500);
        }
    }
}
