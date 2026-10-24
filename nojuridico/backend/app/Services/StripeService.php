<?php

namespace App\Services;

use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\Plano;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\ApiErrorException;

/**
 * Integracao com Stripe para pagamentos com cartao (PaymentIntent flow).
 * Configuracao em ConfiguracaoSaas: stripe_secret_key, stripe_publishable_key, stripe_webhook_secret.
 */
class StripeService
{
    protected ?StripeClient $stripe = null;
    protected string $secretKey;
    protected string $publishableKey;
    protected string $webhookSecret;

    public function __construct()
    {
        $config = ConfiguracaoSaas::getConfig();
        $this->secretKey = (string) ($config->stripe_secret_key ?? '');
        $this->publishableKey = (string) ($config->stripe_publishable_key ?? '');
        $this->webhookSecret = (string) ($config->stripe_webhook_secret ?? '');
        if ($this->secretKey) {
            $this->stripe = new StripeClient($this->secretKey);
        }
    }

    public function isConfigurado(): bool
    {
        return !empty($this->secretKey) && !empty($this->publishableKey);
    }

    public function getPublishableKey(): string
    {
        return $this->publishableKey;
    }

    /**
     * Cria um PaymentIntent. O frontend confirma com payment_method coletado via Stripe Elements.
     *
     * @param array{valor:float, descricao:string, email:string, nome?:string, cpf?:string, cnpj?:string, referencia_externa?:string, metadata_extra?:array<string,mixed>} $dados
     * @return array{id:string, client_secret:string, status:string, amount:int}
     */
    public function criarPaymentIntent(array $dados): array
    {
        if (!$this->stripe) {
            throw new \RuntimeException('Stripe nao configurado.');
        }

        $valorCentavos = (int) round(((float) $dados['valor']) * 100);

        // metadata_extra entra por baixo, nunca por cima: um chamador que
        // passe metadata_extra['referencia_externa'] (ou email/nome) nao pode
        // calar o metadata do checkout — as chaves fixas sempre vencem.
        $metadata = array_merge(
            (!empty($dados['metadata_extra']) && is_array($dados['metadata_extra'])) ? $dados['metadata_extra'] : [],
            [
                'referencia_externa' => $dados['referencia_externa'] ?? '',
                'email' => $dados['email'] ?? '',
                'nome' => $dados['nome'] ?? '',
            ]
        );
        if (!empty($dados['cpf'])) $metadata['cpf'] = preg_replace('/\D/', '', $dados['cpf']);
        if (!empty($dados['cnpj'])) $metadata['cnpj'] = preg_replace('/\D/', '', $dados['cnpj']);

        try {
            $intent = $this->stripe->paymentIntents->create([
                'amount' => $valorCentavos,
                'currency' => 'brl',
                'description' => $dados['descricao'] ?? 'Assinatura',
                'receipt_email' => $dados['email'] ?? null,
                'metadata' => $metadata,
                'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
            ]);
        } catch (ApiErrorException $e) {
            Log::error('Stripe: erro ao criar PaymentIntent', [
                'error' => $e->getMessage(),
                'stripe_code' => $e->getStripeCode(),
            ]);
            throw new \RuntimeException('Erro ao iniciar pagamento: ' . $this->traduzirErro($e));
        }

        return [
            'id' => $intent->id,
            'client_secret' => $intent->client_secret,
            'status' => $intent->status,
            'amount' => $intent->amount,
        ];
    }

