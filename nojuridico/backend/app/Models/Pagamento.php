<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pagamento extends Model
{
    protected $fillable = [
        'assinatura_id',
        'plano_id',
        'forma_pagamento',
        'provider',
        'valor',
        'desconto',
        'valor_pago',
        'data_pagamento',
        'observacao',
        // Mercado Pago (PIX)
        'mp_payment_id',
        'mp_status',
        'mp_payment_type',
        'mp_qr_code',
        'mp_qr_code_base64',
        // Stripe (cartao)
        'stripe_payment_intent_id',
        'stripe_charge_id',
        'stripe_status',
        'status',
    ];

    public const PROVIDER_MERCADO_PAGO = 'mercado_pago';
    public const PROVIDER_STRIPE = 'stripe';

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'desconto' => 'decimal:2',
            'valor_pago' => 'decimal:2',
            'data_pagamento' => 'date',
        ];
    }

    public function assinatura(): BelongsTo
    {
        return $this->belongsTo(Assinatura::class);
    }

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class);
    }
}
