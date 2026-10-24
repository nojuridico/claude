<?php

namespace App\Http\Controllers;

use App\Models\Assinatura;
use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\Pagamento;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\MercadoPagoService;
use App\Services\StripeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class CheckoutController extends Controller
{
    /**
     * Cria um checkout. Requer usuario autenticado (cadastrado via /cadastro ou Google OAuth).
     * - Pix => Mercado Pago
     * - Cartao => Stripe (PaymentIntent + payment_method confirmados pelo frontend)
     *
     * Body: {
     *   plano_id: int,
     *   documento: string (CPF 11 ou CNPJ 14 digitos),
     *   forma_pagamento: 'pix'|'cartao',
     *   stripe_payment_method?: string (id de payment method criado no frontend via Stripe Elements),
     * }
     */
    public function criar(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Voce precisa estar logado para fazer checkout.'], 401);
        }

        $validated = $request->validate([
            'plano_id' => 'required|exists:planos,id',
            'documento' => 'required|string|max:18',
            'forma_pagamento' => 'required|in:cartao,pix',
            'stripe_payment_method' => 'nullable|string',
            'nome_fantasia' => 'nullable|string|max:255',
        ]);

        $plano = Plano::findOrFail($validated['plano_id']);
        if (!$plano->ativo) {
            return response()->json(['message' => 'Este plano nao esta disponivel.'], 422);
        }

        // Normaliza documento e detecta tipo pessoa
        $doc = preg_replace('/\D/', '', $validated['documento']);
        if (strlen($doc) === 11) {
            $tipoPessoa = 'PF';
        } elseif (strlen($doc) === 14) {
            $tipoPessoa = 'PJ';
        } else {
            return response()->json(['message' => 'Documento invalido. Informe CPF (11) ou CNPJ (14).'], 422);
        }

        // Plano FREE: empresa pode usar plano gratuito apenas UMA UNICA vez na vida
        // (qualquer plano free, nao apenas este). Se ja consumiu, precisa pagar.
        $empresaExistente = $user->empresas()->first();
        if ($plano->isFree() && $empresaExistente && Plano::empresaJaUsouAlgumGratuito($empresaExistente->id)) {
            return response()->json([
                'message' => 'Voce ja utilizou um plano gratuito. Escolha um plano pago para continuar.',
            ], 422);
        }

        // Cartao + plano pago = subscription. Free e PIX nao precisam de payment_method.
        if (!$plano->isFree() && $validated['forma_pagamento'] === 'cartao' && empty($validated['stripe_payment_method'])) {
            return response()->json(['message' => 'Dados do cartao sao obrigatorios.'], 422);
        }

        DB::beginTransaction();
        try {
            // Busca ou cria a Empresa do usuario
            $empresa = $user->empresas()->first();
            if (!$empresa) {
                $existeOutroDoc = Empresa::where(fn($q) => $q->where('cnpj', $doc)->orWhere('cpf', $doc))->exists();
                if ($existeOutroDoc) {
                    DB::rollBack();
                    return response()->json(['message' => 'Ja existe uma empresa cadastrada com este documento.'], 422);
                }
                $empresa = Empresa::create([
                    'tipo_pessoa' => $tipoPessoa,
                    'razao_social' => $user->name,
                    'nome_fantasia' => $validated['nome_fantasia'] ?? null,
                    'nome_completo' => $tipoPessoa === 'PF' ? $user->name : null,
                    'cnpj' => $tipoPessoa === 'PJ' ? $doc : null,
                    'cpf' => $tipoPessoa === 'PF' ? $doc : null,
                    'email' => $user->email,
                    'ativo' => false,
                ]);
                UserEmpresa::create([
                    'user_id' => $user->id,
                    'empresa_id' => $empresa->id,
                    'is_owner' => true,
                ]);
            } else {
                // Atualiza documento da empresa se ainda nao tem
                $update = [];
                if ($tipoPessoa === 'PJ' && empty($empresa->cnpj)) $update['cnpj'] = $doc;
                if ($tipoPessoa === 'PF' && empty($empresa->cpf)) $update['cpf'] = $doc;
                if ($tipoPessoa === 'PJ' && empty($empresa->tipo_pessoa)) $update['tipo_pessoa'] = 'PJ';
                if ($tipoPessoa === 'PF' && empty($empresa->tipo_pessoa)) $update['tipo_pessoa'] = 'PF';
                if (!empty($update)) $empresa->update($update);
            }

            // PLANO FREE: ativa direto, sem gateway
            if ($plano->isFree()) {
                $assinatura = Assinatura::create([
                    'plano_id' => $plano->id,
                    'empresa_id' => $empresa->id,
                    'data_inicio' => now(),
                    'data_fim' => now()->addDays($plano->duracao),
                    'ativo' => true,
                    'valor_plano' => 0,
                    'forma_cobranca' => Assinatura::FORMA_GRATUITO,
                ]);
                $empresa->update(['ativo' => true]);
                User::where('id', $user->id)->where('ativo', false)->update(['ativo' => true]);
                DB::commit();
                return response()->json([
                    'tipo' => 'gratuito',
                    'sucesso' => true,
                    'status' => 'aprovado',
                    'message' => 'Plano gratuito ativado.',
                    'referencia' => "checkout_{$empresa->id}_{$assinatura->id}",
                ]);
            }

            // Cria assinatura pendente (sera ativada apos pagamento)
            $assinatura = Assinatura::create([
                'plano_id' => $plano->id,
                'empresa_id' => $empresa->id,
                'data_inicio' => now(),
                'data_fim' => now()->addDays($plano->duracao),
                'ativo' => false,
                'valor_plano' => $plano->valor,
            ]);

            $referencia = "checkout_{$empresa->id}_{$assinatura->id}";

            $dadosBase = [
                'titulo' => "Plano {$plano->nome}",
                'descricao' => "Assinatura do plano {$plano->nome} - {$plano->duracao} dias",
                'valor' => (float) $plano->valor,
                'email' => $empresa->email ?: $user->email,
                'nome' => $user->name,
                'cpf' => $tipoPessoa === 'PF' ? $doc : null,
                'cnpj' => $tipoPessoa === 'PJ' ? $doc : null,
                'referencia_externa' => $referencia,
            ];

            if ($validated['forma_pagamento'] === 'pix') {
                return $this->processarPix($dadosBase, $plano, $assinatura, $referencia);
            }

            return $this->processarCartaoStripe(
                $dadosBase,
                $plano,
                $assinatura,
                $empresa,
                $user,
                $validated['stripe_payment_method'],
                $referencia
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Checkout: erro', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $msg = $e->getMessage();
            if (
                str_contains($msg, 'Erro ao iniciar pagamento')
                || str_contains($msg, 'Erro ao criar pagamento PIX')
                || str_contains($msg, 'Erro ao processar pagamento')
            ) {
                return response()->json(['message' => $msg, 'origem' => 'gateway'], 422);
            }
            return response()->json(['message' => 'Erro ao processar o checkout. Tente novamente.'], 500);
        }
    }

    private function processarPix(array $dadosBase, Plano $plano, Assinatura $assinatura, string $referencia)
    {
        $mp = new MercadoPagoService();
        if (!$mp->isConfigurado()) {
            DB::rollBack();
            return response()->json(['message' => 'Mercado Pago (PIX) nao configurado.'], 500);
        }
        $resp = $mp->criarPagamentoPix($dadosBase);

        $pagamento = Pagamento::create([
            'assinatura_id' => $assinatura->id,
            'plano_id' => $plano->id,
            'forma_pagamento' => 'pix',
            'provider' => Pagamento::PROVIDER_MERCADO_PAGO,
            'valor' => $plano->valor,
            'desconto' => 0,
            'valor_pago' => 0,
            'mp_payment_id' => $resp['id'] ?? null,
            'mp_status' => $resp['status'] ?? 'pending',
            'mp_payment_type' => 'pix',
            'mp_qr_code' => $resp['point_of_interaction']['transaction_data']['qr_code'] ?? null,
            'mp_qr_code_base64' => $resp['point_of_interaction']['transaction_data']['qr_code_base64'] ?? null,
            'status' => 'pendente',
        ]);

        // Espelha mp_payment_id na Assinatura — facilita conferir direto no painel MP
        $assinatura->update([
            'mp_payment_id' => $resp['id'] ?? null,
            'forma_cobranca' => Assinatura::FORMA_PIX_UNICO,
        ]);

        DB::commit();

        return response()->json([
            'tipo' => 'pix',
            'pagamento_id' => $pagamento->id,
            'mp_payment_id' => $resp['id'] ?? null,
            'qr_code' => $resp['point_of_interaction']['transaction_data']['qr_code'] ?? null,
            'qr_code_base64' => $resp['point_of_interaction']['transaction_data']['qr_code_base64'] ?? null,
            'valor' => $plano->valor,
            'referencia' => $referencia,
        ]);
    }

    /**
     * Processa cartao via Stripe Subscription (recorrente).
     * O cartao eh cobrado AGORA e renova automaticamente conforme o intervalo do plano.
     */
    private function processarCartaoStripe(
        array $dadosBase,
        Plano $plano,
        Assinatura $assinatura,
        Empresa $empresa,
        User $user,
        string $paymentMethodId,
        string $referencia
    ) {
        $stripe = new StripeService();
        if (!$stripe->isConfigurado()) {
            DB::rollBack();
            return response()->json(['message' => 'Stripe (cartao) nao configurado.'], 500);
        }

        try {
            $subscription = $stripe->criarSubscription($empresa, $plano, $paymentMethodId);
        } catch (\RuntimeException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Status normal: 'active' (paga, OK) | 'incomplete' (precisa 3DS) | 'past_due' | 'trialing'
        $subStatus = $subscription->status;
        $latestInvoice = $subscription->latest_invoice ?? null;
        $paymentIntent = $latestInvoice?->payment_intent ?? null;
        $piStatus = $paymentIntent?->status ?? null;

        $assinatura->update([
            'stripe_subscription_id' => $subscription->id,
            'forma_cobranca' => Assinatura::FORMA_CARTAO_RECORRENTE,
            'ativo' => $subStatus === 'active' || $subStatus === 'trialing',
        ]);

        $pagamento = Pagamento::create([
            'assinatura_id' => $assinatura->id,
            'plano_id' => $plano->id,
            'forma_pagamento' => 'cartao_credito',
            'provider' => Pagamento::PROVIDER_STRIPE,
            'valor' => $plano->valor,
            'desconto' => 0,
            'valor_pago' => $subStatus === 'active' ? $plano->valor : 0,
            'stripe_payment_intent_id' => $paymentIntent?->id,
            'stripe_charge_id' => $paymentIntent?->latest_charge ?? null,
            'stripe_status' => $piStatus ?: $subStatus,
            'status' => $subStatus === 'active' ? 'aprovado' : ($piStatus === 'requires_action' ? 'pendente' : StripeService::mapearStatus($piStatus)),
        ]);

        if ($subStatus === 'active') {
            $empresa->update(['ativo' => true]);
            User::where('id', $user->id)->where('ativo', false)->update(['ativo' => true]);
            $userIds = UserEmpresa::where('empresa_id', $empresa->id)->pluck('user_id');
            User::whereIn('id', $userIds)->where('ativo', false)->update(['ativo' => true]);
            $pagamento->update(['data_pagamento' => now()]);
        }

        DB::commit();

        return response()->json([
            'tipo' => 'cartao',
            'pagamento_id' => $pagamento->id,
            'stripe_subscription_id' => $subscription->id,
            'stripe_status' => $subStatus,
            'payment_intent_status' => $piStatus,
            'status' => $subStatus === 'active' ? 'aprovado' : 'pendente',
            'valor' => $plano->valor,
            'referencia' => $referencia,
        ]);
    }

    /**
     * Renovacao para empresa ja cadastrada (usa o documento existente da Empresa).
     */
    public function renovar(Request $request)
    {
        $user = $request->user();
        if (!$user || $user->tipo !== 'empresa') {
            return response()->json(['message' => 'Acesso nao autorizado.'], 403);
        }

        $validated = $request->validate([
            'empresa_id' => 'required|exists:empresas,id',
            'plano_id' => 'required|exists:planos,id',
            'forma_pagamento' => 'required|in:cartao,pix',
            'stripe_payment_method' => 'nullable|string',
        ]);

        $vinculo = UserEmpresa::where('user_id', $user->id)
            ->where('empresa_id', $validated['empresa_id'])
            ->exists();
        if (!$vinculo) {
            return response()->json(['message' => 'Empresa nao vinculada ao usuario autenticado.'], 403);
        }

        $empresa = Empresa::findOrFail($validated['empresa_id']);
        $plano = Plano::findOrFail($validated['plano_id']);
        if (!$plano->ativo) {
            return response()->json(['message' => 'Este plano nao esta disponivel.'], 422);
        }

        // Plano FREE: empresa so pode consumir um plano gratuito uma vez na vida
        if ($plano->isFree() && Plano::empresaJaUsouAlgumGratuito($empresa->id)) {
            return response()->json([
                'message' => 'Esta empresa ja utilizou um plano gratuito. Escolha um plano pago para continuar.',
            ], 422);
        }

        // Cartao + plano pago = subscription. Free e PIX nao precisam de payment_method.
        if (!$plano->isFree() && $validated['forma_pagamento'] === 'cartao' && empty($validated['stripe_payment_method'])) {
            return response()->json(['message' => 'Dados do cartao sao obrigatorios.'], 422);
        }

        DB::beginTransaction();
        try {
            // PLANO FREE: ativa direto, sem gateway
            if ($plano->isFree()) {
                $assinatura = Assinatura::create([
                    'plano_id' => $plano->id,
                    'empresa_id' => $empresa->id,
                    'data_inicio' => now(),
                    'data_fim' => now()->addDays($plano->duracao),
                    'ativo' => true,
                    'valor_plano' => 0,
                    'forma_cobranca' => Assinatura::FORMA_GRATUITO,
                ]);
                if (!$empresa->ativo) {
                    $empresa->update(['ativo' => true]);
                }
                User::where('id', $user->id)->where('ativo', false)->update(['ativo' => true]);
                DB::commit();
                return response()->json([
                    'tipo' => 'gratuito',
                    'sucesso' => true,
                    'status' => 'aprovado',
                    'message' => 'Plano gratuito ativado.',
                    'referencia' => "checkout_{$empresa->id}_{$assinatura->id}",
                ]);
            }

            $assinatura = Assinatura::create([
                'plano_id' => $plano->id,
                'empresa_id' => $empresa->id,
                'data_inicio' => now(),
                'data_fim' => now()->addDays($plano->duracao),
                'ativo' => false,
                'valor_plano' => $plano->valor,
            ]);

            $referencia = "checkout_{$empresa->id}_{$assinatura->id}";

            $dadosBase = [
                'titulo' => "Plano {$plano->nome}",
                'descricao' => "Renovacao do plano {$plano->nome} - {$plano->duracao} dias",
                'valor' => (float) $plano->valor,
                'email' => $empresa->email ?: $user->email,
                'nome' => $user->name,
                'cpf' => $empresa->cpf,
                'cnpj' => $empresa->cnpj,
                'referencia_externa' => $referencia,
            ];

            if ($validated['forma_pagamento'] === 'pix') {
                return $this->processarPix($dadosBase, $plano, $assinatura, $referencia);
            }

            return $this->processarCartaoStripe(
                $dadosBase,
                $plano,
                $assinatura,
                $empresa,
                $user,
                $validated['stripe_payment_method'],
                $referencia
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Renovacao: erro', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'Erro ao processar a renovacao. Tente novamente.'], 500);
        }
    }

    /**
     * Polling do status — consulta o gateway certo (MP ou Stripe) baseado no provider.
     */
    public function status(string $referencia)
    {
        $parts = explode('_', $referencia);
        if (count($parts) !== 3) {
            return response()->json(['message' => 'Referencia invalida.'], 400);
        }
        $empresaId = $parts[1];
        $assinaturaId = $parts[2];

        $assinatura = Assinatura::with('plano')->find($assinaturaId);
        if (!$assinatura) {
            return response()->json(['message' => 'Assinatura nao encontrada.'], 404);
        }
        $pagamento = Pagamento::where('assinatura_id', $assinatura->id)->latest()->first();
        if (!$pagamento) {
            return response()->json(['message' => 'Pagamento nao encontrado.'], 404);
        }

        if ($pagamento->status === 'aprovado') {
            return response()->json([
                'status' => 'aprovado',
                'plano' => $assinatura->plano->nome ?? '',
                'valor' => $assinatura->valor_plano,
            ]);
        }

        if ($pagamento->provider === Pagamento::PROVIDER_STRIPE && $pagamento->stripe_payment_intent_id) {
            try {
                $stripe = new StripeService();
                $data = $stripe->consultarPaymentIntent($pagamento->stripe_payment_intent_id);
                if (($data['status'] ?? null) !== $pagamento->stripe_status) {
                    $this->atualizarPagamentoStripe($pagamento, $data, $empresaId, $assinaturaId);
                    $pagamento->refresh();
                }
            } catch (\Throwable $e) {
                Log::warning('Polling Stripe: erro', ['error' => $e->getMessage()]);
            }
        } elseif ($pagamento->mp_payment_id) {
            try {
                $mp = new MercadoPagoService();
                $data = $mp->consultarPagamento((string) $pagamento->mp_payment_id);
                $mpStatus = $data['status'] ?? null;
                if ($mpStatus && $mpStatus !== $pagamento->mp_status) {
                    $this->atualizarPagamentoMp($pagamento, $mpStatus, $empresaId, $assinaturaId);
                    $pagamento->refresh();
                }
            } catch (\Throwable $e) {
                Log::warning('Polling MP: erro', ['error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'status' => $pagamento->status ?? 'pendente',
            'mp_status' => $pagamento->mp_status,
            'stripe_status' => $pagamento->stripe_status,
            'plano' => $assinatura->plano->nome ?? '',
            'valor' => $assinatura->valor_plano,
        ]);
    }

    /**
     * Webhook Mercado Pago (PIX)
     */
    public function webhookMercadoPago(Request $request)
    {
        Log::info('MercadoPago Webhook', $request->all());
        $type = $request->input('type') ?? $request->input('topic');
        $dataId = $request->input('data.id') ?? $request->input('id');
        if ($type !== 'payment' || !$dataId) {
            return response()->json(['status' => 'ignored']);
        }
        try {
            $mp = new MercadoPagoService();
            $data = $mp->consultarPagamento((string) $dataId);
            $external = $data['external_reference'] ?? null;
            if (!$external) return response()->json(['status' => 'no_reference']);
            $parts = explode('_', $external);
            if (count($parts) !== 3) return response()->json(['status' => 'invalid_reference']);
            [$_, $empresaId, $assinaturaId] = $parts;
            $pagamento = Pagamento::where('assinatura_id', $assinaturaId)->latest()->first();
            if (!$pagamento || $pagamento->status === 'aprovado') {
                return response()->json(['status' => 'noop']);
            }
            $pagamento->update(['mp_payment_id' => $dataId]);
            $this->atualizarPagamentoMp($pagamento, $data['status'] ?? null, $empresaId, $assinaturaId);
            return response()->json(['status' => 'processed']);
        } catch (\Throwable $e) {
            Log::error('Webhook MP', ['error' => $e->getMessage()]);
            return response()->json(['status' => 'error'], 500);
        }
    }

    /**
     * Webhook Stripe (cartao)
     */
    public function webhookStripe(Request $request)
    {
        $stripe = new StripeService();
        $sig = $request->header('Stripe-Signature', '');
        $event = $stripe->processarWebhook($request->getContent(), $sig);
        if (!$event) {
            return response()->json(['status' => 'invalid_signature'], 400);
        }
        Log::info('Stripe Webhook', ['type' => $event->type, 'id' => $event->id]);

        switch ($event->type) {
            // Subscription nova ou alterada — sincroniza ativa/inativa local
            case 'customer.subscription.created':
            case 'customer.subscription.updated':
                return $this->handleSubscriptionUpdate($event->data->object);

            // Subscription cancelada (fim do periodo ou cancelamento imediato)
            case 'customer.subscription.deleted':
                return $this->handleSubscriptionDeleted($event->data->object);

            // Cobranca recorrente bem-sucedida — estende data_fim
            case 'invoice.paid':
            case 'invoice.payment_succeeded':
                return $this->handleInvoicePaid($event->data->object);

            // Cobranca falhou — marca como past_due (Stripe vai retentar 3x antes de cancelar)
            case 'invoice.payment_failed':
                return $this->handleInvoiceFailed($event->data->object);

            // Pagamento one-time (PaymentIntent) — flow legado, sem subscription
            case 'payment_intent.succeeded':
            case 'payment_intent.payment_failed':
            case 'payment_intent.canceled':
                return $this->handlePaymentIntent($event->data->object);
        }

        return response()->json(['status' => 'ignored']);
    }

    private function handleSubscriptionUpdate($subscription)
    {
        $assinatura = Assinatura::where('stripe_subscription_id', $subscription->id)->first();
        if (!$assinatura) return response()->json(['status' => 'no_local_subscription']);

        $isActive = in_array($subscription->status, ['active', 'trialing'], true);
        $update = ['ativo' => $isActive];

        // Estende data_fim com o current_period_end do Stripe
        if (!empty($subscription->current_period_end)) {
            $update['data_fim'] = Carbon::createFromTimestamp($subscription->current_period_end);
        }

        $assinatura->update($update);

        if ($isActive) {
            $this->ativar((string) $assinatura->empresa_id, (string) $assinatura->id);
        }
        return response()->json(['status' => 'subscription_synced', 'ativo' => $isActive]);
    }

    private function handleSubscriptionDeleted($subscription)
    {
        $assinatura = Assinatura::where('stripe_subscription_id', $subscription->id)->first();
        if (!$assinatura) return response()->json(['status' => 'no_local_subscription']);

        $assinatura->update(['ativo' => false]);
        // Empresa fica visivel mas sem acesso ate renovar
        return response()->json(['status' => 'subscription_canceled']);
    }

    private function handleInvoicePaid($invoice)
    {
        $subId = $invoice->subscription ?? null;
        if (!$subId) return response()->json(['status' => 'no_subscription_on_invoice']);

        $assinatura = Assinatura::where('stripe_subscription_id', $subId)->first();
        if (!$assinatura) return response()->json(['status' => 'no_local_subscription']);

        // Estende data_fim de acordo com period_end do invoice
        $update = ['ativo' => true];
        if (!empty($invoice->period_end)) {
            $update['data_fim'] = Carbon::createFromTimestamp($invoice->period_end);
        }
        $assinatura->update($update);

        // Cria registro de Pagamento pra renovacao (se ainda nao existir um pra esse invoice)
        $invoiceId = $invoice->id;
        $existe = Pagamento::where('stripe_charge_id', $invoiceId)->exists();
        if (!$existe) {
            Pagamento::create([
                'assinatura_id' => $assinatura->id,
                'plano_id' => $assinatura->plano_id,
                'forma_pagamento' => 'cartao_credito',
                'provider' => Pagamento::PROVIDER_STRIPE,
                'valor' => ($invoice->amount_paid ?? 0) / 100,
                'desconto' => 0,
                'valor_pago' => ($invoice->amount_paid ?? 0) / 100,
                'data_pagamento' => now(),
                'stripe_charge_id' => $invoiceId,
                'stripe_status' => 'succeeded',
                'status' => 'aprovado',
            ]);
        }

        $this->ativar((string) $assinatura->empresa_id, (string) $assinatura->id);
        return response()->json(['status' => 'invoice_paid_processed']);
    }

    private function handleInvoiceFailed($invoice)
    {
        $subId = $invoice->subscription ?? null;
        if (!$subId) return response()->json(['status' => 'no_subscription_on_invoice']);

        $assinatura = Assinatura::where('stripe_subscription_id', $subId)->first();
        if (!$assinatura) return response()->json(['status' => 'no_local_subscription']);

        // Stripe vai retentar automaticamente. Nao desativamos imediatamente —
        // so quando 'subscription.deleted' chega ou apos N retries falhar.
        Log::warning('Stripe invoice payment_failed', [
            'subscription_id' => $subId,
            'attempt' => $invoice->attempt_count ?? null,
        ]);
        return response()->json(['status' => 'failure_logged']);
    }

    private function handlePaymentIntent($intent)
    {
        $intentId = $intent->id ?? null;
        $external = $intent->metadata->referencia_externa ?? null;
        if (!$intentId || !$external) return response()->json(['status' => 'no_reference']);

        $parts = explode('_', $external);
        if (count($parts) !== 3) return response()->json(['status' => 'invalid_reference']);
        [, $empresaId, $assinaturaId] = $parts;

        $pagamento = Pagamento::where('stripe_payment_intent_id', $intentId)->first()
            ?? Pagamento::where('assinatura_id', $assinaturaId)->latest()->first();
        if (!$pagamento || $pagamento->status === 'aprovado') {
            return response()->json(['status' => 'noop']);
        }
        $this->atualizarPagamentoStripe($pagamento, [
            'status' => $intent->status ?? null,
            'charge_id' => $intent->latest_charge ?? null,
        ], $empresaId, $assinaturaId);
        return response()->json(['status' => 'processed']);
    }

    private function atualizarPagamentoMp(Pagamento $pagamento, ?string $mpStatus, string $empresaId, string $assinaturaId): void
    {
        DB::transaction(function () use ($pagamento, $mpStatus, $empresaId, $assinaturaId) {
            $pagamento = Pagamento::lockForUpdate()->find($pagamento->id);
            if (!$pagamento || $pagamento->status === 'aprovado') return;
            $statusLocal = match ($mpStatus) {
                'approved' => 'aprovado',
                'pending', 'in_process' => 'pendente',
                'rejected' => 'rejeitado',
                'cancelled' => 'cancelado',
                'refunded' => 'reembolsado',
                default => 'pendente',
            };
            $pagamento->update([
                'mp_status' => $mpStatus,
                'status' => $statusLocal,
                'data_pagamento' => $mpStatus === 'approved' ? now() : $pagamento->data_pagamento,
                'valor_pago' => $mpStatus === 'approved' ? $pagamento->valor : $pagamento->valor_pago,
            ]);
            if ($mpStatus === 'approved') {
                $this->ativar($empresaId, $assinaturaId);
            }
        });
    }

    private function atualizarPagamentoStripe(Pagamento $pagamento, array $data, string $empresaId, string $assinaturaId): void
    {
        DB::transaction(function () use ($pagamento, $data, $empresaId, $assinaturaId) {
            $pagamento = Pagamento::lockForUpdate()->find($pagamento->id);
            if (!$pagamento || $pagamento->status === 'aprovado') return;
            $stripeStatus = $data['status'] ?? null;
            $statusLocal = StripeService::mapearStatus($stripeStatus);
            $pagamento->update([
                'stripe_status' => $stripeStatus,
                'stripe_charge_id' => $data['charge_id'] ?? $pagamento->stripe_charge_id,
                'status' => $statusLocal,
                'data_pagamento' => $stripeStatus === 'succeeded' ? now() : $pagamento->data_pagamento,
                'valor_pago' => $stripeStatus === 'succeeded' ? $pagamento->valor : $pagamento->valor_pago,
            ]);
            if ($stripeStatus === 'succeeded') {
                $this->ativar($empresaId, $assinaturaId);
            }
        });
    }

    private function ativar(string $empresaId, string $assinaturaId): void
    {
        $assinatura = Assinatura::find($assinaturaId);
        if ($assinatura && !$assinatura->ativo) $assinatura->update(['ativo' => true]);
        $empresa = Empresa::find($empresaId);
        if ($empresa && !$empresa->ativo) $empresa->update(['ativo' => true]);
        $userIds = UserEmpresa::where('empresa_id', $empresaId)->pluck('user_id');
        User::whereIn('id', $userIds)->where('ativo', false)->update(['ativo' => true]);
        Log::info('Pagamento aprovado, empresa ativada', ['empresa_id' => $empresaId, 'assinatura_id' => $assinaturaId]);
    }

    /**
     * Devolve as chaves publicas pra o frontend (Stripe publishable, MP public).
     * Frontend usa pra montar Stripe Elements e SDK MP.
     */
    public function publicKeys()
    {
        $config = ConfiguracaoSaas::getConfig();
        return response()->json([
            'stripe_publishable_key' => $config->stripe_publishable_key ?? null,
            'mp_public_key' => $config->mp_public_key ?? null,
        ]);
    }
}
