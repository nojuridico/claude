<?php

namespace App\Services;

use App\Models\ConfiguracaoSaas;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MercadoPagoService
{
    private string $accessToken;
    private string $baseUrl;

    public function __construct()
    {
        $config = ConfiguracaoSaas::getConfig();
        $this->accessToken = $config->mp_access_token ?? '';
        $this->baseUrl = $config->mp_sandbox
            ? 'https://api.mercadopago.com'
            : 'https://api.mercadopago.com';
    }

    /**
     * Cria uma preferência de pagamento (Checkout Pro - cartão de crédito)
     */
    public function criarPreferencia(array $dados): array
    {
        $notificationUrl = $this->resolverNotificationUrl($dados['webhook_url'] ?? null);

        $payload = [
            'items' => [
                [
                    'title' => $dados['titulo'],
                    'quantity' => 1,
                    'unit_price' => (float) $dados['valor'],
                    'currency_id' => 'BRL',
                    'description' => $dados['descricao'] ?? '',
                ],
            ],
            'payer' => [
                'email' => $dados['email'],
                'first_name' => $dados['nome'] ?? '',
            ],
            'back_urls' => [
                'success' => $dados['url_sucesso'] ?? config('app.frontend_url', 'http://localhost:3000') . '/checkout/sucesso',
                'failure' => $dados['url_falha'] ?? config('app.frontend_url', 'http://localhost:3000') . '/checkout/falha',
                'pending' => $dados['url_pendente'] ?? config('app.frontend_url', 'http://localhost:3000') . '/checkout/pendente',
            ],
            'auto_return' => 'approved',
            'external_reference' => $dados['referencia_externa'] ?? '',
        ];

        if ($notificationUrl) {
            $payload['notification_url'] = $notificationUrl;
        }

        if (!empty($dados['cpf'])) {
            $payload['payer']['identification'] = [
                'type' => 'CPF',
                'number' => preg_replace('/\D/', '', $dados['cpf']),
            ];
        } elseif (!empty($dados['cnpj'])) {
            $payload['payer']['identification'] = [
                'type' => 'CNPJ',
                'number' => preg_replace('/\D/', '', $dados['cnpj']),
            ];
        }

        $response = Http::withToken($this->accessToken)
            ->withoutVerifying()
            ->post("{$this->baseUrl}/checkout/preferences", $payload);

        if ($response->failed()) {
            Log::error('MercadoPago - Erro ao criar preferência', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            throw new \Exception('Erro ao criar pagamento: ' . ($response->json('message') ?? 'Erro desconhecido'));
        }

        return $response->json();
    }

    /**
     * Cria um pagamento PIX
     */
    public function criarPagamentoPix(array $dados): array
    {
        $notificationUrl = $this->resolverNotificationUrl($dados['webhook_url'] ?? null);

        $payload = [
            'transaction_amount' => (float) $dados['valor'],
            'description' => $dados['descricao'] ?? $dados['titulo'],
            'payment_method_id' => 'pix',
            'payer' => [
                'email' => $dados['email'],
                'first_name' => $dados['nome'] ?? '',
            ],
            'external_reference' => $dados['referencia_externa'] ?? '',
        ];

        if ($notificationUrl) {
            $payload['notification_url'] = $notificationUrl;
        }

        if (!empty($dados['cpf'])) {
            $payload['payer']['identification'] = [
                'type' => 'CPF',
                'number' => preg_replace('/\D/', '', $dados['cpf']),
            ];
        } elseif (!empty($dados['cnpj'])) {
            $payload['payer']['identification'] = [
                'type' => 'CNPJ',
                'number' => preg_replace('/\D/', '', $dados['cnpj']),
            ];
        }

        $response = null;
        $maxTentativas = 3;

        for ($tentativa = 1; $tentativa <= $maxTentativas; $tentativa++) {
            $response = Http::withToken($this->accessToken)
                ->withoutVerifying()
                ->withHeaders(['X-Idempotency-Key' => uniqid('pix_', true)])
                ->post("{$this->baseUrl}/v1/payments", $payload);

            if ($response->successful()) {
                break;
            }

            $erroInterno = $response->status() >= 500
                || str_contains(strtolower((string) $response->json('message')), 'internal_error');

            if (!$erroInterno || $tentativa === $maxTentativas) {
                break;
            }
        }

        if ($response->failed()) {
            Log::error('MercadoPago - Erro ao criar pagamento PIX', [
                'status' => $response->status(),
                'body'   => $response->json(),
            ]);

            throw new \Exception('Erro ao criar pagamento PIX: ' . $this->traduzirErroMp($response->json()));
        }

        return $response->json();
    }

    /**
     * Cria um pagamento direto com cartão de crédito (Checkout Transparente)
     */
    public function criarPagamentoCartao(array $dados): array
    {
        $notificationUrl = $this->resolverNotificationUrl($dados['webhook_url'] ?? null);

        $payload = [
            'transaction_amount' => (float) $dados['valor'],
            'token' => $dados['token'],
            'description' => $dados['descricao'] ?? $dados['titulo'],
            'installments' => (int) ($dados['parcelas'] ?? 1),
            'payment_method_id' => $dados['payment_method_id'] ?? '',
            'issuer_id' => $dados['issuer_id'] ?? null,
            'payer' => [
                'email' => $dados['email'],
                'first_name' => $dados['nome'] ?? '',
            ],
            'external_reference' => $dados['referencia_externa'] ?? '',
        ];

        if ($notificationUrl) {
            $payload['notification_url'] = $notificationUrl;
        }

        if (!empty($dados['cpf'])) {
            $payload['payer']['identification'] = [
                'type' => 'CPF',
                'number' => preg_replace('/\D/', '', $dados['cpf']),
            ];
        } elseif (!empty($dados['cnpj'])) {
            $payload['payer']['identification'] = [
                'type' => 'CNPJ',
                'number' => preg_replace('/\D/', '', $dados['cnpj']),
            ];
        }

        $response = null;
        $maxTentativas = 3;

        for ($tentativa = 1; $tentativa <= $maxTentativas; $tentativa++) {
            $response = Http::withToken($this->accessToken)
                ->withoutVerifying()
                ->withHeaders(['X-Idempotency-Key' => uniqid('card_', true)])
                ->post("{$this->baseUrl}/v1/payments", $payload);

            if ($response->successful()) {
                break;
            }

            $erroInterno = $response->status() >= 500
                || str_contains(strtolower((string) $response->json('message')), 'internal_error');

            if (!$erroInterno || $tentativa === $maxTentativas) {
                break;
            }
        }

        if ($response->failed()) {
            Log::error('MercadoPago - Erro ao criar pagamento cartão', [
                'status' => $response->status(),
                'body'   => $response->json(),
            ]);

            throw new \Exception('Erro ao processar pagamento: ' . $this->traduzirErroMp($response->json()));
        }

        return $response->json();
    }

    /**
     * Traduz mensagens de erro da API do Mercado Pago para português.
     */
    private function traduzirErroMp(?array $body): string
    {
        if (!$body) return 'Erro desconhecido. Tente novamente.';

        // Verificar causes primeiro (mais específico)
        $causes = $body['cause'] ?? [];
        foreach ($causes as $cause) {
            $code = (string) ($cause['code'] ?? '');
            $desc = strtolower((string) ($cause['description'] ?? ''));

            if (in_array($code, ['1005', '3003']) || str_contains($desc, 'identification')) {
                return 'CPF/CNPJ inválido. Verifique o documento do pagador e tente novamente.';
            }
            if ($code === '1000' || str_contains($desc, 'email')) {
                return 'E-mail do pagador inválido.';
            }
            if ($code === '2002') {
                return 'Cartão não autorizado. Entre em contato com seu banco.';
            }
            if (str_contains($desc, 'invalid parameter')) {
                $param = preg_match("/'([^']+)'/", $desc, $m) ? $m[1] : 'parâmetro';
                return "Parâmetro inválido: {$param}. Verifique os dados e tente novamente.";
            }
        }

        // Verificar status_detail (rejeição de cartão)
        $statusDetail = $body['status_detail'] ?? '';
        $detailMap = [
            'cc_rejected_bad_filled_card_number' => 'Número do cartão inválido.',
            'cc_rejected_bad_filled_date'         => 'Data de validade do cartão inválida.',
            'cc_rejected_bad_filled_other'        => 'Dados do cartão incorretos. Verifique e tente novamente.',
            'cc_rejected_bad_filled_security_code'=> 'Código de segurança (CVV) inválido.',
            'cc_rejected_blacklist'               => 'Cartão bloqueado. Entre em contato com seu banco.',
            'cc_rejected_call_for_authorize'      => 'Pagamento não autorizado. Ligue para seu banco para liberar.',
            'cc_rejected_card_disabled'           => 'Cartão desativado. Entre em contato com seu banco.',
            'cc_rejected_duplicated_payment'      => 'Pagamento duplicado. Aguarde alguns minutos e tente novamente.',
            'cc_rejected_high_risk'               => 'Pagamento recusado por segurança. Tente outro cartão.',
            'cc_rejected_insufficient_amount'     => 'Saldo insuficiente no cartão.',
            'cc_rejected_invalid_installments'    => 'Número de parcelas não permitido para este cartão.',
            'cc_rejected_max_attempts'            => 'Limite de tentativas excedido. Aguarde e tente novamente.',
            'cc_rejected_other_reason'            => 'Pagamento recusado pelo banco. Tente outro cartão.',
            'rejected_by_bank'                    => 'Pagamento rejeitado pelo banco.',
            'pending_contingency'                 => 'Pagamento em processamento. Aguarde a confirmação.',
            'pending_review_manual'               => 'Pagamento em análise. Você será notificado em breve.',
        ];
        if ($statusDetail && isset($detailMap[$statusDetail])) {
            return $detailMap[$statusDetail];
        }

        // Verificar message genérica
        $message = strtolower((string) ($body['message'] ?? ''));
        if (str_contains($message, 'invalid_number') || str_contains($message, 'invalid number')) {
            return 'CPF/CNPJ inválido. Verifique o documento do pagador.';
        }
        if (str_contains($message, 'collector user without key') || str_contains($message, 'qr render')) {
            return 'A conta MercadoPago vinculada não tem chave PIX habilitada. No painel do MercadoPago: cadastre uma chave PIX, conclua o cadastro/KYC e confirme que o Access Token configurado pertence a essa conta (e é APP_USR- em produção, não TEST-).';
        }
        if (str_contains($message, 'collector')) {
            return 'A conta MercadoPago do recebedor não está habilitada a receber este pagamento. Verifique no painel do MercadoPago se a conta está aprovada e se o Access Token configurado é dessa conta.';
        }
        if (str_contains($message, 'unauthorized') || str_contains($message, 'invalid access token')) {
            return 'Access Token do MercadoPago inválido ou de outra conta. Verifique a configuração do sistema (Configurações > Mercado Pago).';
        }
        if (str_contains($message, 'invalid token') || str_contains($message, 'invalid_token')) {
            return 'Token do cartão inválido ou expirado. Preencha os dados do cartão novamente.';
        }
        if (str_contains($message, 'internal_error') || str_contains($message, 'internal error')) {
            return 'Erro interno do processador de pagamentos. Tente novamente em instantes.';
        }

        // Retornar a mensagem original se não houver tradução, ou genérico
        $original = $body['message'] ?? null;
        return $original ? "Erro do processador: {$original}" : 'Erro ao processar o pagamento. Tente novamente.';
    }

    /**
     * Consulta um pagamento pelo ID
     */
    public function consultarPagamento(string $paymentId): array
    {
        $response = Http::withToken($this->accessToken)
            ->withoutVerifying()
            ->get("{$this->baseUrl}/v1/payments/{$paymentId}");

        if ($response->failed()) {
            Log::error('MercadoPago - Erro ao consultar pagamento', [
                'payment_id' => $paymentId,
                'status' => $response->status(),
            ]);

            throw new \Exception('Erro ao consultar pagamento');
        }

        return $response->json();
    }

    /**
     * Verifica se as credenciais estão configuradas
     */
    public function isConfigurado(): bool
    {
        return !empty($this->accessToken);
    }

    private function resolverNotificationUrl(?string $webhookUrl): ?string
    {
        $url = trim((string) $webhookUrl);

        if ($url === '') {
            $appUrl = trim((string) config('app.url'));

            if ($appUrl === '') {
                return null;
            }

            if (!preg_match('/^https?:\/\//i', $appUrl)) {
                $appUrl = 'http://' . ltrim($appUrl, '/');
            }

            $url = rtrim($appUrl, '/') . '/api/webhooks/mercadopago';
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return null;
        }

        $host = strtolower($host);

        // O Mercado Pago rejeita notification_url local (localhost/127/private IP)
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = array_map('intval', explode('.', $host));
            if (
                $parts[0] === 10 ||
                ($parts[0] === 172 && $parts[1] >= 16 && $parts[1] <= 31) ||
                ($parts[0] === 192 && $parts[1] === 168)
            ) {
                return null;
            }
        }

        return $url;
    }
}
