<?php

namespace App\Services;

use App\Models\EmpresaZapSignConfig;
use App\Models\DocumentoAssinatura;
use App\Models\Documento;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Integracao com ZapSign — https://docs.zapsign.com.br
 *
 * Modelo de envelope:
 *  - Documento principal: POST /docs/  (cria 1 doc com signers)
 *  - Documentos extras (anexos): "extra_docs" no payload do mesmo POST
 *  - Cada documento criado tem um "open_id" e "token" usado para download/status
 *
 * Para multiplos documentos numa mesma assinatura, ZapSign aceita o array
 * "extra_docs" no momento da criacao. Todos compartilham os mesmos signatarios.
 */
class ZapSignService
{
    protected EmpresaZapSignConfig $config;
    protected string $baseUrl;
    protected string $token;

    public function __construct(EmpresaZapSignConfig $config)
    {
        $this->config = $config;
        $this->baseUrl = $config->getApiBaseUrl();
        $this->token = $config->getDecryptedToken() ?? '';
    }

    public static function forEmpresa(int $empresaId): ?self
    {
        $config = EmpresaZapSignConfig::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->first();

        if (!$config || !$config->api_token) {
            return null;
        }

        return new self($config);
    }

    /**
     * Testa a conexao listando 1 doc — endpoint GET /docs/
     */
    public function testarConexao(): array
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->get("{$this->baseUrl}/docs/", ['page_size' => 1]);

            if ($response->successful()) {
                return ['sucesso' => true, 'mensagem' => 'Conexao com ZapSign estabelecida.'];
            }

