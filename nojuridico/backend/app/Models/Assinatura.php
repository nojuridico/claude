<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Assinatura extends Model
{
    protected $fillable = [
        'plano_id',
        'empresa_id',
        'data_inicio',
        'data_fim',
        'ativo',
        'valor_plano',
        'stripe_subscription_id',
        'mp_payment_id',
        'forma_cobranca',
    ];

    public const FORMA_CARTAO_RECORRENTE = 'cartao_recorrente';
    public const FORMA_PIX_UNICO = 'pix_unico';
    public const FORMA_GRATUITO = 'gratuito';

    protected function casts(): array
    {
        return [
            'data_inicio' => 'date',
            'data_fim' => 'date',
            'ativo' => 'boolean',
            'valor_plano' => 'decimal:2',
        ];
    }

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function pagamentos(): HasMany
    {
        return $this->hasMany(Pagamento::class);
    }
}