    /**
     * Consulta status de um PaymentIntent. Retorna shape compativel com nosso fluxo.
     */
    public function consultarPaymentIntent(string $intentId): array
    {
        if (!$this->stripe) {
            throw new \RuntimeException('Stripe nao configurado.');
        }
        try {
            $intent = $this->stripe->paymentIntents->retrieve($intentId, [
                'expand' => ['latest_charge'],
            ]);
        } catch (ApiErrorException $e) {
            Log::error('Stripe: erro ao consultar PaymentIntent', [
                'intent' => $intentId,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException('Erro ao consultar pagamento.');
        }
        return [
            'id' => $intent->id,
            'status' => $intent->status,
            'amount' => $intent->amount,
            'metadata' => $intent->metadata?->toArray() ?? [],
            'charge_id' => $intent->latest_charge?->id ?? null,
            'last_payment_error' => $intent->last_payment_error?->message ?? null,
        ];
    }

    /**
     * Verifica e desserializa o webhook do Stripe.
     * Retorna o evento ou null se a assinatura for invalida.
     */
    public function processarWebhook(string $payload, string $sigHeader): ?\Stripe\Event
    {
        if (empty($this->webhookSecret)) {
            Log::warning('Stripe: webhook recebido mas webhook_secret nao configurado — aceitando sem verificar (NAO USE EM PROD)');
            try {
                $data = json_decode($payload, true);
                return \Stripe\Event::constructFrom($data);
            } catch (\Throwable $e) {
                return null;
            }
        }

        try {
            return Webhook::constructEvent($payload, $sigHeader, $this->webhookSecret);
        } catch (SignatureVerificationException $e) {
            Log::error('Stripe: assinatura do webhook invalida', ['error' => $e->getMessage()]);
            return null;
        } catch (\UnexpectedValueException $e) {
            Log::error('Stripe: payload invalido', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Cria (ou reutiliza) o Stripe Customer para uma Empresa. ID fica salvo em
     * empresas.stripe_customer_id. Anexa o payment_method ao customer.
     */
    public function criarOuObterCustomer(Empresa $empresa, string $paymentMethodId): string
    {
        if (!$this->stripe) throw new \RuntimeException('Stripe nao configurado.');

        if ($empresa->stripe_customer_id) {
            // Anexa o payment method ao customer existente
            try {
                $this->stripe->paymentMethods->attach($paymentMethodId, ['customer' => $empresa->stripe_customer_id]);
                $this->stripe->customers->update($empresa->stripe_customer_id, [
                    'invoice_settings' => ['default_payment_method' => $paymentMethodId],
                ]);
            } catch (ApiErrorException $e) {
                // Provavelmente o PM ja esta attached
                Log::info('Stripe: PM ja anexado ou erro nao-fatal', ['error' => $e->getMessage()]);
            }
            return $empresa->stripe_customer_id;
        }

        $customer = $this->stripe->customers->create([
            'name' => $empresa->razao_social ?: $empresa->nome_completo ?: $empresa->nome_fantasia,
            'email' => $empresa->email,
            'metadata' => [
                'empresa_id' => $empresa->id,
                'documento' => $empresa->cnpj ?: $empresa->cpf,
            ],
            'payment_method' => $paymentMethodId,
            'invoice_settings' => ['default_payment_method' => $paymentMethodId],
        ]);

        $empresa->update(['stripe_customer_id' => $customer->id]);
        return $customer->id;
    }

    /**
     * Cria uma Subscription RECORRENTE no Stripe.
     * Usa price_data inline (nao precisa de Product/Price pre-cadastrado).
     *
     * Retorna o Subscription completo. Status normal de uma subscription ativa:
     *  - 'active' (paga, recorrente OK)
     *  - 'incomplete' (precisa 3DS)
     *  - 'past_due' (pagamento falhou — Stripe vai retentar)
     *
     * @return \Stripe\Subscription
     */
    public function criarSubscription(Empresa $empresa, Plano $plano, string $paymentMethodId): \Stripe\Subscription
    {
        if (!$this->stripe) throw new \RuntimeException('Stripe nao configurado.');

        $recurring = $plano->getStripeRecurringInterval();

        $customerId = $this->criarOuObterCustomer($empresa, $paymentMethodId);
        $productId = $this->obterStripeProductId($plano);

        try {
            $subscription = $this->stripe->subscriptions->create([
                'customer' => $customerId,
                'items' => [[
                    'price_data' => [
                        'currency' => 'brl',
                        'product' => $productId,
                        'unit_amount' => (int) round(((float) $plano->valor) * 100),
                        'recurring' => [
                            'interval' => $recurring['interval'],
                            'interval_count' => $recurring['interval_count'],
                        ],
                    ],
                ]],
                'payment_settings' => [
                    'payment_method_types' => ['card'],
                    'save_default_payment_method' => 'on_subscription',
                ],
                'expand' => ['latest_invoice.payment_intent'],
                'metadata' => [
                    'empresa_id' => $empresa->id,
                    'plano_id' => $plano->id,
                ],
            ]);
            return $subscription;
        } catch (ApiErrorException $e) {
            Log::error('Stripe: erro ao criar subscription', [
                'empresa' => $empresa->id,
                'plano' => $plano->id,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException('Erro ao criar assinatura recorrente: ' . $this->traduzirErro($e));
        }
    }

    /**
     * Devolve um Stripe Product ID para o Plano. Cache forever — se cache cair, cria de novo.
     * Stripe nao cobra por Products; eventual duplicacao no dashboard nao impacta cobranca.
     */
    protected function obterStripeProductId(Plano $plano): string
    {
        return Cache::rememberForever("stripe_product_plano_{$plano->id}", function () use ($plano) {
            $product = $this->stripe->products->create([
                'name' => $plano->nome,
                'metadata' => ['plano_id' => (string) $plano->id],
            ]);
            return $product->id;
        });
    }

    /**
     * Cancela uma subscription. cancel_at_period_end=true mantém ativa até o fim do periodo.
     */
    public function cancelarSubscription(string $subscriptionId, bool $atPeriodEnd = true): bool
    {
        if (!$this->stripe) return false;
        try {
            if ($atPeriodEnd) {
                $this->stripe->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);
            } else {
                $this->stripe->subscriptions->cancel($subscriptionId);
            }
            return true;
        } catch (ApiErrorException $e) {
            Log::error('Stripe: erro ao cancelar subscription', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Mapeia status do Stripe pra status local do Pagamento.
     */
    public static function mapearStatus(?string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'succeeded' => 'aprovado',
            'processing', 'requires_action', 'requires_confirmation', 'requires_payment_method' => 'pendente',
            'canceled' => 'cancelado',
            default => 'pendente',
        };
    }

    private function traduzirErro(ApiErrorException $e): string
    {
        $code = $e->getStripeCode() ?? '';
        $msg = $e->getMessage();

        $mapa = [
            'card_declined' => 'Cartao recusado pelo banco.',
            'incorrect_cvc' => 'CVV invalido.',
            'expired_card' => 'Cartao vencido.',
            'incorrect_number' => 'Numero do cartao invalido.',
            'insufficient_funds' => 'Saldo insuficiente.',
            'authentication_required' => 'Autenticacao do banco necessaria. Tente novamente.',
        ];
        if (isset($mapa[$code])) return $mapa[$code];
        return $msg ?: 'Pagamento recusado.';
    }
}
