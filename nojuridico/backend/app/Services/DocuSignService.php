<?php

namespace App\Services;

use App\Models\EmpresaDocuSignConfig;
use App\Models\Documento;
use App\Support\VariavelAssinatura;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * Integracao com DocuSign eSignature REST API via JWT Grant.
 * https://developers.docusign.com/platform/auth/jwt/
 *
 * Modelo de envelope:
 *  - 1 envelope contem N documentos (campo "documents" no payload)
 *  - 1 envelope contem N signatarios em "recipients.signers"
 *  - Cada signatario assina TODOS os documentos do envelope (anchor tabs ou auto)
 */
class DocuSignService
{
    protected EmpresaDocuSignConfig $config;
    protected string $oauthBase;
    protected string $apiBase;
    protected string $integrationKey;
    protected string $userId;
    protected string $accountId;
    protected string $privateKey;

    public function __construct(EmpresaDocuSignConfig $config)
    {
        $this->config = $config;
        $this->oauthBase = $config->getOAuthBaseUrl();
        $this->apiBase = $config->getApiBaseUrl();
        $this->integrationKey = $config->getDecryptedIntegrationKey() ?? '';
        $this->userId = $config->getDecryptedUserId() ?? '';
        $this->accountId = $config->getDecryptedAccountId() ?? '';
        $this->privateKey = $config->getDecryptedPrivateKey() ?? '';
    }

    public static function forEmpresa(int $empresaId): ?self
    {
        $config = EmpresaDocuSignConfig::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->first();

        if (!$config || !$config->integration_key || !$config->user_id || !$config->account_id || !$config->private_key) {
            return null;
        }

        return new self($config);
    }

    /**
     * Ultimo erro detalhado do JWT grant (consent_required, invalid_grant, etc.)
     */
    protected ?string $lastAuthError = null;

