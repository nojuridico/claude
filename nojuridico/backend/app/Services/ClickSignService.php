<?php

namespace App\Services;

use App\Models\EmpresaClickSignConfig;
use App\Models\DocumentoAssinatura;
use App\Models\Documento;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ClickSignService
{
    protected EmpresaClickSignConfig $config;
    protected string $baseUrl;
    protected string $token;

    /**
     * Inicializa o service com a configuração da empresa
     */
    public function __construct(EmpresaClickSignConfig $config)
    {
        $this->config = $config;
        $this->baseUrl = $config->getApiBaseUrl();
        $this->token = $config->getDecryptedToken() ?? '';
    }

    /**
     * Factory method para criar instância a partir do ID da empresa
     */
    public static function forEmpresa(int $empresaId): ?self
    {
        $config = EmpresaClickSignConfig::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->first();

        if (!$config || !$config->access_token) {
            return null;
        }

        return new self($config);
    }

    /**
     * Testa a conexão com a API
     */
    public function testarConexao(): array
    {
        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
                ->get("{$this->baseUrl}/api/v3/envelopes", [
                    'access_token' => $this->token,
                    'page_size' => 1,
                ]);

            if ($response->successful()) {
                return [
                    'sucesso' => true,
                    'mensagem' => 'Conexão estabelecida com sucesso!',
                ];
            }

            $body = $response->json();
            $errorMsg = $body['errors'][0]['message'] ?? $body['message'] ?? $body['error'] ?? 'Token inválido ou expirado';

            return [
                'sucesso' => false,
                'mensagem' => 'Falha na autenticação: ' . $errorMsg,
            ];
        } catch (\Exception $e) {
            return [
                'sucesso' => false,
                'mensagem' => 'Erro de conexão: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Cria um envelope (container para documentos)
     */
    public function criarEnvelope(string $nome): ?array
    {
        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
                ->post("{$this->baseUrl}/api/v3/envelopes?access_token={$this->token}", [
                    'data' => [
                        'type' => 'envelopes',
                        'attributes' => [
                            'name' => $nome,
                            'locale' => 'pt-BR',
                            'auto_close' => true,
                            'remind_interval' => 3,
                            'block_after_refusal' => true,
                        ],
                    ],
                ]);

            if ($response->successful()) {
                $data = $response->json()['data'] ?? null;
                if ($data) {
                    return ['id' => $data['id'], ...$data['attributes'] ?? []];
                }
                return $response->json();
            }

            Log::error('ClickSign - Erro ao criar envelope', [
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao criar envelope', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Faz upload de um documento para o envelope
     */
    public function uploadDocumento(string $envelopeId, string $filePath, string $fileName): ?array
    {
        try {
            // Ler o arquivo do storage
            $fileContent = Storage::disk('public')->get($filePath);
            $base64Content = base64_encode($fileContent);

            // Detectar MIME type baseado na extensão
            $extensao = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $mimeTypes = [
                'pdf' => 'application/pdf',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'doc' => 'application/msword',
                'txt' => 'text/plain',
                'png' => 'image/png',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
            ];
            $mimeType = $mimeTypes[$extensao] ?? 'application/octet-stream';

            // Garantir que o nome do arquivo tenha a extensão correta
            $sanitizedFileName = preg_replace(
                '/[^a-zA-Z0-9._-]/',
                '_',
                iconv('UTF-8', 'ASCII//TRANSLIT', pathinfo($filePath, PATHINFO_FILENAME))
            ) . '.' . $extensao;

            $response = Http::withHeaders($this->getHeaders())
                ->post($this->buildUrl("/api/v3/envelopes/{$envelopeId}/documents"), [
                    'data' => [
                        'type' => 'documents',
                        'attributes' => [
                            'filename' => $sanitizedFileName,
                            'content_base64' => "data:{$mimeType};base64,{$base64Content}",
                        ],
                    ],
                ]);

            if ($response->successful()) {
                $data = $response->json()['data'] ?? null;
                Log::info('ClickSign - Upload documento sucesso', [
                    'envelope_id' => $envelopeId,
                    'document_id' => $data['id'] ?? null,
                    'filename' => $sanitizedFileName,
                ]);
                if ($data) {
                    return ['id' => $data['id'], ...$data['attributes'] ?? []];
                }
                return $response->json();
            }

            Log::error('ClickSign - Erro ao upload documento', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao upload documento', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Adiciona um signatário ao envelope
     */
    public function adicionarSignatario(string $envelopeId, array $signatario): ?array
    {
        try {
            // Sanitizar nome - remover acentos
            $sanitizedName = iconv('UTF-8', 'ASCII//TRANSLIT', $signatario['nome']);

            // Construir attributes apenas com campos válidos
            $attributes = [
                'name' => $sanitizedName,
                'email' => $signatario['email'],
            ];

            // Adicionar telefone apenas se não for vazio
            if (!empty($signatario['telefone'])) {
                $attributes['phone_number'] = $signatario['telefone'];
            }

            // Adicionar CPF apenas se não for vazio
            if (!empty($signatario['cpf'])) {
                $attributes['documentation'] = $signatario['cpf'];
            }

            Log::info('ClickSign - Adicionando signatário', [
                'envelope_id' => $envelopeId,
                'attributes' => $attributes,
            ]);

            $response = Http::withHeaders($this->getHeaders())
                ->post($this->buildUrl("/api/v3/envelopes/{$envelopeId}/signers"), [
                    'data' => [
                        'type' => 'signers',
                        'attributes' => $attributes,
                    ],
                ]);

            if ($response->successful()) {
                $data = $response->json()['data'] ?? null;
                if ($data) {
                    return ['id' => $data['id'], ...$data['attributes'] ?? []];
                }
                return $response->json();
            }

            Log::error('ClickSign - Erro ao adicionar signatário', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao adicionar signatário', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Adiciona requisito de QUALIFICAÇÃO (action: agree, role: sign)
     */
    public function adicionarRequisitoQualificacao(string $envelopeId, string $signerId, string $documentId): ?array
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->post($this->buildUrl("/api/v3/envelopes/{$envelopeId}/requirements"), [
                    'data' => [
                        'type' => 'requirements',
                        'attributes' => [
                            'action' => 'agree',
                            'role' => 'sign',
                        ],
                        'relationships' => [
                            'document' => [
                                'data' => [
                                    'type' => 'documents',
                                    'id' => $documentId,
                                ],
                            ],
                            'signer' => [
                                'data' => [
                                    'type' => 'signers',
                                    'id' => $signerId,
                                ],
                            ],
                        ],
                    ],
                ]);

            if ($response->successful()) {
                Log::info('ClickSign - Requisito qualificação criado', [
                    'envelope_id' => $envelopeId,
                    'signer_id' => $signerId,
                ]);
                return $response->json();
            }

            Log::error('ClickSign - Erro ao adicionar requisito qualificação', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao adicionar requisito qualificação', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Adiciona requisito de AUTENTICAÇÃO (action: provide_evidence, auth: email)
     */
    public function adicionarRequisitoAutenticacao(string $envelopeId, string $signerId, string $documentId, string $tipoAuth = 'email'): ?array
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->post($this->buildUrl("/api/v3/envelopes/{$envelopeId}/requirements"), [
                    'data' => [
                        'type' => 'requirements',
                        'attributes' => [
                            'action' => 'provide_evidence',
                            'auth' => $tipoAuth,
                        ],
                        'relationships' => [
                            'document' => [
                                'data' => [
                                    'type' => 'documents',
                                    'id' => $documentId,
                                ],
                            ],
                            'signer' => [
                                'data' => [
                                    'type' => 'signers',
                                    'id' => $signerId,
                                ],
                            ],
                        ],
                    ],
                ]);

            if ($response->successful()) {
                Log::info('ClickSign - Requisito autenticação criado', [
                    'envelope_id' => $envelopeId,
                    'signer_id' => $signerId,
                    'auth' => $tipoAuth,
                ]);
                return $response->json();
            }

            Log::error('ClickSign - Erro ao adicionar requisito autenticação', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao adicionar requisito autenticação', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Ativa o envelope (muda status de draft para running)
     */
    public function ativarEnvelope(string $envelopeId): bool
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->patch($this->buildUrl("/api/v3/envelopes/{$envelopeId}"), [
                    'data' => [
                        'id' => $envelopeId,
                        'type' => 'envelopes',
                        'attributes' => [
                            'status' => 'running',
                        ],
                    ],
                ]);

            if ($response->successful()) {
                return true;
            }

            Log::error('ClickSign - Erro ao ativar envelope', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao ativar envelope', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Envia notificação para um signatário específico
     */
    public function notificarSignatario(string $envelopeId, string $signerId, ?string $mensagem = null): bool
    {
        try {
            $attributes = [];
            if ($mensagem) {
                $attributes['message'] = $mensagem;
            }

            $response = Http::withHeaders($this->getHeaders())
                ->post($this->buildUrl("/api/v3/envelopes/{$envelopeId}/signers/{$signerId}/notifications"), [
                    'data' => [
                        'type' => 'notifications',
                        'attributes' => $attributes ?: new \stdClass(),
                    ],
                ]);

            if ($response->successful()) {
                Log::info('ClickSign - Notificação enviada', [
                    'envelope_id' => $envelopeId,
                    'signer_id' => $signerId,
                ]);
                return true;
            }

            Log::error('ClickSign - Erro ao notificar signatário', [
                'envelope_id' => $envelopeId,
                'signer_id' => $signerId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao notificar signatário', [
                'signer_id' => $signerId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Envia notificação para TODOS os signatários do envelope
     */
    public function notificarTodosSignatarios(string $envelopeId, ?string $mensagem = null): bool
    {
        try {
            $attributes = [];
            if ($mensagem) {
                $attributes['message'] = $mensagem;
            }

            $response = Http::withHeaders($this->getHeaders())
                ->post($this->buildUrl("/api/v3/envelopes/{$envelopeId}/notifications"), [
                    'data' => [
                        'type' => 'notifications',
                        'attributes' => $attributes ?: new \stdClass(),
                    ],
                ]);

            if ($response->successful()) {
                Log::info('ClickSign - Notificação enviada para todos signatários', [
                    'envelope_id' => $envelopeId,
                ]);
                return true;
            }

            Log::error('ClickSign - Erro ao notificar signatários do envelope', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao notificar signatários', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Consulta status do envelope
     */
    public function consultarEnvelope(string $envelopeId): ?array
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->buildUrl("/api/v3/envelopes/{$envelopeId}"));

            if ($response->successful()) {
                return $response->json()['envelope'] ?? $response->json();
            }

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao consultar envelope', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Consulta eventos de um documento específico
     */
    public function consultarEventosDocumento(string $envelopeId, string $documentId): ?array
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->buildUrl("/api/v3/envelopes/{$envelopeId}/documents/{$documentId}/events"));

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('ClickSign - Erro ao consultar eventos do documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'status' => $response->status(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao consultar eventos do documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Consulta eventos de todos os documentos do envelope
     */
    public function consultarEventosEnvelope(string $envelopeId): ?array
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->buildUrl("/api/v3/envelopes/{$envelopeId}/events"));

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('ClickSign - Erro ao consultar eventos do envelope', [
                'envelope_id' => $envelopeId,
                'status' => $response->status(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao consultar eventos do envelope', [
                'envelope_id' => $envelopeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Cancela um documento (status: canceled)
     */
    public function cancelarDocumento(string $envelopeId, string $documentId): bool
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->patch($this->buildUrl("/api/v3/envelopes/{$envelopeId}/documents/{$documentId}"), [
                    'data' => [
                        'id' => $documentId,
                        'type' => 'documents',
                        'attributes' => [
                            'status' => 'canceled',
                        ],
                    ],
                ]);

            if ($response->successful()) {
                Log::info('ClickSign - Documento cancelado', [
                    'envelope_id' => $envelopeId,
                    'document_id' => $documentId,
                ]);
                return true;
            }

            Log::error('ClickSign - Erro ao cancelar documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao cancelar documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Finaliza um documento (status: closed)
     */
    public function finalizarDocumento(string $envelopeId, string $documentId): bool
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->patch($this->buildUrl("/api/v3/envelopes/{$envelopeId}/documents/{$documentId}"), [
                    'data' => [
                        'id' => $documentId,
                        'type' => 'documents',
                        'attributes' => [
                            'status' => 'closed',
                        ],
                    ],
                ]);

            if ($response->successful()) {
                Log::info('ClickSign - Documento finalizado', [
                    'envelope_id' => $envelopeId,
                    'document_id' => $documentId,
                ]);
                return true;
            }

            Log::error('ClickSign - Erro ao finalizar documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao finalizar documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Baixa o documento assinado (PDF com assinaturas) da ClickSign
     * Usa API v1 que retorna a URL de download em downloads.signed_file_url
     */
    public function downloadDocumentoAssinado(string $envelopeId, string $documentId): ?string
    {
        try {
            // Tentar primeiro o endpoint v1 que retorna a URL de download
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])->get("{$this->baseUrl}/api/v1/documents/{$documentId}", [
                        'access_token' => $this->token,
                    ]);

            if ($response->successful()) {
                $data = $response->json();

                // A API v1 retorna downloads.signed_file_url
                $signedFileUrl = $data['document']['downloads']['signed_file_url'] ?? null;

                if ($signedFileUrl) {
                    Log::info('ClickSign - URL de download obtida via v1', [
                        'envelope_id' => $envelopeId,
                        'document_id' => $documentId,
                    ]);
                    return $signedFileUrl;
                }

                // Tentar também o original_file_url se o signed não existir
                $originalFileUrl = $data['document']['downloads']['original_file_url'] ?? null;
                if ($originalFileUrl) {
                    Log::info('ClickSign - URL original obtida (documento pode não estar assinado ainda)', [
                        'envelope_id' => $envelopeId,
                        'document_id' => $documentId,
                    ]);
                    return $originalFileUrl;
                }
            }

            // Fallback: tentar endpoint v3
            $responseV3 = Http::withHeaders($this->getHeaders())
                ->get($this->buildUrl("/api/v3/envelopes/{$envelopeId}/documents/{$documentId}"));

            if ($responseV3->successful()) {
                $dataV3 = $responseV3->json();

                // Procurar por download_url em vários lugares possíveis
                $downloadUrl = $dataV3['data']['attributes']['download_url']
                    ?? $dataV3['data']['attributes']['signed_file_url']
                    ?? null;

                if ($downloadUrl) {
                    Log::info('ClickSign - URL de download obtida via v3', [
                        'envelope_id' => $envelopeId,
                        'document_id' => $documentId,
                    ]);
                    return $downloadUrl;
                }
            }

            Log::error('ClickSign - Erro ao obter download do documento', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'status_v1' => $response->status(),
                'response_v1' => $response->json(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('ClickSign - Exceção ao baixar documento assinado', [
                'envelope_id' => $envelopeId,
                'document_id' => $documentId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Fluxo completo: Envia documento para assinatura
     */
    public function enviarParaAssinatura(Documento $documento, array $signatarios): array
    {
        try {
            // 1. Verificar se documento tem arquivo
            if (!$documento->arquivo_path) {
                return ['sucesso' => false, 'mensagem' => 'Documento não possui arquivo anexado'];
            }

            // 2. Criar envelope
            $envelope = $this->criarEnvelope($documento->titulo);
            if (!$envelope) {
                return ['sucesso' => false, 'mensagem' => 'Erro ao criar envelope no ClickSign'];
            }

            $envelopeId = $envelope['id'];

            // 3. Upload do documento (API aceita PDF, Word, TXT, imagens)
            $doc = $this->uploadDocumento(
                $envelopeId,
                $documento->arquivo_path,
                $documento->titulo
            );
            if (!$doc) {
                return ['sucesso' => false, 'mensagem' => 'Erro ao fazer upload do documento'];
            }

            $documentId = $doc['id'];

            // 4. Adicionar signatários e seus requisitos de assinatura
            $signerIds = [];
            foreach ($signatarios as $sig) {
                $signer = $this->adicionarSignatario($envelopeId, $sig);
                if ($signer) {
                    $signerIds[] = [
                        'id' => $signer['id'],
                        'nome' => $sig['nome'],
                        'email' => $sig['email'],
                        'status' => 'pendente',
                    ];

                    // Adicionar requisito de QUALIFICAÇÃO (action: agree, role: sign)
                    $this->adicionarRequisitoQualificacao($envelopeId, $signer['id'], $documentId);

                    // Adicionar requisito de AUTENTICAÇÃO (action: provide_evidence, auth: email)
                    $this->adicionarRequisitoAutenticacao($envelopeId, $signer['id'], $documentId, 'email');
                }
            }

            if (empty($signerIds)) {
                return ['sucesso' => false, 'mensagem' => 'Não foi possível adicionar signatários'];
            }

            // 5. Ativar envelope
            if (!$this->ativarEnvelope($envelopeId)) {
                return ['sucesso' => false, 'mensagem' => 'Erro ao ativar envelope'];
            }

            // 6. Notificar todos os signatários
            $this->notificarTodosSignatarios($envelopeId);

            // 7. Salvar registro de assinatura
            $assinatura = DocumentoAssinatura::updateOrCreate(
                ['documento_id' => $documento->id],
                [
                    'clicksign_envelope_id' => $envelopeId,
                    'clicksign_document_id' => $documentId,
                    'status' => DocumentoAssinatura::STATUS_ENVIADO,
                    'enviado_em' => now(),
                    'signatarios' => $signerIds,
                ]
            );

            // 8. Atualizar status do documento
            $documento->update(['status' => Documento::STATUS_ENVIADO_ASSINATURA]);

            return [
                'sucesso' => true,
                'mensagem' => 'Documento enviado para assinatura com sucesso!',
                'assinatura' => $assinatura,
            ];

        } catch (\Exception $e) {
            Log::error('ClickSign - Erro no fluxo de assinatura', [
                'documento_id' => $documento->id,
                'error' => $e->getMessage(),
            ]);

            return ['sucesso' => false, 'mensagem' => 'Erro interno: ' . $e->getMessage()];
        }
    }

    /**
     * Fluxo completo: Envia MÚLTIPLOS documentos para assinatura em um único envelope
     */
    public function enviarLoteParaAssinatura(array $documentos, array $signatarios): array
    {
        try {
            // 1. Verificar se todos os documentos têm arquivo
            foreach ($documentos as $documento) {
                if (!$documento->arquivo_path) {
                    return ['sucesso' => false, 'mensagem' => "Documento '{$documento->titulo}' não possui arquivo anexado"];
                }
            }

            // 2. Criar envelope com nome juntando os titulos dos documentos
            $qtd = count($documentos);
            $titulos = array_values(array_filter(array_map(
                fn($d) => trim((string) ($d->titulo ?? '')),
                $documentos
            )));
            $nomeEnvelope = !empty($titulos) ? implode(' + ', $titulos) : "Lote - {$qtd} documentos";
            if (mb_strlen($nomeEnvelope) > 100) {
                $nomeEnvelope = mb_substr($nomeEnvelope, 0, 97) . '...';
            }
            $envelope = $this->criarEnvelope($nomeEnvelope);
            if (!$envelope) {
                return ['sucesso' => false, 'mensagem' => 'Erro ao criar envelope no ClickSign'];
            }

            $envelopeId = $envelope['id'];

            // 3. Upload de todos os documentos (converte DOCX → PDF via OnlyOffice antes)
            $documentIds = [];
            foreach ($documentos as $documento) {
                $filePath = $documento->arquivo_path;
                $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
                if (in_array($ext, ['doc', 'docx'])) {
                    $converter = new \App\Services\PdfConverterService();
                    $pdfPath = $converter->convertWordToPdf($filePath);
                    if ($pdfPath) $filePath = $pdfPath;
                }
                $doc = $this->uploadDocumento(
                    $envelopeId,
                    $filePath,
                    $documento->titulo
                );
                if (!$doc) {
                    return ['sucesso' => false, 'mensagem' => "Erro ao fazer upload do documento '{$documento->titulo}'"];
                }
                $documentIds[$documento->id] = $doc['id'];
            }

            // 4. Adicionar signatários e vincular a TODOS os documentos
            $signerIds = [];
            foreach ($signatarios as $sig) {
                $signer = $this->adicionarSignatario($envelopeId, $sig);
                if ($signer) {
                    $signerIds[] = [
                        'id' => $signer['id'],
                        'nome' => $sig['nome'],
                        'email' => $sig['email'],
                        'status' => 'pendente',
                    ];

                    // Para cada documento, adicionar requisitos de qualificação e autenticação
                    foreach ($documentIds as $localDocId => $clickSignDocId) {
                        $this->adicionarRequisitoQualificacao($envelopeId, $signer['id'], $clickSignDocId);
                        $this->adicionarRequisitoAutenticacao($envelopeId, $signer['id'], $clickSignDocId, 'email');
                    }
                }
            }

            if (empty($signerIds)) {
                return ['sucesso' => false, 'mensagem' => 'Não foi possível adicionar signatários'];
            }

            // 5. Ativar envelope
            if (!$this->ativarEnvelope($envelopeId)) {
                return ['sucesso' => false, 'mensagem' => 'Erro ao ativar envelope'];
            }

            // 6. Notificar todos os signatários
            $this->notificarTodosSignatarios($envelopeId);

            // 7. Salvar registro de assinatura para CADA documento
            $assinaturas = [];
            foreach ($documentos as $documento) {
                $clickSignDocId = $documentIds[$documento->id];

                $assinatura = DocumentoAssinatura::updateOrCreate(
                    ['documento_id' => $documento->id],
                    [
                        'clicksign_envelope_id' => $envelopeId,
                        'clicksign_document_id' => $clickSignDocId,
                        'status' => DocumentoAssinatura::STATUS_ENVIADO,
                        'enviado_em' => now(),
                        'signatarios' => $signerIds,
                    ]
                );

                // 8. Atualizar status do documento
                $documento->update(['status' => Documento::STATUS_ENVIADO_ASSINATURA]);

                $assinaturas[] = $assinatura;
            }

            return [
                'sucesso' => true,
                'mensagem' => "{$qtd} documento(s) enviado(s) para assinatura com sucesso!",
                'envelope_id' => $envelopeId,
                'assinaturas' => $assinaturas,
            ];

        } catch (\Exception $e) {
            Log::error('ClickSign - Erro no fluxo de assinatura em lote', [
                'documentos' => collect($documentos)->pluck('id')->toArray(),
                'error' => $e->getMessage(),
            ]);

            return ['sucesso' => false, 'mensagem' => 'Erro interno: ' . $e->getMessage()];
        }
    }

    /**
     * Headers padrão para requisições
     */
    protected function getHeaders(): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    /**
     * Constrói URL com access_token como query parameter
     */
    protected function buildUrl(string $path): string
    {
        $separator = str_contains($path, '?') ? '&' : '?';
        return "{$this->baseUrl}{$path}{$separator}access_token={$this->token}";
    }
}
