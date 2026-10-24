<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Contrato;
use App\Models\ContratoParte;
use App\Models\Modelo;
use App\Models\Parte;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\Documentos\TextoDocumentoService;
use App\Services\PermissaoService;
use ZipArchive;

class ContratoController extends Controller
{
    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Formatar data para formato brasileiro DD/MM/YYYY
     */
    private function formatarDataBR(?string $data): string
    {
        if (empty($data))
            return '';
        try {
            return \Carbon\Carbon::parse($data)->format('d/m/Y');
        } catch (\Exception $e) {
            return $data;
        }
    }

    /**
     * Formatar CPF (000.000.000-00)
     */
    private function formatarCPF(?string $cpf): string
    {
        if (empty($cpf))
            return '';
        $cpf = preg_replace('/\D/', '', $cpf);
        if (strlen($cpf) !== 11)
            return $cpf;
        return substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9, 2);
    }

    /**
     * Formatar CNPJ (00.000.000/0000-00)
     */
    private function formatarCNPJ(?string $cnpj): string
    {
        if (empty($cnpj))
            return '';
        $cnpj = preg_replace('/\D/', '', $cnpj);
        if (strlen($cnpj) !== 14)
            return $cnpj;
        return substr($cnpj, 0, 2) . '.' . substr($cnpj, 2, 3) . '.' . substr($cnpj, 5, 3) . '/' . substr($cnpj, 8, 4) . '-' . substr($cnpj, 12, 2);
    }

    /**
     * Formatar documento (CPF ou CNPJ) automaticamente
     */
    private function formatarDocumento(?string $doc): string
    {
        if (empty($doc))
            return '';
        $doc = preg_replace('/\D/', '', $doc);
        if (strlen($doc) === 11)
            return $this->formatarCPF($doc);
        if (strlen($doc) === 14)
            return $this->formatarCNPJ($doc);
        return $doc;
    }

    /**
     * Formatar Telefone ((00) 00000-0000 ou (00) 0000-0000)
     */
    private function formatarTelefone(?string $tel): string
    {
        if (empty($tel))
            return '';
        $tel = preg_replace('/\D/', '', $tel);
        if (strlen($tel) === 11) {
            return '(' . substr($tel, 0, 2) . ') ' . substr($tel, 2, 5) . '-' . substr($tel, 7, 4);
        }
        if (strlen($tel) === 10) {
            return '(' . substr($tel, 0, 2) . ') ' . substr($tel, 2, 4) . '-' . substr($tel, 6, 4);
        }
        return $tel;
    }

    /**
     * Formatar CEP (00000-000)
     */
    private function formatarCEP(?string $cep): string
    {
        if (empty($cep))
            return '';
        $cep = preg_replace('/\D/', '', $cep);
        if (strlen($cep) !== 8)
            return $cep;
        return substr($cep, 0, 5) . '-' . substr($cep, 5, 3);
    }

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
     * Listar contratos da empresa
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'contratos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar contratos'], 403);
            }

            // 'modelo.modeloAdmin:id,versao' evita N+1: o accessor `desatualizado`
            // do Modelo (em $appends) faz lazy load de modeloAdmin por linha
            // quando ele nao vem pre-carregado.
            $query = Contrato::with(['modelo.modeloAdmin:id,versao', 'partes', 'criadoPor'])
                ->where('empresa_id', $empresaId);

            // Filtros
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('modelo_id')) {
                $query->where('modelo_id', $request->modelo_id);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('nome', 'like', "%{$search}%")
                        ->orWhereHas('contratante', fn($q) => $q->where('nome_fantasia', 'like', "%{$search}%")->orWhere('razao_social', 'like', "%{$search}%"))
                        ->orWhereHas('contratado', fn($q) => $q->where('nome_fantasia', 'like', "%{$search}%")->orWhere('razao_social', 'like', "%{$search}%"));
                });
            }

            // Filtro por data de emissão/criação
            if ($request->filled('data_inicio')) {
                $query->whereDate('created_at', '>=', $request->data_inicio);
            }

            if ($request->filled('data_fim')) {
                $query->whereDate('created_at', '<=', $request->data_fim);
            }

            // Filtro por parte envolvida
            if ($request->filled('parte_id')) {
                $query->whereHas('partes', fn($q) => $q->where('partes.id', $request->parte_id));
            }

            $contratos = $query->orderBy('created_at', 'desc')->get();

            return response()->json($contratos);
        } catch (\Exception $e) {
            Log::error('Erro ao listar contratos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar contratos'], 500);
        }
    }

    /**
     * Exibir um contrato
     */
    public function show(Request $request, $id)
    {
        try {
            $contrato = Contrato::with(['modelo', 'partes', 'criadoPor'])->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $contrato->empresa_id, 'contratos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar este contrato'], 403);
            }

            return response()->json($contrato);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Contrato não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar contrato: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar contrato'], 500);
        }
    }

    /**
     * Criar novo contrato como rascunho (sem gerar documento)
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'contratos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para gerar contratos'], 403);
        }

        $validated = $request->validate([
            'modelo_id' => 'required|exists:modelos,id',
            'nome' => 'required|string|max:255',
            'partes' => 'nullable|array',
            'partes.*.parte_id' => 'required|exists:partes,id',
            'partes.*.papel' => 'required|string|in:PARTE_1,PARTE_2,PARTE_3,PARTE_4,PARTE_5,PARTE_6,PARTE_7,PARTE_8,PARTE_9,PARTE_10,PARTE_11,PARTE_12,PARTE_13,PARTE_14,PARTE_15',
            'dados_preenchidos' => 'nullable|array',
            'observacoes' => 'nullable|string',
        ], [
            'modelo_id.required' => 'O modelo de contrato é obrigatório.',
            'nome.required' => 'O nome do contrato é obrigatório.',
        ]);

        try {
            $contrato = DB::transaction(function () use ($request, $validated, $empresaId) {
                $modelo = Modelo::with('campos')->findOrFail($validated['modelo_id']);

                // Verificar se o modelo pertence à empresa
                if ($modelo->empresa_id !== $empresaId) {
                    throw new \Exception('Modelo não pertence a esta empresa');
                }

                // Criar o contrato como RASCUNHO (sem gerar documento ainda)
                $contrato = Contrato::create([
                    'empresa_id' => $empresaId,
                    'modelo_id' => $validated['modelo_id'],
                    'nome' => $validated['nome'],
                    'dados_preenchidos' => $validated['dados_preenchidos'] ?? [],
                    'arquivo_gerado' => null, // Documento será gerado ao finalizar
                    'status' => 'rascunho',
                    'observacoes' => $validated['observacoes'] ?? null,
                    'created_by' => $request->user()->id,
                ]);

                // Salvar partes na tabela pivot
                $partesArray = $validated['partes'] ?? [];
                foreach ($partesArray as $index => $p) {
                    ContratoParte::create([
                        'contrato_id' => $contrato->id,
                        'parte_id' => $p['parte_id'],
                        'papel' => $p['papel'],
                        'ordem' => $index + 1,
                    ]);
                }

                return $contrato;
            });

            return response()->json([
                'message' => 'Contrato criado como rascunho! Finalize-o para gerar o documento.',
                'contrato' => $contrato->load(['modelo', 'partes', 'criadoPor'])
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar contrato: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar contrato. ' . $e->getMessage()], 500);
        }
    }

    /**
     * Criar documento para contrato gerado (integração com Arquivos Digitais)
     */
    private function criarDocumentoParaContrato(Contrato $contrato, $user, Modelo $modelo, Request $request): void
    {
        // O arquivo_gerado agora já é o path relativo
        $arquivoPath = $contrato->arquivo_gerado;

        // Obter valores dos campos de metadados
        $valorContrato = $request->input('valor_contrato');
        // Converter formato BR (1.234,56) para decimal (1234.56)
        if ($valorContrato) {
            $valorContrato = str_replace('.', '', $valorContrato); // Remove pontos de milhar
            $valorContrato = str_replace(',', '.', $valorContrato); // Troca vírgula por ponto
        }
        $indiceReajuste = $request->input('indice_reajuste');
        $prazoMeses = $request->input('prazo_meses');
        $tipoOperacao = $request->input('tipo_operacao');

        // Criar documento
        $documento = \App\Models\Documento::create([
            'empresa_id' => $contrato->empresa_id,
            'contrato_id' => $contrato->id,
            'titulo' => $contrato->nome,
            'descricao' => 'Contrato gerado automaticamente a partir do modelo: ' . $modelo->nome,
            'status' => 'revisado',
            'tipo_arquivo' => 'docx',
            'arquivo_path' => $arquivoPath,
            'valor_contrato' => $valorContrato,
            'indice_reajuste' => $indiceReajuste,
            'prazo_meses' => $prazoMeses,
            'tipo_operacao' => $tipoOperacao,
            'is_externo' => false,
            'created_by' => $user->id,
        ]);

        // Vincular partes ao documento
        if ($contrato->contratante_id) {
            \App\Models\DocumentoParte::create([
                'documento_id' => $documento->id,
                'parte_id' => $contrato->contratante_id,
                'papel' => 'Contratante',
            ]);
        }

        if ($contrato->contratado_id) {
            \App\Models\DocumentoParte::create([
                'documento_id' => $documento->id,
                'parte_id' => $contrato->contratado_id,
                'papel' => 'Contratado',
            ]);
        }

        // Registrar histórico
        $documento->registrarHistorico(
            'Documento gerado automaticamente',
            'Criado a partir do modelo: ' . $modelo->nome,
            $user
        );

        // Atualizar obrigações do contrato para vincular ao documento criado
        \App\Models\Obrigacao::where('contrato_id', $contrato->id)
            ->whereNull('documento_id')
            ->update(['documento_id' => $documento->id]);
    }

    /**
     * Finalizar contrato (gerar documento e mudar status)
     */
    public function finalizar(Request $request, $id)
    {
        try {
            $contrato = Contrato::with('partes')->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $contrato->empresa_id, 'contratos.editar')) {
                return response()->json(['message' => 'Sem permissão para finalizar este contrato'], 403);
            }

            if ($contrato->status !== 'rascunho') {
                return response()->json(['message' => 'Apenas contratos em rascunho podem ser finalizados'], 400);
            }

            DB::beginTransaction();

            $modelo = Modelo::with('campos')->findOrFail($contrato->modelo_id);

            // Montar array de partes por papel
            $partesPorPapel = [];
            foreach ($contrato->partes as $parte) {
                $partesPorPapel[$parte->pivot->papel] = $parte;
            }

            // Gerar arquivo DOCX com variáveis substituídas
            $arquivoGerado = $this->gerarDocxComVariaveis(
                $modelo,
                $partesPorPapel,
                $contrato->dados_preenchidos ?? [],
                $contrato->empresa_id
            );

            // Atualizar contrato
            $contrato->arquivo_gerado = $arquivoGerado;
            $contrato->status = 'finalizado';
            $contrato->save();

            // Criar documento no módulo de Arquivos Digitais
            $this->criarDocumentoParaContrato($contrato, $request->user(), $modelo, $request);

            DB::commit();

            return response()->json([
                'message' => 'Contrato finalizado com sucesso! Documento gerado.',
                'contrato' => $contrato->fresh(['modelo', 'partes', 'criadoPor'])
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Contrato não encontrado'], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao finalizar contrato: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao finalizar contrato: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Gerar DOCX com variáveis substituídas
     * @param Modelo $modelo
     * @param array<string, Parte> $partesPorPapel - Array indexado por papel (PARTE_1, PARTE_2, etc)
     * @param array $dadosPreenchidos
     * @param int $empresaId
     */
    private function gerarDocxComVariaveis(Modelo $modelo, array $partesPorPapel, array $dadosPreenchidos, int $empresaId): string
    {
        // Obter o caminho do arquivo modelo
        // arquivo_docx pode ser path relativo ou URL (retrocompatibilidade)
        $arquivoDocx = $modelo->arquivo_docx;

        // Se for URL, extrair o path
        if (strpos($arquivoDocx, 'http') === 0) {
            if (preg_match('#/storage/(.+)$#', $arquivoDocx, $matches)) {
                $modeloPath = $matches[1];
            } elseif (strpos($arquivoDocx, 'modelos/') !== false) {
                $modeloPath = substr($arquivoDocx, strpos($arquivoDocx, 'modelos/'));
            } else {
                throw new \Exception('Caminho do arquivo modelo inválido');
            }
        } else {
            // Já é path relativo
            $modeloPath = $arquivoDocx;
        }

        $fullModeloPath = Storage::disk('public')->path($modeloPath);

        if (!file_exists($fullModeloPath)) {
            throw new \Exception('Arquivo modelo não encontrado');
        }

        // Criar diretório de destino
        $diretorioDestino = storage_path('app/public/contratos/' . $empresaId);
        if (!is_dir($diretorioDestino)) {
            mkdir($diretorioDestino, 0755, true);
        }

        // Nome do arquivo gerado
        $nomeArquivo = 'contrato_' . time() . '_' . uniqid() . '.docx';
        $caminhoDestino = $diretorioDestino . '/' . $nomeArquivo;

        // Copiar arquivo modelo para destino
        copy($fullModeloPath, $caminhoDestino);

        // Abrir o DOCX e substituir variáveis
        $zip = new ZipArchive();
        if ($zip->open($caminhoDestino) !== true) {
            throw new \Exception('Não foi possível abrir o arquivo DOCX');
        }

        // Ler o conteúdo do document.xml
        $documentXml = $zip->getFromName('word/document.xml');
        if ($documentXml === false) {
            $zip->close();
            throw new \Exception('Não foi possível ler o documento');
        }

        // Montar array de substituições
        $substituicoes = [];

        // Campos disponíveis para cada parte
        $camposParte = [
            'tipo',
            'documento',
            'nome_fantasia',
            'razao_social',
            'representante_legal_nome',
            'documento_representante_legal',
            'email_representante',
            'telefone_representante',
            'estado_civil',
            'regime_casamento',
            'profissao',
            'nacionalidade',
            'cep',
            'logradouro',
            'numero',
            'bairro',
            'cidade',
            'uf',
            'complemento',
            'email',
            'telefone',
            'conjuge_nome',
            'conjuge_documento',
            'conjuge_telefone',
            'conjuge_email',
            'conjuge_cep',
            'conjuge_logradouro',
            'conjuge_numero',
            'conjuge_complemento',
            'conjuge_bairro',
            'conjuge_cidade',
            'conjuge_uf',
            'conjuge_nacionalidade',
            'conjuge_profissao'
        ];

        // Gerar variáveis para todas as 15 partes possíveis
        for ($i = 1; $i <= 15; $i++) {
            $papel = "PARTE_{$i}";
            $parte = $partesPorPapel[$papel] ?? null;

            foreach ($camposParte as $campo) {
                // Variável no formato {{PARTE_1_documento}}, {{PARTE_2_nome_fantasia}}, etc
                $variavel = "{{{$papel}_{$campo}}}";
                $valor = $parte ? ($parte->{$campo} ?? '') : '';

                // Aplicar formatação apropriada
                if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') {
                    $valor = $this->formatarDocumento($valor);
                } elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') {
                    $valor = $this->formatarTelefone($valor);
                } elseif ($campo === 'cep' || $campo === 'conjuge_cep') {
                    $valor = $this->formatarCEP($valor);
                }

                $substituicoes[$variavel] = $valor;
            }

            // Variável simplificada para nome
            // Para PF usa nome_fantasia (nome da pessoa), para PJ usa razao_social
            if ($parte) {
                if ($parte->tipo === 'pf') {
                    $nome = $parte->nome_fantasia ?: $parte->razao_social ?: '';
                } else {
                    $nome = $parte->razao_social ?: $parte->nome_fantasia ?: '';
                }
            } else {
                $nome = '';
            }
            $substituicoes["{{PARTE_{$i}_nome}}"] = $nome;
        }

        // Compatibilidade retroativa: contratante = PARTE_1, contratado = PARTE_2
        if (isset($partesPorPapel['PARTE_1'])) {
            $contratante = $partesPorPapel['PARTE_1'];
            foreach ($camposParte as $campo) {
                $valor = $contratante->{$campo} ?? '';
                if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') {
                    $valor = $this->formatarDocumento($valor);
                } elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') {
                    $valor = $this->formatarTelefone($valor);
                } elseif ($campo === 'cep' || $campo === 'conjuge_cep') {
                    $valor = $this->formatarCEP($valor);
                }
                $substituicoes["{{contratante_{$campo}}}"] = $valor;
            }
        }
        if (isset($partesPorPapel['PARTE_2'])) {
            $contratado = $partesPorPapel['PARTE_2'];
            foreach ($camposParte as $campo) {
                $valor = $contratado->{$campo} ?? '';
                if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') {
                    $valor = $this->formatarDocumento($valor);
                } elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') {
                    $valor = $this->formatarTelefone($valor);
                } elseif ($campo === 'cep' || $campo === 'conjuge_cep') {
                    $valor = $this->formatarCEP($valor);
                }
                $substituicoes["{{contratado_{$campo}}}"] = $valor;
            }
        }

        // Variáveis avulsas (dados preenchidos)
        // NÃO inclui variáveis de assinatura/rubrica - elas devem permanecer no
        // documento como âncoras de texto (ClickSign e, agora, DocuSign anchorString)
        foreach ($dadosPreenchidos as $variavel => $valor) {
            if (preg_match('/^(ASSINATURA|RUBRICA)_[A-Za-z0-9_]+$/', $variavel)) {
                continue;
            }

            // Formatar datas automaticamente (detecta formato YYYY-MM-DD)
            if (!empty($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
                $valor = $this->formatarDataBR($valor);
            }

            $substituicoes["{{{$variavel}}}"] = $valor ?? '';
        }

        // Substituir variáveis no XML
        // O DOCX pode ter tags XML no meio das variáveis, então precisamos limpar primeiro
        $documentXml = $this->limparTagsXmlDentroVariaveis($documentXml);
        $documentXml = $this->aplicarBlocosCondicionais($documentXml, $substituicoes);

        foreach ($substituicoes as $variavel => $valor) {
            $documentXml = str_replace($variavel, htmlspecialchars($valor, ENT_XML1), $documentXml);
        }

        $documentXml = $this->colapsarQuebrasExcessivas($documentXml);

        // Salvar o XML modificado de volta no ZIP
        // Usar método seguro - sobrescrever arquivo existente
        if (!$zip->addFromString('word/document.xml', $documentXml)) {
            $zip->close();
            throw new \Exception('Não foi possível salvar as alterações no documento');
        }
        $zip->close();

        // Retornar o path relativo do arquivo (não URL)
        return 'contratos/' . $empresaId . '/' . $nomeArquivo;
    }

    /**
     * Limpar tags XML que podem estar no meio das variáveis {{...}}
     * O Word frequentemente fragmenta texto em múltiplas "runs", o que quebra as variáveis.
     * 
     * ABORDAGEM SEGURA: Apenas processa conteúdo de tags <w:t> sem modificar estrutura XML
     */
    private function limparTagsXmlDentroVariaveis(string $xml): string
    {
        // Abordagem segura: processar apenas dentro de <w:t>...</w:t>
        // Primeiro, extrair todo texto para ver se há variáveis fragmentadas
        $textoCompleto = strip_tags($xml);

        // Se não tem variáveis, retornar original
        if (strpos($textoCompleto, '{{') === false) {
            return $xml;
        }

        // Procurar variáveis que possam ter tags no meio (ex: {{<w:t>nome</w:t>}})
        // Pattern para encontrar {{ seguido de texto com possíveis tags até }}
        $pattern = '/(\{\{)((?:[^{}]|<[^>]*>)*?)(\}\})/s';

        return preg_replace_callback($pattern, function ($match) {
            // Limpar tags XML de dentro da variável, mantendo só o texto
            $conteudo = strip_tags($match[2]);
            return '{{' . trim($conteudo) . '}}';
        }, $xml);
    }

    /**
     * Processa blocos condicionais {{se_inicio}}...{{se_fim}}:
     * remove o bloco inteiro quando TODAS as {{vars}} dentro estão vazias;
     * caso contrário, remove apenas os marcadores e mantém o conteúdo.
     */
    private function aplicarBlocosCondicionais(string $conteudo, array $substituicoes): string
    {
        if (strpos($conteudo, '{{se_inicio}}') === false) {
            return $conteudo;
        }

        $extrairNomesVars = function (string $bloco): array {
            if (!preg_match_all('/\{\{([^{}]+)\}\}/', $bloco, $vars)) return [];
            return $vars[1];
        };

        // Marca com sentinela (em vez de deixar o {{se_inicio}}/{{se_fim}} real)
        // pra sobreviver a limpeza final de marcadores orfaos, sem se confundir
        // com um marcador de verdade desbalanceado
        $preservarSentinela = fn(string $texto): string => str_replace(
            ['{{se_inicio}}', '{{se_fim}}'],
            ['{{__preservar_se_inicio__}}', '{{__preservar_se_fim__}}'],
            $texto
        );

        $processarBloco = function (string $bloco) use ($substituicoes): string {
            if (!preg_match_all('/\{\{([^{}]+)\}\}/', $bloco, $vars)) {
                return $bloco;
            }
            foreach ($vars[1] as $nomeVar) {
                $nomeVar = trim($nomeVar);
                if ($nomeVar === 'se_inicio' || $nomeVar === 'se_fim') continue;
                $valor = $substituicoes['{{' . $nomeVar . '}}'] ?? '';
                if (trim((string) $valor) !== '') {
                    return $bloco;
                }
            }
            return '';
        };

        // Parágrafo vazio: <w:p> sem <w:r> (sem texto visível) — usado para remover
        // linhas em branco que ficam após o bloco quando ele é ocultado
        $paraVazio = '(?:\s*<w:p(?:\s[^>]*)?>(?:(?!<w:r[ >])[\s\S])*?<\/w:p>)';

        // Remove: parágrafo do se_inicio + conteúdo + parágrafo do se_fim
        //         + até 3 parágrafos vazios seguintes (evita espaço em branco residual)
        // O conteudo entre inicio/fim nao pode atravessar outro par se_inicio/se_fim —
        // evita que um fechamento corrompido/ausente faca este bloco engolir o
        // conteudo (e outras partes) de blocos seguintes.
        $processado = preg_replace_callback(
            '/(<w:p\b[^>]*>(?:(?!<\/w:p>)[\s\S])*?\{\{se_inicio\}\}(?:(?!<\/w:p>)[\s\S])*?<\/w:p>)'
            . '((?:(?!\{\{se_inicio\}\}|\{\{se_fim\}\})[\s\S])*)'
            . '(<w:p\b[^>]*>(?:(?!<\/w:p>)[\s\S])*?\{\{se_fim\}\}(?:(?!<\/w:p>)[\s\S])*?<\/w:p>)'
            . '(' . $paraVazio . '{0,3})/',
            function ($m) use ($processarBloco, $extrairNomesVars, $preservarSentinela) {
                // Bloco so de {{ASSINATURA_N}}/{{RUBRICA_N}} — a quantidade de
                // signatarios so e conhecida no envio pra assinatura, nao agora.
                // Preserva intacto (via sentinela) pra resolverBlocosAssinatura().
                // Checa o match INTEIRO (m[0]), nao so o meio (m[2]) — no padrao
                // de assinatura o valor costuma estar no paragrafo de fechamento.
                if ($this->ehBlocoSoDeAssinatura($extrairNomesVars($m[0]))) {
                    return $preservarSentinela($m[0]);
                }
                $resultado = $processarBloco($m[2]);
                if ($resultado === '') {
                    return ''; // Bloco oculto: remove tudo incluindo linhas em branco após
                }
                return $resultado . $m[4]; // Bloco visível: preserva linhas em branco após
            },
            $conteudo
        );

        // Fallback para marcadores que não estejam em parágrafos próprios
        $processado = preg_replace_callback(
            '/\{\{se_inicio\}\}((?:(?!\{\{se_inicio\}\}|\{\{se_fim\}\})[\s\S])*)\{\{se_fim\}\}/',
            function ($m) use ($processarBloco, $extrairNomesVars, $preservarSentinela) {
                if ($this->ehBlocoSoDeAssinatura($extrairNomesVars($m[1]))) {
                    return $preservarSentinela($m[0]);
                }
                return $processarBloco($m[1]);
            },
            $processado
        );

        $processado = str_replace(['{{se_inicio}}', '{{se_fim}}'], '', $processado);
        $processado = str_replace(
            ['{{__preservar_se_inicio__}}', '{{__preservar_se_fim__}}'],
            ['{{se_inicio}}', '{{se_fim}}'],
            $processado
        );
        return $processado;
    }

    /**
     * True se as unicas variaveis "de verdade" (fora se_inicio/se_fim) dentro
     * de um bloco condicional forem {{ASSINATURA_N}}/{{RUBRICA_N}} — ou seja,
     * um bloco cuja visibilidade depende de quantos signatarios existem, algo
     * que so se sabe no envio pra assinatura, nao na geracao do documento.
     */
    private function ehBlocoSoDeAssinatura(array $nomesVars): bool
    {
        $nomesReais = array_values(array_filter(
            array_map('trim', $nomesVars),
            fn($v) => $v !== 'se_inicio' && $v !== 'se_fim'
        ));
        if (empty($nomesReais)) return false;
        foreach ($nomesReais as $nomeVar) {
            if (!preg_match('/^(ASSINATURA|RUBRICA)_[A-Za-z0-9_]+$/', $nomeVar)) return false;
        }
        return true;
    }

    /**
     * Reduz sequencias de 3+ <w:r> "puros" (so <w:br/> e/ou <w:t> vazio,
     * sem nenhum outro conteudo visivel) consecutivas dentro de UM mesmo
     * <w:p> pra 1 so. Alvo: quebras de linha reservadas no modelo pra um
     * campo/parte opcional que ficou sem preenchimento, deixando um vao
     * grande em branco. Escopo bem restrito de proposito — nunca mexe em
     * texto, tabela (w:tc), cabecalho/rodape (sectPr) nem elemento
     * flutuante, entao nao tem como confundir com traco de assinatura,
     * quebrar tabela ou apagar referencia de cabecalho/rodape.
     */
    private function colapsarQuebrasExcessivas(string $xml): string
    {
        libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        if (!$dom->loadXML($xml)) return $xml;

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $ehRunPuro = function (\DOMElement $run) use ($xpath): bool {
            foreach ($xpath->query('.//w:t', $run) as $t) {
                if (trim($t->textContent) !== '') return false;
            }
            if ($xpath->query('.//w:drawing|.//w:pict|.//w:object|.//w:fldChar', $run)->length > 0) return false;
            return true;
        };

        foreach ($xpath->query('//w:p[not(ancestor::w:tc)]') as $p) {
            if ($xpath->query('.//w:sectPr', $p)->length > 0) continue;

            $runs = [];
            foreach ($p->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE && $child->localName === 'r') {
                    $runs[] = $child;
                }
            }

            $i = 0;
            $n = count($runs);
            while ($i < $n) {
                if (!$ehRunPuro($runs[$i])) { $i++; continue; }
                $j = $i;
                $temBr = false;
                while ($j < $n && $ehRunPuro($runs[$j])) {
                    if ($xpath->query('.//w:br', $runs[$j])->length > 0) $temBr = true;
                    $j++;
                }
                if (($j - $i) >= 3 && $temBr) {
                    $mantido = false;
                    for ($k = $i; $k < $j; $k++) {
                        if (!$mantido && $xpath->query('.//w:br', $runs[$k])->length > 0) {
                            $mantido = true;
                            continue;
                        }
                        $runs[$k]->parentNode->removeChild($runs[$k]);
                    }
                }
                $i = $j;
            }
        }

        // Mesmo alvo do bloco acima, mas pro caso mais comum na pratica: quem
        // fez o modelo reservou o espaco com Enter (paragrafo novo a cada
        // linha), nao Shift+Enter (quebra suave dentro do mesmo paragrafo) --
        // o bloco acima nao pega isso porque cada linha em branco vira um
        // <w:p> proprio, nao runs dentro de um <w:p> so. Reduz 3+ paragrafos
        // totalmente vazios consecutivos (sem texto, imagem, campo) pra 1 so.
        $paragrafoVazio = function (\DOMElement $p) use ($xpath): bool {
            foreach ($p->childNodes as $child) {
                if ($child->nodeType !== XML_ELEMENT_NODE || $child->localName === 'pPr') continue;
                if ($child->localName !== 'r') return false;
                foreach ($xpath->query('.//w:t', $child) as $t) {
                    if (trim($t->textContent) !== '') return false;
                }
                if ($xpath->query('.//w:drawing|.//w:pict|.//w:object|.//w:fldChar', $child)->length > 0) return false;
            }
            return true;
        };

        // Pula bookmarks/marcas de revisao invisiveis que o Word intercala
        // entre paragrafos, pra nao achar que dois vazios "colados" na
        // pratica nao sao vizinhos so por causa desse artefato no meio.
        $irmaoRelevante = function (\DOMNode $no) {
            $prox = $no->nextSibling;
            while ($prox !== null) {
                if ($prox->nodeType === XML_TEXT_NODE && trim($prox->textContent) === '') {
                    $prox = $prox->nextSibling;
                    continue;
                }
                if ($prox->nodeType === XML_ELEMENT_NODE && in_array($prox->localName, ['bookmarkStart', 'bookmarkEnd', 'proofErr'], true)) {
                    $prox = $prox->nextSibling;
                    continue;
                }
                return $prox;
            }
            return null;
        };

        $paragrafos = [];
        foreach ($xpath->query('//w:p[not(ancestor::w:tc)]') as $p) {
            if ($xpath->query('.//w:sectPr', $p)->length > 0) continue;
            $paragrafos[] = $p;
        }

        $i = 0;
        $n = count($paragrafos);
        while ($i < $n) {
            if (!$paragrafoVazio($paragrafos[$i])) { $i++; continue; }
            $j = $i;
            while ($j + 1 < $n && $paragrafoVazio($paragrafos[$j + 1]) && $irmaoRelevante($paragrafos[$j]) === $paragrafos[$j + 1]) {
                $j++;
            }
            if (($j - $i + 1) >= 3) {
                for ($k = $i + 1; $k <= $j; $k++) {
                    $paragrafos[$k]->parentNode->removeChild($paragrafos[$k]);
                }
            }
            $i = $j + 1;
        }

        return $dom->saveXML() ?: $xml;
    }

    /**
     * Atualizar contrato
     */
    public function update(Request $request, $id)
    {
        try {
            $contrato = Contrato::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $contrato->empresa_id, 'contratos.editar')) {
                return response()->json(['message' => 'Sem permissão para editar este contrato'], 403);
            }

            $validated = $request->validate([
                'nome' => 'sometimes|string|max:255',
                'status' => 'sometimes|in:rascunho,finalizado,assinado,cancelado',
                'observacoes' => 'nullable|string',
                'partes' => 'sometimes|array',
                'partes.*.parte_id' => 'required_with:partes|integer|exists:partes,id',
                'partes.*.papel' => 'required_with:partes|string',
                'dados_preenchidos' => 'sometimes|array',
                'modelo_id' => 'sometimes|integer|exists:modelos,id',
            ]);

            DB::beginTransaction();

            // Atualizar campos básicos
            if (isset($validated['nome']))
                $contrato->nome = $validated['nome'];
            if (isset($validated['status']))
                $contrato->status = $validated['status'];
            if (isset($validated['observacoes']))
                $contrato->observacoes = $validated['observacoes'];
            if (isset($validated['dados_preenchidos']))
                $contrato->dados_preenchidos = $validated['dados_preenchidos'];
            if (isset($validated['modelo_id']))
                $contrato->modelo_id = $validated['modelo_id'];

            $contrato->save();

            // Atualizar partes se fornecidas
            if (isset($validated['partes'])) {
                // Remover partes antigas
                ContratoParte::where('contrato_id', $contrato->id)->delete();

                // Adicionar novas partes
                foreach ($validated['partes'] as $parteData) {
                    if (!empty($parteData['parte_id'])) {
                        ContratoParte::create([
                            'contrato_id' => $contrato->id,
                            'parte_id' => $parteData['parte_id'],
                            'papel' => $parteData['papel'],
                        ]);
                    }
                }

                // Regenerar documento se status é rascunho
                if ($contrato->status === 'rascunho') {
                    $modelo = Modelo::findOrFail($contrato->modelo_id);

                    // Montar array de partes por papel
                    $partesPorPapel = [];
                    foreach ($validated['partes'] as $parteData) {
                        if (!empty($parteData['parte_id'])) {
                            $parte = Parte::find($parteData['parte_id']);
                            if ($parte) {
                                $partesPorPapel[$parteData['papel']] = $parte;
                            }
                        }
                    }

                    // Gerar novo documento
                    $caminhoDocx = $this->gerarDocxComVariaveis(
                        $modelo,
                        $partesPorPapel,
                        $contrato->dados_preenchidos ?? [],
                        $contrato->empresa_id
                    );

                    if ($caminhoDocx) {
                        // Remover arquivo antigo se existir
                        if ($contrato->arquivo_gerado && Storage::exists($contrato->arquivo_gerado)) {
                            Storage::delete($contrato->arquivo_gerado);
                        }
                        $contrato->arquivo_gerado = $caminhoDocx;
                        $contrato->save();

                        // Atualizar também o Documento vinculado (usado pelo download)
                        $documentoVinculado = \App\Models\Documento::where('contrato_id', $contrato->id)->first();
                        if ($documentoVinculado) {
                            // Remover arquivo antigo do Documento se diferente
                            if ($documentoVinculado->arquivo_path && $documentoVinculado->arquivo_path !== $caminhoDocx && Storage::disk('public')->exists($documentoVinculado->arquivo_path)) {
                                Storage::disk('public')->delete($documentoVinculado->arquivo_path);
                            }
                            $documentoVinculado->update(['arquivo_path' => $caminhoDocx]);

                            // Arquivo regenerado -- o texto extraido do
                            // arquivo anterior nao vale mais (Camada 0 da IA
                            // que le e busca dentro dos documentos).
                            (new TextoDocumentoService())->marcarPendente($documentoVinculado);

                            $documentoVinculado->registrarHistorico(
                                'Documento regenerado',
                                'Arquivo atualizado após edição do contrato',
                                $request->user()
                            );
                        }
                    }
                }
            }

            // Sincronizar nome com documento vinculado (Arquivos Digitais)
            if (isset($validated['nome'])) {
                $documentoVinculado = \App\Models\Documento::where('contrato_id', $contrato->id)->first();
                if ($documentoVinculado) {
                    $documentoVinculado->update(['titulo' => $validated['nome']]);
                    $documentoVinculado->registrarHistorico(
                        'Título atualizado via Meus Documentos',
                        'Título sincronizado: ' . $validated['nome'],
                        $request->user()
                    );
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Contrato atualizado com sucesso!',
                'contrato' => $contrato->fresh(['modelo', 'partes', 'criadoPor'])
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json(['message' => 'Contrato não encontrado'], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao atualizar contrato: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar contrato: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Excluir contrato
     */
    public function destroy(Request $request, $id)
    {
        try {
            $contrato = Contrato::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $contrato->empresa_id, 'contratos.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir este contrato'], 403);
            }

            // Verificar se há documento vinculado
            $documentoVinculado = \App\Models\Documento::where('contrato_id', $contrato->id)->first();
            if ($documentoVinculado) {
                return response()->json([
                    'message' => 'Este contrato possui um documento vinculado. Exclua o documento primeiro em Arquivos Digitais.',
                    'documento_id' => $documentoVinculado->id
                ], 400);
            }

            DB::transaction(function () use ($contrato) {
                // Remover arquivo gerado se existir
                if ($contrato->arquivo_gerado) {
                    // arquivo_gerado agora é path relativo
                    $fullPath = Storage::disk('public')->path($contrato->arquivo_gerado);
                    if (file_exists($fullPath)) {
                        unlink($fullPath);
                    }
                }

                // Remover partes do pivot
                ContratoParte::where('contrato_id', $contrato->id)->delete();

                $contrato->delete();
            });

            return response()->json(['message' => 'Contrato excluído com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Contrato não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir contrato: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir contrato'], 500);
        }
    }

    /**
     * Download do arquivo DOCX do contrato
     */
    public function download(Request $request, $id)
    {
        try {
            $contrato = Contrato::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $contrato->empresa_id, 'contratos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para baixar este contrato'], 403);
            }

            // Buscar documento associado na tabela documentos (igual Arquivos Digitais)
            $documento = \App\Models\Documento::where('contrato_id', $contrato->id)->first();

            if (!$documento || !$documento->arquivo_path) {
                return response()->json(['message' => 'Este contrato não possui arquivo gerado.'], 404);
            }

            // Usar o arquivo_path do documento (igual ao DocumentoController)
            $path = Storage::disk('public')->path($documento->arquivo_path);

            if (!file_exists($path)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor.'], 404);
            }

            // Sanitizar o nome do arquivo
            $filename = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $contrato->nome);
            $filename = $filename . '.' . $documento->tipo_arquivo;

            return response()->download($path, $filename);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Contrato não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao baixar contrato: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao baixar contrato.'], 500);
        }
    }

    /**
     * Download do contrato em PDF (converte DOCX para PDF)
     */
    public function downloadPdf(Request $request, $id)
    {
        try {
            $contrato = Contrato::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $contrato->empresa_id, 'contratos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para baixar este contrato'], 403);
            }

            // Buscar documento associado
            $documento = \App\Models\Documento::where('contrato_id', $contrato->id)->first();

            if (!$documento || !$documento->arquivo_path) {
                return response()->json(['message' => 'Este contrato não possui arquivo gerado.'], 404);
            }

            $docxPath = Storage::disk('public')->path($documento->arquivo_path);

            if (!file_exists($docxPath)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor.'], 404);
            }

            // Criar diretório temporário para PDF
            $tempDir = storage_path('app/temp');
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }

            // Nome do arquivo PDF
            $pdfFilename = pathinfo($docxPath, PATHINFO_FILENAME) . '.pdf';
            $pdfPath = $tempDir . '/' . $pdfFilename;

            // Tentar converter usando LibreOffice
            $libreOfficePath = $this->findLibreOfficePath();

            if (!$libreOfficePath) {
                return response()->json([
                    'message' => 'Conversão para PDF não disponível. LibreOffice não está instalado no servidor. Por favor, baixe o Word e converta manualmente.'
                ], 503);
            }

            // Executar conversão
            // Definir HOME e UserInstallation para evitar erro de permissão do LibreOffice
            // quando rodando como www-data
            $userInstallation = $tempDir . '/libreoffice_profile';
            if (!is_dir($userInstallation)) {
                mkdir($userInstallation, 0755, true);
            }

            $command = sprintf(
                'HOME="%s" "%s" --headless --norestore -env:UserInstallation=file:///%s --convert-to pdf --outdir "%s" "%s" 2>&1',
                $tempDir,
                $libreOfficePath,
                $userInstallation,
                $tempDir,
                $docxPath
            );

            exec($command, $output, $returnCode);

            if ($returnCode !== 0 || !file_exists($pdfPath)) {
                Log::error('Erro na conversão para PDF: ' . implode("\n", $output));
                return response()->json([
                    'message' => 'Erro ao converter para PDF. Por favor, baixe o Word e converta manualmente.'
                ], 500);
            }

            // Sanitizar nome do arquivo
            $downloadFilename = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $contrato->nome) . '.pdf';

            // Retornar arquivo e deletar após envio
            return response()->download($pdfPath, $downloadFilename)->deleteFileAfterSend(true);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Contrato não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao baixar contrato em PDF: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao baixar contrato em PDF.'], 500);
        }
    }

    /**
     * Encontrar caminho do LibreOffice no sistema
     */
    private function findLibreOfficePath(): ?string
    {
        // Caminhos comuns do LibreOffice
        $paths = [
            // Linux
            '/usr/bin/soffice',
            '/usr/bin/libreoffice',
            '/usr/local/bin/soffice',
            // Windows
            'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
            'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            // macOS
            '/Applications/LibreOffice.app/Contents/MacOS/soffice',
        ];

        foreach ($paths as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        // Tentar encontrar via which/where
        if (PHP_OS_FAMILY === 'Windows') {
            exec('where soffice 2>nul', $output, $returnCode);
        } else {
            exec('which soffice 2>/dev/null', $output, $returnCode);
        }

        if ($returnCode === 0 && !empty($output[0])) {
            return trim($output[0]);
        }

        return null;
    }

    /**
     * Migrar contratos existentes para o módulo de Documentos
     */
    public function migrarParaDocumentos(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para migrar contratos'], 403);
        }

        try {
            // Buscar contratos que ainda não têm documento associado
            $contratosExistentes = Contrato::where('empresa_id', $empresaId)
                ->with('modelo')
                ->whereNotExists(function ($query) {
                    $query->select(\DB::raw(1))
                        ->from('documentos')
                        ->whereColumn('documentos.contrato_id', 'contratos.id');
                })
                ->get();

            $migrados = 0;

            // Valores padrão do request
            $valorContrato = $request->input('valor_contrato');
            $indiceReajuste = $request->input('indice_reajuste');
            $prazoMeses = $request->input('prazo_meses');
            $tipoOperacao = $request->input('tipo_operacao');

            foreach ($contratosExistentes as $contrato) {
                // Extrair caminho do arquivo
                $arquivoUrl = $contrato->arquivo_gerado;
                $arquivoPath = $arquivoUrl ? str_replace(asset('storage/'), '', $arquivoUrl) : null;

                // Criar documento
                $documento = \App\Models\Documento::create([
                    'empresa_id' => $contrato->empresa_id,
                    'contrato_id' => $contrato->id,
                    'titulo' => $contrato->nome,
                    'descricao' => $contrato->modelo ? 'Contrato gerado a partir do modelo: ' . $contrato->modelo->nome : 'Contrato migrado',
                    'status' => $contrato->status === 'assinado' ? 'assinado' : ($contrato->status === 'cancelado' ? 'rescindido' : 'rascunho'),
                    'tipo_arquivo' => 'docx',
                    'arquivo_path' => $arquivoPath,
                    'valor_contrato' => $valorContrato,
                    'indice_reajuste' => $indiceReajuste,
                    'prazo_meses' => $prazoMeses,
                    'tipo_operacao' => $tipoOperacao,
                    'is_externo' => false,
                    'created_by' => $contrato->created_by,
                    'created_at' => $contrato->created_at,
                ]);

                // Vincular partes
                if ($contrato->contratante_id) {
                    \App\Models\DocumentoParte::create([
                        'documento_id' => $documento->id,
                        'parte_id' => $contrato->contratante_id,
                        'papel' => 'Contratante',
                    ]);
                }

                if ($contrato->contratado_id) {
                    \App\Models\DocumentoParte::create([
                        'documento_id' => $documento->id,
                        'parte_id' => $contrato->contratado_id,
                        'papel' => 'Contratado',
                    ]);
                }

                // Registrar histórico
                $documento->registrarHistorico(
                    'Documento migrado do módulo de Contratos',
                    'Migração automática para Arquivos Digitais',
                    $request->user()
                );

                $migrados++;
            }

            return response()->json([
                'message' => $migrados > 0
                    ? "{$migrados} contrato(s) migrado(s) com sucesso para Arquivos Digitais!"
                    : 'Nenhum contrato pendente de migração.',
                'migrados' => $migrados,
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao migrar contratos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao migrar contratos: ' . $e->getMessage()], 500);
        }
    }
}