    /**
     * Gera JWT, troca por access_token via OAuth e devolve.
     * Cacheia por ~50 min (token DocuSign vale 1h).
     */
    protected function getAccessToken(): ?string
    {
        $this->lastAuthError = null;
        $cacheKey = 'docusign_token_empresa_' . $this->config->empresa_id;
        $cached = Cache::get($cacheKey);
        if ($cached) return $cached;

        try {
            if (empty($this->privateKey)) {
                $this->lastAuthError = 'Private Key nao configurada.';
                return null;
            }

            // Monta o JWT
            $now = time();
            $header = $this->base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'RS256']));
            $payload = $this->base64UrlEncode(json_encode([
                'iss' => $this->integrationKey,
                'sub' => $this->userId,
                'aud' => str_replace(['https://', 'http://'], '', $this->oauthBase),
                'iat' => $now,
                'exp' => $now + 3600,
                'scope' => 'signature impersonation',
            ]));
            $signingInput = $header . '.' . $payload;

            $signature = '';
            $key = openssl_pkey_get_private($this->privateKey);
            if (!$key) {
                $opensslErr = '';
                while ($e = openssl_error_string()) $opensslErr .= $e . '; ';
                Log::error('DocuSign: chave privada invalida', ['openssl' => $opensslErr]);
                $this->lastAuthError = 'Chave privada invalida. Verifique se incluiu as linhas BEGIN/END RSA PRIVATE KEY e que nao foi truncada.';
                return null;
            }
            openssl_sign($signingInput, $signature, $key, 'SHA256');
            $jwt = $signingInput . '.' . $this->base64UrlEncode($signature);

            // Troca pelo access_token
            $response = Http::asForm()
                ->post("{$this->oauthBase}/oauth/token", [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (!$response->successful()) {
                $body = $response->json();
                $err = $body['error'] ?? '';
                $errDesc = $body['error_description'] ?? '';

                Log::error('DocuSign: falha no JWT grant', [
                    'status' => $response->status(),
                    'response' => $body,
                    'oauth_base' => $this->oauthBase,
                    'integration_key_prefix' => substr((string) $this->integrationKey, 0, 8),
                ]);

                // Mensagens conhecidas mais didaticas
                if ($err === 'consent_required') {
                    $consentUrl = $this->oauthBase . '/oauth/auth?response_type=code&scope=signature%20impersonation'
                        . '&client_id=' . urlencode((string) $this->integrationKey)
                        . '&redirect_uri=https://www.docusign.com';
                    $this->lastAuthError = 'Consentimento pendente. Abra esta URL no navegador uma vez e clique "Allow Access": ' . $consentUrl;
                } elseif ($err === 'invalid_grant') {
                    $this->lastAuthError = 'invalid_grant: User ID, Integration Key ou ambiente errados (ou Private Key nao bate com a chave publica cadastrada no DocuSign).';
                } elseif ($err === 'invalid_client') {
                    $this->lastAuthError = 'invalid_client: Integration Key nao reconhecida.';
                } else {
                    $this->lastAuthError = trim(($err ?: 'erro DocuSign') . ($errDesc ? " — {$errDesc}" : ''));
                }
                return null;
            }

            $token = $response->json('access_token');
            if ($token) {
                Cache::put($cacheKey, $token, now()->addMinutes(50));
                $apiBase = $this->descobrirApiBase($token);
                if ($apiBase) {
                    $this->apiBaseDescoberta = $apiBase;
                    Cache::put($cacheKey . '_api_base', $apiBase, now()->addMinutes(50));
                }
            }
            return $token;
        } catch (\Throwable $e) {
            Log::error('DocuSign: excecao no getAccessToken', ['error' => $e->getMessage()]);
            $this->lastAuthError = 'Excecao: ' . $e->getMessage();
            return null;
        }
    }

    /**
     * Host da API onde o cache do token ja tinha sido gravado (empresa ja
     * autenticada antes nessa janela de ~50min) — recupera o base_uri
     * descoberto junto com o token, pra nao precisar chamar userinfo de novo.
     */
    protected ?string $apiBaseDescoberta = null;

    /**
     * A API REST do DocuSign fica em hosts regionais diferentes por conta
     * (na1/na2/na3/eu/au...) — usar um host fixo generico pra producao
     * (www.docusign.net) causa "The specified User is not a member of the
     * specified Account" quando a conta real do cliente esta hospedada em
     * outro datacenter, mesmo o usuario sendo membro de verdade da conta.
     * Descobre o host real chamando /oauth/userinfo, como recomendado pela
     * documentacao oficial do DocuSign.
     */
    protected function descobrirApiBase(string $token): ?string
    {
        try {
            $response = Http::withToken($token)->acceptJson()->get("{$this->oauthBase}/oauth/userinfo");
            if (!$response->successful()) {
                return null;
            }
            $contas = $response->json('accounts') ?? [];
            foreach ($contas as $conta) {
                if (($conta['account_id'] ?? null) === $this->accountId) {
                    $baseUri = $conta['base_uri'] ?? null;
                    return $baseUri ? rtrim($baseUri, '/') . '/restapi' : null;
                }
            }
            Log::warning('DocuSign: account_id configurado nao encontrado nas contas do usuario (userinfo)', [
                'empresa_id' => $this->config->empresa_id,
                'account_id_configurado' => $this->accountId,
                'contas_do_usuario' => array_column($contas, 'account_id'),
            ]);
            return null;
        } catch (\Throwable $e) {
            Log::warning('DocuSign: falha ao descobrir api base via userinfo', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Host da API a usar nas chamadas: o descoberto via userinfo quando
     * disponivel (correto pra conta), com fallback pro host generico
     * estatico da config caso a descoberta falhe por qualquer motivo.
     */
    protected function obterApiBase(): string
    {
        if (!$this->apiBaseDescoberta) {
            $cacheKey = 'docusign_token_empresa_' . $this->config->empresa_id . '_api_base';
            $this->apiBaseDescoberta = Cache::get($cacheKey);
        }

        return $this->apiBaseDescoberta ?: $this->apiBase;
    }

    public function testarConexao(): array
    {
        $token = $this->getAccessToken();
        if (!$token) {
            return ['sucesso' => false, 'mensagem' => $this->lastAuthError ?: 'Nao foi possivel obter access_token. Verifique integration_key, user_id e private_key.'];
        }
        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->get("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}");
            if ($response->successful()) {
                return ['sucesso' => true, 'mensagem' => 'Conexao com DocuSign estabelecida.'];
            }
            $body = $response->json();
            $msg = $body['message'] ?? $body['errorCode'] ?? 'Conta invalida';
            return ['sucesso' => false, 'mensagem' => 'Falha: ' . $msg];
        } catch (\Throwable $e) {
            return ['sucesso' => false, 'mensagem' => 'Erro: ' . $e->getMessage()];
        }
    }

    /**
     * Cria um envelope no DocuSign com N documentos e N signatarios.
     *
     * $opcoes['ignorar_conjuge'] === true confirma o envio mesmo quando falta
     * o signatario conjuge que o modelo exige pra alguma parte ativa (ver
     * partesComConjugeFaltante()) -- sem essa flag, esse caso devolve
     * sucesso=false com erro="conjuge_ausente" + parte=N em vez de
     * simplesmente enviar sem o conjuge.
     *
     * @param Documento[] $documentos
     * @param array $signatarios [['nome'=>, 'email'=>, 'papel'=>, ...]]
     * @param array $opcoes ['ignorar_conjuge'=>bool, 'posicoes'=>array, 'assunto'=>string, 'mensagem'=>string]
     * @return array{sucesso:bool, mensagem:string, envelope_id?:string, documentos?:array, erro?:string, parte?:int}
     */
    public function enviarParaAssinatura(array $documentos, array $signatarios, array $opcoes = []): array
    {
        if (empty($documentos)) return ['sucesso' => false, 'mensagem' => 'Nenhum documento informado.'];
        if (empty($signatarios)) return ['sucesso' => false, 'mensagem' => 'Nenhum signatario informado.'];

        $token = $this->getAccessToken();
        if (!$token) {
            return ['sucesso' => false, 'mensagem' => $this->lastAuthError ?: 'Falha ao autenticar com DocuSign.'];
        }

        $tempPathsParaLimpar = [];
        try {
            $totalSignatarios = count($signatarios);

            // Papeis de parte ("PARTE_1", "CONJUGE_PARTE_1", ...) dos signatarios
            // que vieram vinculados a uma parte do documento -- usado pra resolver
            // blocos {{se_inicio}}...{{ASSINATURA_PARTE_N}}...{{se_fim}} por papel
            // em vez de por posicao/contagem (ver resolverBlocosAssinatura()).
            // Normaliza aqui (mesma normalizacao usada pro sufixo extraido do
            // documento) pra nao depender do chamador mandar exatamente
            // "PARTE_1" maiusculo -- um "parte_1" desativaria TODOS os blocos
            // condicionais em silencio se comparado cru contra o sufixo ja
            // normalizado.
            $papeisAtivos = array_values(array_filter(array_map(
                fn($s) => isset($s['papel']) && $s['papel'] !== '' ? VariavelAssinatura::normalizar($s['papel']) : null,
                $signatarios
            )));

            // Guarda do conjuge (residuo de C1/I4, revisao rodada 2) -- ver
            // aplicarGuardaConjuge().
            $erroGuardaConjuge = $this->aplicarGuardaConjuge($documentos, $papeisAtivos, $opcoes);
            if ($erroGuardaConjuge !== null) {
                return $erroGuardaConjuge;
            }

            // Converte cada documento para PDF (PDF puro, DOCX via LibreOffice/iLovePDF, HTML via DomPDF/iLovePDF)
            $pdfResolver = new \App\Services\DocumentoPdfService();
            $docs = [];
            $documentosParaAncoras = [];
            foreach ($documentos as $i => $doc) {
                // Resolve os blocos {{se_inicio}}...{{ASSINATURA_N}}/{{RUBRICA_N}}...{{se_fim}}
                // preservados na geracao (a quantidade/papeis de signatarios so e
                // conhecida agora) numa COPIA temporaria do .docx — o arquivo
                // original salvo do documento nao e alterado.
                $docParaConversao = $this->prepararDocumentoParaEnvio($doc, $totalSignatarios, $papeisAtivos, $tempPathsParaLimpar);
                $documentosParaAncoras[] = $docParaConversao;

                $bytes = $pdfResolver->obterPdfBytes($docParaConversao);
                if (!$bytes) {
                    return [
                        'sucesso' => false,
                        'mensagem' => "O documento '{$doc->titulo}' nao pode ser convertido em PDF. " . $pdfResolver->dicaErroConversao($doc),
                    ];
                }
                $docs[] = [
                    'documentBase64' => base64_encode($bytes),
                    'name' => $doc->titulo ?: ('Documento ' . $doc->id),
                    'fileExtension' => 'pdf',
                    'documentId' => (string) ($i + 1),
                ];
            }

            if (empty($docs)) {
                return ['sucesso' => false, 'mensagem' => 'Nenhum documento informado.'];
            }

            // Descobre quais {{ASSINATURA_N}}/{{RUBRICA_N}} existem de verdade nos
            // documentos (o autor do modelo digita esses marcadores no .docx; eles
            // sobrevivem a substituicao de variaveis de proposito). Usa isso pra
            // posicionar automaticamente via anchorString — sem exigir que o
            // usuario arraste o campo manualmente no DocuSign.
            $ancoras = $this->obterAncorasAssinatura($documentosParaAncoras);

            // Posicoes manuais (arrastadas na tela de envio), se houver — tem
            // prioridade sobre a ancora de texto quando presentes pro mesmo
            // signatario/tipo. Vem do positioner visual em % da pagina
            // (x/y/page/signatarioId/tipo) — converte pra pontos absolutos
            // usando o tamanho real de cada pagina do PDF sendo enviado.
            $posicoesManuais = $this->converterPosicoesPercentuais($opcoes['posicoes'] ?? [], $docs, $signatarios);

            // Monta signatarios — cada um com routingOrder = 1 (assinam em paralelo)
            $signers = [];
            foreach ($signatarios as $i => $s) {
                $numeroSignatario = $i + 1; // 1-based, casa com ASSINATURA_N/RUBRICA_N (fallback)

                $papelSignatario = isset($s['papel']) && $s['papel'] !== '' ? VariavelAssinatura::normalizar($s['papel']) : null;
                $tabs = $this->montarTabsSignatario($numeroSignatario, $ancoras, $posicoesManuais, $papelSignatario);

                $signer = [
                    'email' => $s['email'] ?? '',
                    'name' => $s['nome'] ?? '',
                    'recipientId' => (string) $numeroSignatario,
                    'routingOrder' => '1',
                ];
                if ($tabs) {
                    $signer['tabs'] = $tabs;
                }
                $signers[] = $signer;
            }

            // Monta nome do envelope juntando os titulos dos documentos
            $titulos = array_values(array_filter(array_map(
                fn($d) => trim((string) ($d->titulo ?? '')),
                $documentos
            )));
            $nomeEnvelope = !empty($titulos) ? implode(' + ', $titulos) : 'Documento para assinatura';
            if (mb_strlen($nomeEnvelope) > 100) {
                $nomeEnvelope = mb_substr($nomeEnvelope, 0, 97) . '...';
            }

            $payload = [
                'emailSubject' => $opcoes['assunto'] ?? $nomeEnvelope,
                'emailBlurb' => $opcoes['mensagem'] ?? '',
                'documents' => $docs,
                'recipients' => ['signers' => $signers],
                'status' => 'sent',
            ];

            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->post("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}/envelopes", $payload);

            if (!$response->successful()) {
                $body = $response->json();
                $msg = $body['message'] ?? $body['errorCode'] ?? 'Falha ao criar envelope';
                Log::error('DocuSign: erro ao criar envelope', ['response' => $body]);
                return ['sucesso' => false, 'mensagem' => 'DocuSign: ' . $msg];
            }

            $data = $response->json();
            $envelopeId = $data['envelopeId'] ?? null;

            $docInfos = [];
            foreach ($documentos as $i => $doc) {
                $docInfos[] = [
                    'documento_id' => $doc->id,
                    'provider_envelope_id' => $envelopeId,
                    'provider_document_id' => (string) ($i + 1), // documentId no DocuSign
                ];
            }

            return [
                'sucesso' => true,
                'mensagem' => 'Envelope criado e enviado no DocuSign.',
                'envelope_id' => $envelopeId,
                'documentos' => $docInfos,
                'raw' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('DocuSign: excecao ao enviar', ['error' => $e->getMessage()]);
            return ['sucesso' => false, 'mensagem' => 'Erro: ' . $e->getMessage()];
        } finally {
            foreach ($tempPathsParaLimpar as $path) {
                try {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($path);
                } catch (\Throwable $e) {
                    // nao falha o envio por causa de limpeza de temp
                }
            }
        }
    }

    /**
     * Se o documento for .docx e tiver blocos {{se_inicio}}...{{ASSINATURA_N}}/
     * {{RUBRICA_N}}...{{se_fim}} preservados na geracao (a quantidade real de
     * signatarios so e conhecida agora, no envio), resolve esses blocos numa
     * COPIA TEMPORARIA do arquivo — o Documento original salvo nunca e alterado.
     * Retorna o proprio $doc, sem tocar em nada, quando nao ha o que resolver.
     */
    protected function prepararDocumentoParaEnvio(Documento $doc, int $totalSignatarios, array $papeisAtivos, array &$tempPathsParaLimpar): Documento
    {
        if (!$doc->arquivo_path || !str_ends_with(strtolower($doc->arquivo_path), '.docx')) {
            return $doc;
        }

        try {
            $absPath = \Illuminate\Support\Facades\Storage::disk('public')->path($doc->arquivo_path);
            if (!is_file($absPath)) return $doc;

            $zip = new \ZipArchive();
            if ($zip->open($absPath) !== true) return $doc;
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if ($xml === false) return $doc;

            // Checagem rapida por PREFIXO apenas (sem exigir o "_" logo em
            // seguida) -- o autor do modelo pode ter digitado espaco em vez de
            // "_" (ex.: "ASSINATURA _PARTE_2"), e "ASSINATURA_" sumiria dessa
            // pre-checagem, pulando a resolucao de blocos inteira (ver
            // VariavelAssinatura::PADRAO_MARCADOR).
            if (stripos($xml, 'ASSINATURA') === false && stripos($xml, 'RUBRICA') === false) {
                return $doc;
            }

            $xmlResolvido = $this->resolverBlocosAssinatura($xml, $totalSignatarios, $papeisAtivos);
            $xmlResolvido = $this->ocultarMarcadoresAssinatura($xmlResolvido, $totalSignatarios, $papeisAtivos);
            if ($xmlResolvido === $xml) {
                return $doc;
            }

            $tempPath = 'temp/docusign_' . uniqid() . '_' . basename($doc->arquivo_path);
            $tempAbsPath = \Illuminate\Support\Facades\Storage::disk('public')->path($tempPath);
            if (!is_dir(dirname($tempAbsPath))) {
                mkdir(dirname($tempAbsPath), 0755, true);
            }
            copy($absPath, $tempAbsPath);

            $zipTemp = new \ZipArchive();
            if ($zipTemp->open($tempAbsPath) !== true) {
                @unlink($tempAbsPath);
                return $doc;
            }
            $zipTemp->addFromString('word/document.xml', $xmlResolvido);
            $zipTemp->close();

            $tempPathsParaLimpar[] = $tempPath;

            $docTemp = new Documento();
            $docTemp->id = $doc->id;
            $docTemp->empresa_id = $doc->empresa_id;
            $docTemp->titulo = $doc->titulo;
            $docTemp->tipo_arquivo = $doc->tipo_arquivo;
            $docTemp->arquivo_path = $tempPath;
            $docTemp->conteudo_html = null;
            return $docTemp;
        } catch (\Throwable $e) {
            Log::warning('DocuSign: falha ao resolver blocos de assinatura, usando documento original', [
                'doc' => $doc->id,
                'error' => $e->getMessage(),
            ]);
            return $doc;
        }
    }

    /**
     * Resolve, no momento do envio (quando a quantidade real de signatarios ja
     * e conhecida), os blocos {{se_inicio}}...{{se_fim}} que a geracao do
     * documento preservou por serem exclusivamente sobre
     * {{ASSINATURA_N}}/{{RUBRICA_N}} — remove o bloco inteiro se algum numero
     * exceder o total de signatarios enviados, ou so os marcadores caso
     * contrario. Tambem remove marcadores soltos (sem wrap condicional) cujo
     * numero exceda o total de signatarios.
     *
     * O sufixo de {{ASSINATURA_X}}/{{RUBRICA_X}} pode ser um numero sequencial
     * (compatibilidade com templates antigos, ancorado por posicao no envelope)
     * ou um papel de parte ("PARTE_1", "CONJUGE_PARTE_1") -- ancorado por quem
     * a parte É, nao pela posicao em que aparece na lista de signatarios (o
     * que quebrava quando um conjuge era inserido no meio da lista). Um
     * sufixo numerico "ativo" e X <= $totalSignatarios; um sufixo de papel
     * "ativo" e um que esteja em $papeisAtivos.
     */
    protected function resolverBlocosAssinatura(string $xml, int $totalSignatarios, array $papeisAtivos = []): string
    {
        $padraoMarcador = '/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu';

        // $marcadorBruto: grafia ORIGINAL do marcador (pode ter espaco/underscore
        // duplicado, ex.: "ASSINATURA _PARTE_2") -- normaliza so pra decidir se
        // o sufixo esta ativo, sem alterar o texto do documento.
        $sufixoAtivoBase = $this->criarChecagemSufixoAtivo($totalSignatarios, $papeisAtivos);
        $sufixoAtivo = function (string $marcadorBruto) use ($sufixoAtivoBase): bool {
            $partes = VariavelAssinatura::partirMarcador($marcadorBruto);
            return $partes !== null && $sufixoAtivoBase($partes['sufixo']);
        };

        $xml = preg_replace_callback(
            '/\{\{se_inicio\}\}((?:(?!\{\{se_inicio\}\}|\{\{se_fim\}\}).)*)\{\{se_fim\}\}/s',
            function ($m) use ($sufixoAtivo, $padraoMarcador) {
                $bloco = $m[1];
                if (!preg_match_all($padraoMarcador, $bloco, $vars, PREG_SET_ORDER)) {
                    // Nao e um bloco de assinatura -- preserva intacto (via
                    // sentinela, pra sobreviver a limpeza de marcadores abaixo)
                    return str_replace(
                        ['{{se_inicio}}', '{{se_fim}}'],
                        ['{{__preservar_se_inicio__}}', '{{__preservar_se_fim__}}'],
                        $m[0]
                    );
                }
                $semAncoras = preg_replace($padraoMarcador, '', $bloco);
                if (preg_match('/\{\{[^{}]+\}\}/', $semAncoras)) {
                    // Tem outra variavel junto com a ancora -- nao e um bloco
                    // puro de assinatura, preserva intacto do mesmo jeito
                    return str_replace(
                        ['{{se_inicio}}', '{{se_fim}}'],
                        ['{{__preservar_se_inicio__}}', '{{__preservar_se_fim__}}'],
                        $m[0]
                    );
                }
                foreach ($vars as $v) {
                    if (!$sufixoAtivo($v[1])) return '';
                }
                return $bloco;
            },
            $xml
        ) ?? $xml;

        $xml = str_replace(['{{se_inicio}}', '{{se_fim}}'], '', $xml);
        $xml = str_replace(
            ['{{__preservar_se_inicio__}}', '{{__preservar_se_fim__}}'],
            ['{{se_inicio}}', '{{se_fim}}'],
            $xml
        );

        $xml = preg_replace_callback(
            $padraoMarcador,
            fn($m) => $sufixoAtivo($m[1]) ? $m[0] : '',
            $xml
        ) ?? $xml;

        return $xml;
    }

    /**
     * Deixa {{ASSINATURA_N}}/{{RUBRICA_N}} invisiveis (fonte branca e minuscula)
     * na copia enviada ao DocuSign. O marcador precisa continuar existindo no
     * PDF pra o anchorString do DocuSign achar onde posicionar o campo -- mas
     * sem isso, o texto cru ficava visivel por baixo/ao redor da assinatura,
     * "embolado" com o desenho da assinatura. So mexe em runs cujo conteudo
     * INTEIRO seja exclusivamente marcador(es) de assinatura/rubrica (nunca em
     * runs que misturam marcador com texto real), pra nunca esconder conteudo
     * de verdade por engano.
     *
     * So esconde um marcador que esta REALMENTE ancorado (mesmo teste de
     * "sufixo ativo" usado por resolverBlocosAssinatura, reaplicado aqui --
     * um marcador dentro de um bloco {{se_inicio}}...{{se_fim}} misto, por
     * exemplo, sobrevive a resolverBlocosAssinatura sem passar por esse
     * teste). Um marcador detectado mas SEM sufixo ativo fica visivel de
     * proposito -- e a pista de que o modelo pede uma assinatura que o envio
     * atual nao vai conseguir posicionar (ex.: cadastro incompleto), em vez
     * de o campo de assinatura sumir em silencio.
     */
    protected function ocultarMarcadoresAssinatura(string $xml, int $totalSignatarios, array $papeisAtivos): string
    {
        if (stripos($xml, 'ASSINATURA') === false && stripos($xml, 'RUBRICA') === false) {
            return $xml;
        }

        $sufixoAtivo = $this->criarChecagemSufixoAtivo($totalSignatarios, $papeisAtivos);
        $padraoMarcador = '/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu';

        libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        if (!$dom->loadXML($xml)) return $xml;

        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', $ns);

        foreach ($xpath->query('//w:r') as $run) {
            $tNodes = $xpath->query('.//w:t', $run);
            if ($tNodes->length === 0) continue;

            $texto = '';
            foreach ($tNodes as $t) $texto .= $t->textContent;
            $textoTrim = trim($texto);
            if ($textoTrim === '' || !preg_match_all($padraoMarcador, $textoTrim, $marcadores, PREG_SET_ORDER)) {
                continue;
            }

            // O run precisa ser EXCLUSIVAMENTE marcador(es) -- nunca mistura
            // com texto real (mesma garantia de antes, so reescrita pra usar
            // preg_match_all em vez de um preg_match de "tudo repetido").
            $semMarcadores = trim(preg_replace($padraoMarcador, '', $textoTrim) ?? $textoTrim);
            if ($semMarcadores !== '') continue;

            // So esconde se TODOS os marcadores do run estiverem ancorados --
            // um unico marcador sem sufixo ativo (nome/papel que nenhum
            // signatario enviado tem) mantem o run inteiro visivel.
            $todosAncorados = true;
            foreach ($marcadores as $marcador) {
                $partes = VariavelAssinatura::partirMarcador($marcador[1]);
                if ($partes === null || !$sufixoAtivo($partes['sufixo'])) {
                    $todosAncorados = false;
                    break;
                }
            }
            if (!$todosAncorados) continue;

            $rPr = $xpath->query('./w:rPr', $run)->item(0);
            if (!$rPr) {
                $rPr = $dom->createElementNS($ns, 'w:rPr');
                $run->insertBefore($rPr, $run->firstChild);
            }

            foreach (['w:color', 'w:sz', 'w:szCs'] as $tag) {
                $existente = $xpath->query('./' . $tag, $rPr)->item(0);
                if ($existente) $rPr->removeChild($existente);
            }

            $cor = $dom->createElementNS($ns, 'w:color');
            $cor->setAttribute('w:val', 'FFFFFF');
            $rPr->appendChild($cor);

            $sz = $dom->createElementNS($ns, 'w:sz');
            $sz->setAttribute('w:val', '2');
            $rPr->appendChild($sz);

            $szCs = $dom->createElementNS($ns, 'w:szCs');
            $szCs->setAttribute('w:val', '2');
            $rPr->appendChild($szCs);
        }

        return $dom->saveXML() ?: $xml;
    }

    /**
     * Verdadeiro se um SUFIXO (ja normalizado, ex.: "2", "PARTE_2",
     * "CONJUGE_PARTE_2") esta ATIVO nesse envio -- numerico legado ativo e
     * X <= $totalSignatarios; por papel de parte ativo e um papel presente
     * em $papeisAtivos (algum signatario enviado tem esse papel). Fecho
     * compartilhado entre resolverBlocosAssinatura (decide se o marcador
     * sobrevive no texto) e ocultarMarcadoresAssinatura (decide se pode
     * ficar invisivel -- so pode se REALMENTE vai ganhar uma tab; do
     * contrario fica visivel de proposito, como pista pro usuario -- nunca
     * some campo de assinatura em silencio).
     */
    protected function criarChecagemSufixoAtivo(int $totalSignatarios, array $papeisAtivos): \Closure
    {
        return function (string $sufixo) use ($totalSignatarios, $papeisAtivos): bool {
            return ctype_digit($sufixo)
                ? ((int) $sufixo <= $totalSignatarios)
                : in_array($sufixo, $papeisAtivos, true);
        };
    }

    /**
     * Varre os documentos em busca dos marcadores {{ASSINATURA_X}} / {{RUBRICA_X}}
     * que o autor do modelo digitou no .docx (eles sao propositalmente preservados
     * na geracao do documento — ver ContratoController/DocumentoController). Usa
     * isso pra saber pra quais sufixos de signatario existe ancora de assinatura
     * e/ou rubrica em algum dos documentos sendo enviados. O sufixo X pode ser
     * um numero sequencial ("1", "2" -- compatibilidade com templates antigos)
     * ou um papel de parte ("PARTE_1", "CONJUGE_PARTE_1").
     *
     * A grafia BRUTA (texto exato do marcador, chaves e espacos de borda
     * inclusos -- ver VariavelAssinatura::PADRAO_MARCADOR) e guardada POR
     * DOCUMENTO, nao "primeiro que aparecer": um envelope com anexo pode ter
     * o documento principal com "{{ASSINATURA _PARTE_2}}" e o anexo com
     * "{{ASSINATURA_PARTE_2}}" (grafias diferentes pro mesmo sufixo) -- se so
     * uma grafia fosse guardada, o anchorString bateria em apenas um dos
     * dois documentos, e o outro sairia sem campo de assinatura. Ver
     * grafiasBrutasDoSufixo(), que devolve o CONJUNTO de grafias distintas
     * pra um sufixo, usado por montarTabsSignatario() pra gerar uma tab por
     * grafia.
     *
     * @param Documento[] $documentos
     * @return array{
     *     assinatura: string[],
     *     rubrica: string[],
     *     assinatura_bruto: array<int|string, array<string,string>>,
     *     rubrica_bruto: array<int|string, array<string,string>>,
     * }
     */
    protected function obterAncorasAssinatura(array $documentos): array
    {
        $encontrados = ['assinatura' => [], 'rubrica' => [], 'assinatura_bruto' => [], 'rubrica_bruto' => []];
        $padraoMarcador = '/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu';

        foreach ($documentos as $i => $doc) {
            $texto = $this->extrairTextoPlano($doc);
            if ($texto === null) continue;

            if (!preg_match_all($padraoMarcador, $texto, $ocorrencias, PREG_SET_ORDER)) continue;

            // Chave do documento pra guardar a grafia bruta -- o id (estavel
            // mesmo quando $doc e a copia temporaria resolvida, que preserva
            // o id do documento original) com fallback pro indice, caso um
            // documento avulso sem id chegue aqui.
            $docKey = $doc->id ?? $i;

            foreach ($ocorrencias as $m) {
                $marcadorCompleto = $m[0]; // "{{ ASSINATURA_PARTE_2 }}" -- chaves e bordas exatas
                $marcadorBruto = $m[1];    // "ASSINATURA_PARTE_2" (ou com espaco/NBSP interno) -- pra classificar
                $partes = VariavelAssinatura::partirMarcador($marcadorBruto);
                if ($partes === null) continue;

                $encontrados[$partes['tipo']][] = $partes['sufixo'];

                $chaveBruto = "{$partes['tipo']}_bruto";
                $encontrados[$chaveBruto][$docKey][$partes['sufixo']] = $marcadorCompleto;
            }
        }

        $encontrados['assinatura'] = array_values(array_unique($encontrados['assinatura']));
        $encontrados['rubrica'] = array_values(array_unique($encontrados['rubrica']));

        return $encontrados;
    }

    /**
     * Guarda do conjuge (rodada 2 da revisao, residuo de C1/I4): devolve os
     * numeros de TODAS as partes ATIVAS no envio (tem signatario com papel
     * "PARTE_N") cujo(s) documento(s) tem ancora de conjuge pra ela
     * ({{ASSINATURA_CONJUGE_PARTE_N}}/{{RUBRICA_CONJUGE_PARTE_N}}, em
     * QUALQUER documento do envelope) mas NENHUM signatario enviado tem o
     * papel "CONJUGE_PARTE_N" correspondente. Vazio se nao houver nenhuma.
     *
     * NAO mexe na logica de resolverBlocosAssinatura (remover marcador de
     * sufixo inativo continua sendo o recurso legitimo de slot/papel
     * opcional nao usado) -- so bloqueia o envio ANTES disso, quando o slot
     * em questao pertence a uma parte que ESTA sendo usada.
     *
     * @param Documento[] $documentos
     * @param string[] $papeisAtivos ja normalizados (ver enviarParaAssinatura)
     * @return int[] numeros de parte, na ordem em que apareceram em $papeisAtivos
     */
    protected function partesComConjugeFaltante(array $documentos, array $papeisAtivos): array
    {
        $ancoras = $this->obterAncorasAssinatura($documentos);
        $sufixosComAncora = array_merge($ancoras['assinatura'] ?? [], $ancoras['rubrica'] ?? []);

        $faltantes = [];
        foreach ($papeisAtivos as $papel) {
            if (!preg_match('/^PARTE_(\d+)$/', $papel, $m)) continue; // so parte "pura", nao CONJUGE_PARTE_N
            $numeroParte = (int) $m[1];
            $sufixoConjuge = "CONJUGE_PARTE_{$numeroParte}";

            if (!in_array($sufixoConjuge, $sufixosComAncora, true)) continue; // nenhum documento pede o conjuge dela
            if (in_array($sufixoConjuge, $papeisAtivos, true)) continue; // ja tem signatario conjuge

            $faltantes[] = $numeroParte;
        }

        return $faltantes;
    }

    /**
     * Aplica partesComConjugeFaltante() e decide o que fazer com o
     * resultado -- devolve o array de retorno de enviarParaAssinatura()
     * (sucesso=false, erro=conjuge_ausente, parte=N) se o envio deve ser
     * BLOQUEADO, ou null se pode prosseguir. $opcoes['ignorar_conjuge'] ===
     * true confirma o envio mesmo com pendencia -- nesse caso registra uma
     * entrada no historico de CADA documento do envelope, pra cada parte
     * cuja pendencia foi ignorada, em vez de so deixar passar em silencio.
     *
     * @param Documento[] $documentos
     * @param string[] $papeisAtivos
     * @return array{sucesso:bool,erro:string,parte:int,mensagem:string}|null
     */
    protected function aplicarGuardaConjuge(array $documentos, array $papeisAtivos, array $opcoes): ?array
    {
        $partesComConjugeFaltante = $this->partesComConjugeFaltante($documentos, $papeisAtivos);
        if (empty($partesComConjugeFaltante)) {
            return null;
        }

        if (empty($opcoes['ignorar_conjuge'])) {
            $numeroParte = $partesComConjugeFaltante[0];

            return [
                'sucesso' => false,
                'erro' => 'conjuge_ausente',
                'parte' => $numeroParte,
                'mensagem' => "O modelo exige a assinatura do cônjuge da parte {$numeroParte}. Adicione o signatário ou confirme o envio sem ele.",
            ];
        }

        foreach ($documentos as $doc) {
            foreach ($partesComConjugeFaltante as $numeroParte) {
                $doc->registrarHistorico('Envio sem assinatura de cônjuge', "Parte {$numeroParte} — confirmado pelo usuário");
            }
        }

        return null;
    }

    /**
     * Devolve o CONJUNTO de grafias BRUTAS distintas (com chaves e espacos de
     * borda) que um sufixo teve em qualquer um dos documentos escaneados por
     * obterAncorasAssinatura() -- pode ser mais de uma quando o envelope tem
     * anexo(s) com grafia diferente da do documento principal (ver
     * obterAncorasAssinatura()). Vazio se o sufixo nao foi encontrado em
     * nenhum documento.
     */
    protected function grafiasBrutasDoSufixo(array $ancoras, string $tipo, string $sufixo): array
    {
        $grafias = [];
        foreach ($ancoras["{$tipo}_bruto"] ?? [] as $porDocumento) {
            $grafia = $porDocumento[$sufixo] ?? null;
            if ($grafia !== null && !in_array($grafia, $grafias, true)) {
                $grafias[] = $grafia;
            }
        }

        return $grafias;
    }

    /**
     * Extrai o texto plano do arquivo de um documento (hoje so sabe ler .docx,
     * que e o formato usado pela geracao de contratos/documentos do sistema).
     * Retorna null se nao conseguir (arquivo nao existe, nao e docx, etc.) —
     * nesse caso o envio simplesmente segue sem deteccao automatica de ancora.
     */
    protected function extrairTextoPlano(Documento $doc): ?string
    {
        if (!$doc->arquivo_path || !str_ends_with(strtolower($doc->arquivo_path), '.docx')) {
            return null;
        }
        try {
            $absPath = \Illuminate\Support\Facades\Storage::disk('public')->path($doc->arquivo_path);
            if (!is_file($absPath)) return null;

            $zip = new \ZipArchive();
            if ($zip->open($absPath) !== true) return null;
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if ($xml === false) return null;

            return strip_tags($xml);
        } catch (\Throwable $e) {
            Log::warning('DocuSign: falha ao extrair texto pra deteccao de ancora', ['doc' => $doc->id, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Monta as tabs (signHereTabs/initialHereTabs) de UM signatario, priorizando
     * posicao manual (arrastada na tela de envio) quando existir; senao pelo
     * papel da parte ({{ASSINATURA_PARTE_1}}/{{ASSINATURA_CONJUGE_PARTE_1}}),
     * quando o signatario tiver um papel e o marcador existir no documento --
     * essa ancora nao depende de POSICAO na lista de signatarios, ao contrario
     * do numero sequencial, entao nao quebra quando um conjuge e inserido no
     * meio da lista. Sem papel (ou sem marcador pro papel), cai pro numero
     * sequencial ({{ASSINATURA_N}}, compatibilidade com templates antigos). Sem
     * nenhum dos tres, o signatario nao recebe tabs (DocuSign pede pra ele
     * posicionar na hora de assinar).
     */
    protected function montarTabsSignatario(int $numero, array $ancoras, array $posicoesManuais, ?string $papel = null): array
    {
        $tabs = [];

        $mapa = ['assinatura' => 'signHereTabs', 'rubrica' => 'initialHereTabs'];
        foreach ($mapa as $tipo => $chaveTab) {
            $posicaoManual = null;
            foreach ($posicoesManuais as $p) {
                if ((int) ($p['signatarioIndex'] ?? -1) + 1 === $numero && ($p['tipo'] ?? '') === $tipo) {
                    $posicaoManual = $p;
                    break;
                }
            }

            if ($posicaoManual) {
                $tabs[$chaveTab] = [[
                    'documentId' => (string) ($posicaoManual['documentId'] ?? '1'),
                    'pageNumber' => (string) ($posicaoManual['page'] ?? '1'),
                    'xPosition' => (string) round($posicaoManual['xPosition'] ?? 0),
                    'yPosition' => (string) round($posicaoManual['yPosition'] ?? 0),
                ]];
                continue;
            }

            $sufixo = null;
            if ($papel !== null && in_array($papel, $ancoras[$tipo] ?? [], true)) {
                $sufixo = $papel;
            } elseif (in_array((string) $numero, $ancoras[$tipo] ?? [], true)) {
                $sufixo = (string) $numero;
            }

            if ($sufixo !== null) {
                // Usa a(s) grafia(s) ORIGINAL(is) do marcador (preservadas em
                // obterAncorasAssinatura(), com chaves e espacos de borda
                // inclusos) -- o anchorString precisa bater EXATAMENTE com o
                // texto que esta no PDF. Pode haver mais de uma grafia
                // distinta pro mesmo sufixo quando o envelope tem anexo(s)
                // com grafia diferente da do documento principal -- gera uma
                // entrada de tab por grafia (o DocuSign aceita multiplas
                // entradas em signHereTabs/initialHereTabs; cada uma procura
                // seu proprio texto em todos os documentos do envelope). So
                // reconstroi canonicamente como fallback (nao deveria
                // acontecer, ja que $sufixo so vem de dentro de
                // $ancoras[$tipo], preenchido sempre junto com a grafia
                // bruta correspondente).
                $grafias = $this->grafiasBrutasDoSufixo($ancoras, $tipo, $sufixo);
                if (empty($grafias)) {
                    $grafias = [$tipo === 'assinatura' ? "{{ASSINATURA_{$sufixo}}}" : "{{RUBRICA_{$sufixo}}}"];
                }
                $tabs[$chaveTab] = array_map(fn(string $marcadorCompleto) => [
                    'anchorString' => $marcadorCompleto,
                    'anchorUnits' => 'pixels',
                    'anchorXOffset' => '0',
                    'anchorYOffset' => '0',
                ], $grafias);
            }
        }

        return $tabs;
    }

    /**
     * Converte posicoes vindas do positioner visual (em % da pagina, formato
     * {x, y, page, signatarioIndex, tipo, documentId}) pra pontos absolutos
     * (xPosition/yPosition) que a API do DocuSign exige, usando o tamanho
     * real de cada pagina do PDF sendo enviado. Se a posicao ja vier em
     * xPosition/yPosition (uso direto/futuro), passa direto sem converter.
     */
    protected function converterPosicoesPercentuais(array $posicoesManuais, array $docs, array $signatarios): array
    {
        if (empty($posicoesManuais) || empty($docs)) return [];

        $dimensoesCache = [];
        $convertidas = [];

        foreach ($posicoesManuais as $p) {
            if (!isset($p['signatarioIndex'])) continue;

            if (isset($p['xPosition'], $p['yPosition'])) {
                $convertidas[] = $p;
                continue;
            }
            if (!isset($p['x'], $p['y'])) continue;

            $documentId = (string) ($p['documentId'] ?? '1');
            $pagina = max(1, (int) ($p['page'] ?? 1));
            $cacheKey = $documentId . '_' . $pagina;

            if (!isset($dimensoesCache[$cacheKey])) {
                $docEntry = null;
                foreach ($docs as $d) {
                    if ($d['documentId'] === $documentId) { $docEntry = $d; break; }
                }
                $docEntry = $docEntry ?? $docs[0];
                $bytesPdf = base64_decode($docEntry['documentBase64']);
                $dimensoesCache[$cacheKey] = $this->obterDimensoesPagina($bytesPdf, $pagina);
            }
            $dim = $dimensoesCache[$cacheKey];

            $convertidas[] = [
                'signatarioIndex' => $p['signatarioIndex'],
                'tipo' => $p['tipo'] ?? 'assinatura',
                'documentId' => $documentId,
                'page' => $pagina,
                'xPosition' => round(((float) $p['x'] / 100) * $dim['width']),
                'yPosition' => round(((float) $p['y'] / 100) * $dim['height']),
            ];
        }

        return $convertidas;
    }

    /**
     * Le a largura/altura reais (em pontos) da pagina de um PDF direto dos
     * bytes, via regex no /MediaBox — mais robusto que abrir com FPDI, que
     * falha em PDFs com xref comprimido (comum em conversoes LibreOffice).
     * O MediaBox fica em texto plano no PDF mesmo quando o resto esta
     * comprimido, entao isso funciona sem depender de biblioteca de PDF.
     */
    protected function obterDimensoesPagina(string $pdfBytes, int $pagina): array
    {
        $default = ['width' => 595.28, 'height' => 841.89]; // A4 em pontos, fallback

        if (!preg_match_all('/\/MediaBox\s*\[\s*([\d.\-]+)\s+([\d.\-]+)\s+([\d.\-]+)\s+([\d.\-]+)\s*\]/', $pdfBytes, $m, PREG_SET_ORDER)) {
            return $default;
        }

        $idx = max(0, $pagina - 1);
        $match = $m[$idx] ?? $m[0];
        $largura = (float) $match[3] - (float) $match[1];
        $altura = (float) $match[4] - (float) $match[2];

        return ($largura > 0 && $altura > 0) ? ['width' => $largura, 'height' => $altura] : $default;
    }

    /**
     * Status do envelope (sent, completed, declined, voided...).
     */
    public function consultarStatus(string $envelopeId): ?array
    {
        $token = $this->getAccessToken();
        if (!$token) return null;
        try {
            // include=recipients traz a lista de signatarios + status individual de cada um
            $response = Http::withToken($token)
                ->acceptJson()
                ->get("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}/envelopes/{$envelopeId}", [
                    'include' => 'recipients',
                ]);
            return $response->successful() ? $response->json() : null;
        } catch (\Throwable $e) {
            Log::error('DocuSign: erro ao consultar status', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Baixa o documento assinado (combined ou por documentId). Retorna bytes ou null.
     */
    public function downloadDocumentoAssinado(string $envelopeId, string $documentId = 'combined'): ?string
    {
        $token = $this->getAccessToken();
        if (!$token) return null;
        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->get("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}/envelopes/{$envelopeId}/documents/{$documentId}");
            return $response->successful() ? $response->body() : null;
        } catch (\Throwable $e) {
            Log::error('DocuSign: erro ao baixar assinado', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * "Voids" (cancela) um envelope.
     */
    public function cancelarEnvelope(string $envelopeId, string $motivo = 'Cancelado pelo emissor'): bool
    {
        $token = $this->getAccessToken();
        if (!$token) return false;
        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->put("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}/envelopes/{$envelopeId}", [
                    'status' => 'voided',
                    'voidedReason' => $motivo,
                ]);
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('DocuSign: erro ao cancelar', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Reenvia o convite de assinatura para todos os signatarios pendentes.
     * Usa POST /envelopes/{id}/notification + flag de reSendEnvelope na URL.
     */
    public function notificarSignatarios(string $envelopeId): bool
    {
        $token = $this->getAccessToken();
        if (!$token) return false;
        try {
            // Obter recipientes pendentes
            $resp = Http::withToken($token)
                ->acceptJson()
                ->get("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}/envelopes/{$envelopeId}/recipients");
            if (!$resp->successful()) return false;

            $data = $resp->json();
            $signers = $data['signers'] ?? [];
            $pendentes = array_filter($signers, fn($s) => ($s['status'] ?? '') !== 'completed');

            if (empty($pendentes)) return true; // todos ja assinaram

            // Re-send via PUT recipients?resend_envelope=true
            $resp2 = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->put("{$this->obterApiBase()}/v2.1/accounts/{$this->accountId}/envelopes/{$envelopeId}/recipients?resend_envelope=true", [
                    'signers' => array_values($pendentes),
                ]);
            return $resp2->successful();
        } catch (\Throwable $e) {
            Log::error('DocuSign: erro ao reenviar notificacao', ['error' => $e->getMessage()]);
            return false;
        }
    }

    protected function lerPdfDocumento(Documento $doc): ?string
    {
        if (!$doc->arquivo_path) return null;
        try {
            return \Illuminate\Support\Facades\Storage::disk('public')->get($doc->arquivo_path);
        } catch (\Throwable $e) {
            Log::error('DocuSign: erro ao ler PDF', ['doc' => $doc->id, 'error' => $e->getMessage()]);
            return null;
        }
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
