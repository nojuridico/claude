<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\EmpresaGreenSignConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Integracao GreenSign GreenMail — envio avulso de documento por e-mail com prova
 * de envio/recebimento/visualizacao (AR digital). Credencial por cliente (CNPJ),
 * liberada pela GreenSign e cadastrada pelo Admin em nome da empresa.
 */
class GreenSignService
{
    protected EmpresaGreenSignConfig $config;
    protected string $baseUrl;

    public function __construct(EmpresaGreenSignConfig $config)
    {
        $this->config = $config;
        $this->baseUrl = $config->getApiBaseUrl();
    }

    public static function forEmpresa(int $empresaId): ?self
    {
        $config = EmpresaGreenSignConfig::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->first();

        if (!$config || !$config->isConfigurado()) {
            return null;
        }

        return new self($config);
    }

    protected function getAccessToken(): ?string
    {
        $cacheKey = 'greensign_token_empresa_' . $this->config->empresa_id;
        $cached = Cache::get($cacheKey);
        if ($cached) {
            return $cached;
        }

        $clientId = $this->config->getDecryptedClientId();
        $clientSecret = $this->config->getDecryptedClientSecret();

        if (!$clientId || !$clientSecret) {
            return null;
        }

        try {
            $response = Http::timeout(30)
                ->acceptJson()
                ->withOptions(['version' => 1.1])
                ->post("{$this->baseUrl}/api/OAuth2/GreenMailV6/Token", [
                    'clientId' => $clientId,
                    'clientSecret' => $clientSecret,
                ]);

            if (!$response->successful()) {
                Log::error('GreenSign: falha ao obter token', [
                    'empresa_id' => $this->config->empresa_id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                return null;
            }

            $body = $response->json();
            $token = $body['token'] ?? $body['access_token'] ?? null;

            if (!$token) {
                $raw = trim($response->body());
                if ($raw !== '' && str_contains($raw, '.')) {
                    $token = $raw;
                } elseif (is_array($body)) {
                    foreach ($body as $value) {
                        if (is_string($value) && str_contains($value, '.')) {
                            $token = $value;
                            break;
                        }
                    }
                }
            }

            if ($token) {
                Cache::put($cacheKey, $token, now()->addMinutes(100));
            }

            return $token;
        } catch (\Throwable $e) {
            Log::error('GreenSign: excecao no getAccessToken', [
                'empresa_id' => $this->config->empresa_id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function testarConexao(): array
    {
        $token = $this->getAccessToken();
        if ($token) {
            return ['sucesso' => true, 'mensagem' => 'Conexao com GreenSign estabelecida.'];
        }
        return ['sucesso' => false, 'mensagem' => 'Falha ao autenticar. Verifique Client ID, Client Secret e ambiente.'];
    }

    /**
     * Requisicoes autenticadas na GreenSign usam Authorization: Bearer <token>
     * (confirmado na collection oficial: auth type "bearer", sem header customizado).
     *
     * Forca HTTP/1.1: o servidor da GreenSign (IIS) derruba a conexao de forma
     * instavel (NGHTTP2_PROTOCOL_ERROR) em requisicoes HTTP/2 com corpo maior
     * (POST com anexo em base64) — confirmado via curl -v --http1.1.
     */
    protected function httpAutenticado(string $token, int $timeout = 30)
    {
        return Http::timeout($timeout)
            ->acceptJson()
            ->withOptions(['version' => 1.1])
            ->withToken($token);
    }

    /**
     * Envia um documento (e anexos extras opcionais) por e-mail a um ou mais destinatarios,
     * com prova de envio/recebimento/visualizacao via GreenSign.
     *
     * @param array<int, array{nome?:string,email:string}> $destinatarios
     * @param Documento[] $documentosExtras Documentos adicionais anexados ao mesmo e-mail
     * @param array{assunto?:string,corpo?:string,prazo_retorno?:string} $opcoes
     */
    public function enviarDocumentoPorEmail(Documento $documento, array $destinatarios, array $documentosExtras = [], array $opcoes = []): array
    {
        $destinatarios = array_values(array_filter(array_map(function ($d) {
            $email = trim($d['email'] ?? '');
            if (!$email) {
                return null;
            }
            return ['nome' => trim($d['nome'] ?? '') ?: $email, 'email' => $email];
        }, $destinatarios)));

        if (empty($destinatarios)) {
            return ['sucesso' => false, 'mensagem' => 'Informe ao menos um destinatario com e-mail.'];
        }

        $token = $this->getAccessToken();
        if (!$token) {
            return ['sucesso' => false, 'mensagem' => 'Nao foi possivel autenticar na GreenSign.'];
        }

        $pdfResolver = new DocumentoPdfService();
        $pdfBytes = $pdfResolver->obterPdfBytes($documento);
        if (!$pdfBytes) {
            return [
                'sucesso' => false,
                'mensagem' => "O documento '{$documento->titulo}' nao pode ser convertido em PDF. " . $pdfResolver->dicaErroConversao($documento),
            ];
        }

        $nomeArquivo = Str::slug(pathinfo($documento->titulo, PATHINFO_FILENAME) ?: 'documento') . '.pdf';
        $anexos = [[
            'nome' => $nomeArquivo,
            'conteudo' => base64_encode($pdfBytes),
        ]];

        $anexosExtraInfo = [];
        foreach ($documentosExtras as $docExtra) {
            $bytesExtra = $pdfResolver->obterPdfBytes($docExtra);
            if (!$bytesExtra) {
                continue;
            }
            $nomeExtra = Str::slug(pathinfo($docExtra->titulo, PATHINFO_FILENAME) ?: 'anexo') . '.pdf';
            $anexos[] = [
                'nome' => $nomeExtra,
                'conteudo' => base64_encode($bytesExtra),
            ];
            $anexosExtraInfo[] = ['id' => $docExtra->id, 'titulo' => $docExtra->titulo];
        }

        $identificador = (string) Str::uuid();
        $idNumerico = (string) (int) (microtime(true) * 1000);
        $assunto = $opcoes['assunto'] ?? ($documento->titulo . ' — ' . $identificador);
        $nomeRemetente = $this->config->nome_remetente ?: ($documento->empresa?->nome ?? 'No Juridico');
        $emailRemetente = $this->config->email_remetente;
        $userId = $this->config->user_id;

        $corpo = !empty($opcoes['corpo']) ? $opcoes['corpo'] : "Segue em anexo o documento \"{$documento->titulo}\" para sua ciencia.";

        // Confirmado com teste real: "parametros" vazio + 1 unico valor com a
        // mensagem inteira funciona e nao duplica nada no corpo do e-mail.
        $valoresCorpo = [$corpo];

        $payload = [
            'id' => $idNumerico,
            'IdentificadorCliente' => $identificador,
            'nomeRemetente' => $nomeRemetente,
            'emailRemetente' => $emailRemetente,
            'template' => [
                'tipo' => 'arquivo',
                'valor' => 'arquivo',
            ],
            'assunto' => $assunto,
            // O anexo vai dentro de cada destinatario (nao no nivel raiz) —
            // formato confirmado com a GreenSign.
            'anexos' => [],
            'parametroChave' => 'CORPO_EMAIL',
            'parametros' => [],
            'destinatarios' => array_map(fn ($d) => [
                'email' => $d['email'],
                'sms' => '',
                'whatsApp' => '',
                // A GreenSign nao processa o envio (volta "sucesso" com corpo
                // "null", sem realmente enviar) se algum valor vier vazio —
                // confirmado comparando um envio real (falhou) com testes
                // manuais (funcionaram, todos os valores preenchidos).
                'valores' => $valoresCorpo,
                'anexos' => $anexos,
            ], $destinatarios),
        ];

        $conteudoEsperadoLen = strlen($anexos[0]['conteudo']);

        try {
            $response = $this->httpAutenticado($token, 120)
                ->post("{$this->baseUrl}/api/OAuth2/GreenMailV6?userId={$userId}", $payload);

            // Pega o corpo EXATO que o Guzzle realmente colocou na requisicao
            // (nao uma re-serializacao nossa) e compara o tamanho do campo
            // "conteudo" que realmente saiu na rede com o que geramos, pra
            // descartar truncamento em algum ponto do meio do caminho.
            $corpoReal = (string) $response->transferStats?->getRequest()?->getBody();
            preg_match('/"conteudo":"([^"]*)"/', $corpoReal, $m);
            $conteudoRealLen = isset($m[1]) ? strlen($m[1]) : null;
            $corpoRealRedigido = preg_replace('/"conteudo":"[^"]{50,}"/', '"conteudo":"[REDIGIDO]"', $corpoReal);

            $respostaBruta = $response->json() ?? ['raw' => $response->body()];

            Log::info('GreenSign: resposta do envio V6', [
                'documento_id' => $documento->id,
                'status' => $response->status(),
                'body_raw' => $response->body(),
                'conteudo_esperado_len' => $conteudoEsperadoLen,
                'conteudo_real_na_rede_len' => $conteudoRealLen,
                'truncado' => $conteudoRealLen !== $conteudoEsperadoLen ? 'SIM' : 'nao',
                'request_body_tamanho_total' => strlen($corpoReal),
                'request_body_real' => $corpoRealRedigido,
            ]);

            if (!$response->successful()) {
                $msg = $respostaBruta['message'] ?? $respostaBruta['mensagem'] ?? $respostaBruta['error'] ?? 'Falha no envio do e-mail.';
                Log::error('GreenSign: falha no envio V6', [
                    'documento_id' => $documento->id,
                    'status' => $response->status(),
                    'body' => $respostaBruta,
                ]);
                return ['sucesso' => false, 'mensagem' => is_string($msg) ? $msg : 'Falha no envio do e-mail.'];
            }

            $envio = DocumentoArDigitalEnvio::create([
                'documento_id' => $documento->id,
                'empresa_id' => $documento->empresa_id,
                'identificador_cliente' => $identificador,
                'assunto' => $assunto,
                'corpo' => $corpo,
                'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
                'enviado_em' => now(),
                'destinatarios' => array_map(fn ($d) => [
                    'nome' => $d['nome'],
                    'email' => $d['email'],
                    'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
                    'entregue_em' => null,
                    'visualizado_em' => null,
                    'laudo_url' => null,
                ], $destinatarios),
                'anexos_extra' => $anexosExtraInfo,
                'prazo_retorno' => $opcoes['prazo_retorno'] ?? null,
                'resposta_bruta' => $respostaBruta,
            ]);

            return [
                'sucesso' => true,
                'mensagem' => 'E-mail enviado com sucesso.',
                'envio_id' => $envio->id,
                'identificador_cliente' => $identificador,
                'envio' => $this->formatarEnvio($envio),
            ];
        } catch (\Throwable $e) {
            Log::error('GreenSign: excecao no envio', [
                'documento_id' => $documento->id,
                'error' => $e->getMessage(),
            ]);
            return ['sucesso' => false, 'mensagem' => 'Erro de conexao: ' . $e->getMessage()];
        }
    }

    public function consultarStatusDestinatario(DocumentoArDigitalEnvio $envio, string $emailDestinatario): array
    {
        $token = $this->getAccessToken();
        if (!$token) {
            return ['sucesso' => false, 'mensagem' => 'Nao foi possivel autenticar na GreenSign.'];
        }

        try {
            $response = $this->httpAutenticado($token, 30)
                ->get("{$this->baseUrl}/api/OAuth2/GreenMailV7", [
                    'userId' => $this->config->user_id,
                    'emailRemetente' => $this->config->email_remetente,
                    'Destinatario' => $emailDestinatario,
                    'IdentificadorCliente' => $envio->identificador_cliente,
                ]);

            $body = $response->json() ?? ['raw' => $response->body()];

            if (!$response->successful()) {
                return [
                    'sucesso' => false,
                    'mensagem' => $body['message'] ?? $body['mensagem'] ?? 'Falha ao consultar status.',
                    'resposta' => $body,
                ];
            }

            $statusMapeado = $this->mapearStatusV7($body);

            return [
                'sucesso' => true,
                'status' => $statusMapeado['status'],
                'entregue_em' => $statusMapeado['entregue_em'],
                'visualizado_em' => $statusMapeado['visualizado_em'],
                'laudo_url' => $statusMapeado['laudo_url'],
                'laudo_base64' => $statusMapeado['laudo_base64'],
                'laudo_nome_arquivo' => $statusMapeado['laudo_nome_arquivo'],
                'resposta' => $body,
            ];
        } catch (\Throwable $e) {
            return ['sucesso' => false, 'mensagem' => 'Erro de conexao: ' . $e->getMessage()];
        }
    }

    /**
     * Salva localmente (uma unica vez) o PDF do laudo que a GreenSign devolve
     * embutido em base64 na propria consulta de status -- confirmado com
     * teste real que NAO existe uma URL separada pra baixar depois; o
     * conteudo inteiro so vem nessa resposta.
     */
    private function salvarLaudoLocal(DocumentoArDigitalEnvio $envio, string $email, string $base64): ?string
    {
        $conteudo = base64_decode($base64, true);
        if ($conteudo === false || $conteudo === '') {
            Log::error('GreenSign: base64 do laudo invalido', ['envio_id' => $envio->id, 'email' => $email]);
            return null;
        }

        $caminho = 'greensign-laudos/' . $envio->id . '/' . Str::slug($email) . '.pdf';

        try {
            Storage::disk('public')->put($caminho, $conteudo);
        } catch (\Throwable $e) {
            Log::error('GreenSign: falha ao salvar laudo localmente', [
                'envio_id' => $envio->id,
                'email' => $email,
                'caminho' => $caminho,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        return $caminho;
    }

    /**
     * Devolve o CONTEUDO do laudo (bytes do PDF) ja salvo localmente pelo
     * `salvarLaudoLocal` -- a GreenSign nao devolve um link pra baixar depois,
     * o PDF inteiro (em base64) so vem junto da consulta de status, entao
     * salvamos uma vez e servimos daqui pra frente.
     */
    public function baixarConteudoLaudo(string $caminhoLocal): ?array
    {
        if (!Storage::disk('public')->exists($caminhoLocal)) {
            Log::error('GreenSign: arquivo do laudo nao encontrado localmente', ['caminho' => $caminhoLocal]);
            return null;
        }

        return [
            'conteudo' => Storage::disk('public')->get($caminhoLocal),
            'content_type' => 'application/pdf',
        ];
    }

    public function sincronizarEnvio(DocumentoArDigitalEnvio $envio): array
    {
        $atualizados = 0;

        // Copia a lista antes do loop -- aplicarResultadoDestinatario ja
        // salva o $envio a cada destinatario, entao iterar sobre a lista
        // "viva" do model correria o risco de reler um array que a propria
        // chamada anterior acabou de reescrever no meio da iteracao.
        $emailsAConsultar = array_values(array_filter(array_map(
            fn ($d) => $d['email'] ?? null,
            $envio->destinatarios ?? []
        )));

        foreach ($emailsAConsultar as $email) {
            $destAtual = collect($envio->destinatarios ?? [])->firstWhere('email', $email);

            // "visualizado" sozinho nao basta pra parar de consultar: a
            // GreenSign as vezes so libera o laudo um tempo DEPOIS da
            // abertura, entao um destinatario ja visualizado mas ainda sem
            // laudo continua sendo consultado a cada hora ate o laudo
            // aparecer -- e so entao esse destinatario para de ser
            // consultado. Antes disso a sincronizacao horaria desistia na
            // hora que ficava "visualizado" e o laudo so vinha pelo "baixar
            // laudo" manual.
            $jaTemLaudo = !empty($destAtual['laudo_url'] ?? null);
            if (($destAtual['status'] ?? '') === DocumentoArDigitalEnvio::STATUS_VISUALIZADO && $jaTemLaudo) {
                continue;
            }

            $resultado = $this->consultarStatusDestinatario($envio, $email);
            if (!($resultado['sucesso'] ?? false)) {
                continue;
            }

            $this->aplicarResultadoDestinatario($envio, $email, $resultado);
            $atualizados++;
        }

        return [
            'sucesso' => true,
            'atualizados' => $atualizados,
            'envio' => $this->formatarEnvio($envio->fresh()),
        ];
    }

    /**
     * Grava o resultado de UMA consulta de status (de sincronizarEnvio em
     * lote ou da consulta avulsa do "baixar laudo") no destinatario
     * correspondente, salva e recalcula o status geral do envio -- unico
     * ponto de escrita, pra esses dois fluxos nunca ficarem inconsistentes
     * entre si. sincronizarEnvio (cron horario) continua consultando um
     * destinatario "visualizado" enquanto o laudo dele nao chegar, entao o
     * laudo tende a aparecer sozinho pela sincronizacao automatica -- "baixar
     * laudo" fica so pra quem nao quer esperar a proxima rodada do cron.
     *
     * SO escreve no envio. Quem transforma isso em notificacao extrajudicial,
     * evento de trilha e aviso no sino e o
     * NotificacaoExtrajudicialSyncService, chamado pelas TRES portas depois
     * que o envio ja esta persistido (cron, "Atualizar status", "Baixar
     * laudo"). A deteccao de transicao mora la, comparando o estado gravado
     * da notificacao com o envio -- por isso ela sobrevive a um reinicio no
     * meio do caminho, e nao depende de o processo que escreveu o envio ser
     * o mesmo que avisa.
     */
    public function aplicarResultadoDestinatario(DocumentoArDigitalEnvio $envio, string $email, array $resultado): void
    {
        $dests = $envio->destinatarios ?? [];
        foreach ($dests as $idx => $dest) {
            if (($dest['email'] ?? null) !== $email) {
                continue;
            }

            if (!empty($resultado['status'])) {
                $dests[$idx]['status'] = $resultado['status'];
            }
            if (!empty($resultado['entregue_em'])) {
                $dests[$idx]['entregue_em'] = $resultado['entregue_em'];
            }
            if (!empty($resultado['visualizado_em'])) {
                $dests[$idx]['visualizado_em'] = $resultado['visualizado_em'];
            }
            if (!empty($resultado['laudo_url'])) {
                $dests[$idx]['laudo_url'] = $resultado['laudo_url'];
            } elseif (!empty($resultado['laudo_base64']) && empty($dests[$idx]['laudo_url'])) {
                // A GreenSign nao devolve uma URL pro laudo -- devolve o PDF
                // inteiro em base64 dentro da propria consulta de status.
                // Salvamos localmente uma vez e guardamos o CAMINHO no mesmo
                // campo `laudo_url` (mantido pelo nome so pra nao mexer em
                // todo mundo que ja checa a existencia dele).
                $caminho = $this->salvarLaudoLocal($envio, $email, $resultado['laudo_base64']);
                if ($caminho) {
                    $dests[$idx]['laudo_url'] = $caminho;
                    $dests[$idx]['laudo_nome_arquivo'] = $resultado['laudo_nome_arquivo'] ?? null;
                }
            }

            $envio->destinatarios = $dests;
            $envio->save();
            $envio->recalcularStatusGeral();

            return;
        }
    }

    /**
     * Mapeia resposta V7 para status interno (flexivel ate documentacao oficial).
     */
    protected function mapearStatusV7(array $body): array
    {
        $destinatario = $body['destinatarios'][0]['destinatario'] ?? [];

        $entregueEm = $this->converterDataGreenSign($destinatario['entregue'] ?? null);
        $visualizadoEm = $this->converterDataGreenSign($destinatario['lido'] ?? null);
        $laudo = $destinatario['laudo'] ?? null;

        // Confirmado com teste real: a GreenSign nao devolve uma URL pro
        // laudo -- devolve o PDF inteiro embutido em base64 (junto com o nome
        // do arquivo) direto nesta mesma consulta de status. Mantemos o
        // fallback pra string simples (uma URL de verdade) caso a API mude.
        $laudoUrl = null;
        $laudoBase64 = null;
        $laudoNomeArquivo = null;
        if (is_array($laudo)) {
            $laudoBase64 = $laudo['base64'] ?? null;
            $laudoNomeArquivo = $laudo['nome'] ?? null;
        } elseif (is_string($laudo) && $laudo !== '') {
            $laudoUrl = $laudo;
        }

        $status = DocumentoArDigitalEnvio::STATUS_ENVIADO;
        if (!empty($destinatario['erro'])) {
            $status = DocumentoArDigitalEnvio::STATUS_ERRO;
        } elseif ($visualizadoEm) {
            $status = DocumentoArDigitalEnvio::STATUS_VISUALIZADO;
        } elseif ($entregueEm) {
            $status = DocumentoArDigitalEnvio::STATUS_ENTREGUE;
        }

        return [
            'status' => $status,
            'entregue_em' => $entregueEm,
            'visualizado_em' => $visualizadoEm,
            'laudo_url' => $laudoUrl,
            'laudo_base64' => is_string($laudoBase64) ? $laudoBase64 : null,
            'laudo_nome_arquivo' => is_string($laudoNomeArquivo) ? $laudoNomeArquivo : null,
        ];
    }

    /**
     * A GreenSign devolve datas no formato brasileiro "d/m/Y H:i:s" (confirmado
     * em teste real na V7) — convertemos pra ISO 8601 pra o frontend conseguir
     * usar new Date() sem risco de inverter dia/mes.
     */
    private function converterDataGreenSign(mixed $valor): ?string
    {
        if (!is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return \Carbon\Carbon::createFromFormat('d/m/Y H:i:s', trim($valor))->toIso8601String();
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function formatarEnvio(DocumentoArDigitalEnvio $envio): array
    {
        return [
            'id' => $envio->id,
            'identificador_cliente' => $envio->identificador_cliente,
            'assunto' => $envio->assunto,
            'corpo' => $envio->corpo,
            'status' => $envio->status,
            'enviado_em' => $envio->enviado_em?->toIso8601String(),
            'destinatarios' => $envio->destinatarios ?? [],
            'anexos_extra' => $envio->anexos_extra ?? [],
            'prazo_retorno' => $envio->prazo_retorno?->toDateString(),
            'prazo_vencido' => $envio->estaComPrazoVencido(),
            'erro_mensagem' => $envio->erro_mensagem,
        ];
    }
}