            $body = $response->json();
            $msg = $body['detail'] ?? $body['message'] ?? 'Token invalido ou expirado';
            return ['sucesso' => false, 'mensagem' => 'Falha: ' . $msg];
        } catch (\Throwable $e) {
            return ['sucesso' => false, 'mensagem' => 'Erro de conexao: ' . $e->getMessage()];
        }
    }

    /**
     * Envia 1+ documentos para assinatura no ZapSign.
     *
     * @param Documento[] $documentos Documentos a serem assinados (o primeiro vira o doc principal, os demais "extra_docs").
     * @param array $signatarios Lista [['nome' => '', 'email' => '', 'cpf' => '', 'telefone' => '']].
     * @param array $opcoes Opcoes adicionais (ex: 'mensagem', 'lembrar', 'data_limite').
     * @return array{sucesso:bool, mensagem:string, envelope_id?:string, documentos?:array}
     */
    public function enviarParaAssinatura(array $documentos, array $signatarios, array $opcoes = []): array
    {
        if (empty($documentos)) {
            return ['sucesso' => false, 'mensagem' => 'Nenhum documento informado.'];
        }
        if (empty($signatarios)) {
            return ['sucesso' => false, 'mensagem' => 'Nenhum signatario informado.'];
        }

        try {
            $documentoPrincipal = $documentos[0];

            // Converte CADA documento para PDF (iLovePDF + fallback DomPDF/LibreOffice)
            $pdfResolver = new \App\Services\DocumentoPdfService();
            $arquivosCarregados = []; // [['doc' => Documento, 'bytes' => string], ...]
            foreach ($documentos as $doc) {
                $bytes = $pdfResolver->obterPdfBytes($doc);
                if (!$bytes) {
                    return [
                        'sucesso' => false,
                        'mensagem' => "O documento '{$doc->titulo}' nao pode ser convertido em PDF. " . $pdfResolver->dicaErroConversao($doc),
                    ];
                }
                $arquivosCarregados[] = ['doc' => $doc, 'bytes' => $bytes];
            }

            // Para garantir 1 envelope = 1 e-mail no ZapSign, mesclamos todos os PDFs em 1.
            $bytesParaEnviar = $arquivosCarregados[0]['bytes'];
            if (count($arquivosCarregados) > 1) {
                $merged = $this->mesclarPdfs(array_column($arquivosCarregados, 'bytes'));
                if ($merged) {
                    $bytesParaEnviar = $merged;
                } else {
                    return [
                        'sucesso' => false,
                        'mensagem' => 'Falha ao mesclar os PDFs do envelope. Verifique os arquivos e tente novamente.',
                    ];
                }
            }

            $usaMerged = count($arquivosCarregados) > 1;

            $nomeEnvelope = $this->montarNomeEnvelope($documentos);

            $payload = [
                'name' => $nomeEnvelope,
                'base64_pdf' => base64_encode($bytesParaEnviar),
                'signers' => array_map(fn ($s) => $this->mapSignatario($s), $signatarios),
                'lang' => 'pt-br',
                'external_id' => 'doc-' . $documentoPrincipal->id,
                // Quando o toggle "Ambiente de Produção" está desligado, ZapSign exige sandbox=true
                'sandbox' => !$this->config->ambiente_producao,
            ];

            if (!empty($opcoes['mensagem'])) {
                $payload['observers'] = [];
                $payload['signed_file_only_finished'] = true;
            }
            if (!empty($opcoes['data_limite'])) {
                $payload['date_limit_to_sign'] = $opcoes['data_limite']; // YYYY-MM-DD
            }

            $response = Http::withToken($this->token)
                ->acceptJson()
                ->asJson()
                ->post("{$this->baseUrl}/docs/", $payload);

            if (!$response->successful()) {
                $body = $response->json();
                $rawBody = $response->body();
                $status = $response->status();

                // Tenta extrair a melhor mensagem possivel do retorno do ZapSign
                $msg = null;
                if (is_array($body)) {
                    if (!empty($body['detail'])) $msg = $body['detail'];
                    elseif (!empty($body['message'])) $msg = $body['message'];
                    elseif (!empty($body['errors']) && is_array($body['errors'])) {
                        $primeiroErro = is_array(reset($body['errors'])) ? reset(reset($body['errors'])) : reset($body['errors']);
                        $msg = is_string($primeiroErro) ? $primeiroErro : json_encode($body['errors']);
                    } else {
                        // Erros de campo: { signers: ["...erro..."], base64_pdf: ["..."] }
                        $partes = [];
                        foreach ($body as $campo => $erro) {
                            if (is_array($erro)) {
                                $partes[] = "$campo: " . implode(', ', array_map('strval', $erro));
                            } elseif (is_string($erro)) {
                                $partes[] = "$campo: $erro";
                            }
                        }
                        if (!empty($partes)) $msg = implode(' | ', $partes);
                    }
                }
                if (!$msg) {
                    // Fallback: usa o body bruto truncado
                    $msg = $rawBody ? mb_substr(strip_tags($rawBody), 0, 300) : 'Falha ao criar documento';
                }

                Log::error('ZapSign: erro ao criar documento', [
                    'status' => $status,
                    'body_decoded' => $body,
                    'body_raw_truncado' => mb_substr((string) $rawBody, 0, 1000),
                    'url' => "{$this->baseUrl}/docs/",
                    'payload_sample' => [
                        'name' => $payload['name'] ?? null,
                        'signers_count' => count($payload['signers'] ?? []),
                        'pdf_base64_kb' => isset($payload['base64_pdf']) ? round(strlen($payload['base64_pdf']) / 1024) : 0,
                    ],
                ]);

                return ['sucesso' => false, 'mensagem' => "ZapSign (HTTP $status): " . $msg];
            }

            $data = $response->json();
            // ZapSign retorna { open_id, token, name, signers: [...] }
            $envelopeToken = $data['token'] ?? null;
            $docInfos = [];

            // Persiste o PDF que foi enviado (merged ou unico) para o "Ver" mostrar o envelope inteiro
            if ($envelopeToken) {
                try {
                    \Illuminate\Support\Facades\Storage::disk('public')
                        ->put("envelopes/zapsign/{$envelopeToken}.pdf", $bytesParaEnviar);
                } catch (\Throwable $e) {
                    Log::warning('ZapSign: falha ao salvar PDF do envelope localmente', ['error' => $e->getMessage()]);
                }
            }

            // Todos os DocumentoAssinatura locais apontam para o mesmo doc no ZapSign
            foreach ($arquivosCarregados as $arq) {
                $docInfos[] = [
                    'documento_id' => $arq['doc']->id,
                    'provider_envelope_id' => $envelopeToken,
                    'provider_document_id' => $envelopeToken,
                ];
            }

            return [
                'sucesso' => true,
                'mensagem' => 'Documento(s) enviado(s) ao ZapSign.',
                'envelope_id' => $envelopeToken,
                'documentos' => $docInfos,
                'raw' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('ZapSign: excecao ao enviar', ['error' => $e->getMessage()]);
            return ['sucesso' => false, 'mensagem' => 'Erro: ' . $e->getMessage()];
        }
    }

    /**
     * Consulta status de um documento por token.
     */
    public function consultarStatus(string $documentToken): ?array
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->get("{$this->baseUrl}/docs/{$documentToken}/");

            if ($response->successful()) {
                return $response->json();
            }
            return null;
        } catch (\Throwable $e) {
            Log::error('ZapSign: erro ao consultar status', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * URL do PDF assinado quando disponivel — ZapSign expoe em "signed_file" apos assinatura.
     */
    public function downloadDocumentoAssinado(string $documentToken): ?string
    {
        $data = $this->consultarStatus($documentToken);
        if (!$data) return null;
        return $data['signed_file'] ?? $data['original_file'] ?? null;
    }

    /**
     * Cancela um documento via DELETE /docs/{token}/
     */
    public function cancelarDocumento(string $documentToken): bool
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->delete("{$this->baseUrl}/docs/{$documentToken}/");
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('ZapSign: erro ao cancelar', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Reenvia notificacao para todos os signatarios pendentes do documento.
     * ZapSign: POST /signers/{signer_token}/place-signatures/ ou /resend/
     */
    public function notificarSignatarios(string $documentToken): bool
    {
        try {
            $data = $this->consultarStatus($documentToken);
            if (!$data || empty($data['signers'])) return false;

            $algumOk = false;
            foreach ($data['signers'] as $signer) {
                if (($signer['status'] ?? '') === 'signed') continue;
                $signerToken = $signer['token'] ?? null;
                if (!$signerToken) continue;
                $resp = Http::withToken($this->token)
                    ->acceptJson()
                    ->post("{$this->baseUrl}/signer/{$signerToken}/resend/", [
                        'email' => true,
                    ]);
                if ($resp->successful()) $algumOk = true;
            }
            return $algumOk;
        } catch (\Throwable $e) {
            Log::error('ZapSign: erro ao reenviar notificacao', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Detecta o campo da API ZapSign apropriado para o conteudo binario.
     * Retorna 'base64_pdf' para PDF, 'base64_docx' para DOCX, null se desconhecido.
     * ZapSign NAO suporta .doc binario antigo — apenas .docx.
     */
    protected function detectarCampoArquivo(string $bytes, ?string $tipoArquivo = null): ?string
    {
        // Magic %PDF- nos primeiros 5 bytes
        if (substr($bytes, 0, 5) === '%PDF-') {
            return 'base64_pdf';
        }
        // DOCX = ZIP container — magic PK
        if (substr($bytes, 0, 2) === 'PK') {
            return 'base64_docx';
        }
        // Fallback pela extensao do tipo_arquivo
        $ext = strtolower((string) $tipoArquivo);
        if ($ext === 'pdf') return 'base64_pdf';
        if ($ext === 'docx') return 'base64_docx';
        return null;
    }

    /**
     * Monta o nome do envelope juntando os titulos dos documentos com " + ".
     * Trunca em 100 caracteres para nao estourar limite de emailSubject/nome.
     *
     * @param \App\Models\Documento[] $documentos
     */
    protected function montarNomeEnvelope(array $documentos): string
    {
        $titulos = array_values(array_filter(array_map(
            fn($d) => trim((string) ($d->titulo ?? '')),
            $documentos
        )));
        if (empty($titulos)) {
            return 'Envelope - ' . count($documentos) . ' documentos';
        }
        $nome = implode(' + ', $titulos);
        if (mb_strlen($nome) > 100) {
            $nome = mb_substr($nome, 0, 97) . '...';
        }
        return $nome;
    }

    /**
     * Mescla varios PDFs em 1 unico. Tenta primeiro a API do iLovePDF; se nao
     * estiver configurada ou falhar, cai no FPDI local.
     *
     * @param string[] $bytesArray Bytes brutos de cada PDF (na ordem desejada)
     */
    protected function mesclarPdfs(array $bytesArray): ?string
    {
        $tempFiles = [];
        try {
            // Persiste os bytes em disco para que tanto o iLovePDF quanto o FPDI possam ler.
            foreach ($bytesArray as $bytes) {
                $tmp = tempnam(sys_get_temp_dir(), 'zs_merge_') . '.pdf';
                file_put_contents($tmp, $bytes);
                $tempFiles[] = $tmp;
            }

            // 1) Tentativa: iLovePDF (cloud)
            $iLove = new \App\Services\ILovePdfService();
            if ($iLove->isConfigured()) {
                $merged = $iLove->mergePdfs($tempFiles);
                if ($merged) {
                    Log::info('ZapSign: PDFs mesclados via iLovePDF', [
                        'arquivos' => count($bytesArray),
                        'tamanho_kb' => round(strlen($merged) / 1024),
                    ]);
                    return $merged;
                }
                Log::warning('ZapSign: iLovePDF falhou no merge, tentando FPDI local');
            }

            // 2) Fallback: FPDI local
            $pdf = new \setasign\Fpdi\Fpdi();
            $totalPaginas = 0;
            foreach ($tempFiles as $tmp) {
                $pageCount = $pdf->setSourceFile($tmp);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $tpl = $pdf->importPage($i);
                    $size = $pdf->getTemplateSize($tpl);
                    $orientation = ($size['width'] > $size['height']) ? 'L' : 'P';
                    $pdf->AddPage($orientation, [$size['width'], $size['height']]);
                    $pdf->useTemplate($tpl);
                    $totalPaginas++;
                }
            }
            $resultado = $pdf->Output('S');
            Log::info('ZapSign: PDFs mesclados via FPDI local', [
                'arquivos' => count($bytesArray),
                'paginas_total' => $totalPaginas,
                'tamanho_kb' => round(strlen($resultado) / 1024),
            ]);
            return $resultado;
        } catch (\Throwable $e) {
            Log::error('ZapSign: erro ao mesclar PDFs', [
                'error' => $e->getMessage(),
                'arquivos' => count($bytesArray),
            ]);
            return null;
        } finally {
            foreach ($tempFiles as $tmp) {
                if (file_exists($tmp)) @unlink($tmp);
            }
        }
    }

    /**
     * Le os bytes do arquivo de um Documento (a partir do storage).
     */
    protected function lerPdfDocumento(Documento $doc): ?string
    {
        if (!$doc->arquivo_path) return null;
        try {
            return \Illuminate\Support\Facades\Storage::disk('public')->get($doc->arquivo_path);
        } catch (\Throwable $e) {
            Log::error('ZapSign: erro ao ler arquivo', ['doc' => $doc->id, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Mapeia formato interno para o esperado pelo ZapSign.
     * https://docs.zapsign.com.br/integracao-via-api-zapsign/criando-um-documento-pdf-base64
     */
    protected function mapSignatario(array $s): array
    {
        $nome = trim((string) ($s['nome'] ?? ''));
        $email = trim((string) ($s['email'] ?? ''));
        $telefone = preg_replace('/\D/', '', (string) ($s['telefone'] ?? $s['celular'] ?? ''));
        $cpf = preg_replace('/\D/', '', (string) ($s['cpf'] ?? $s['documento'] ?? ''));

        $signer = [
            'name' => $nome,
            'email' => $email,
            'auth_mode' => 'assinaturaTela',
            'send_automatic_email' => true,
            'send_automatic_whatsapp' => false,
        ];

        // Anexa telefone apenas se valido (tem que vir junto com phone_country)
        if ($telefone) {
            $signer['phone_country'] = '55';
            $signer['phone_number'] = $telefone;
        }
        // CPF apenas se valido (11 digitos)
        if ($cpf && strlen($cpf) === 11) {
            $signer['cpf'] = $cpf;
        }

        return $signer;
    }
}
