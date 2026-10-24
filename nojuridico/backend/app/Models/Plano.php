<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plano extends Model
{
    // Módulos disponíveis no sistema
    public const MODULOS_DISPONIVEIS = [
        'certidoes',
        'procuracoes',
        'riscos',
        'partes',
        'contratos',
        'clicksign',
        'greensign',
        'tickets',
        'ia',
        'societario',
    ];

    protected $fillable = [
        'nome',
        'valor',
        'gratuito',
        'duracao',
        'modulos',
        'limite_usuarios',
        'limite_armazenamento_gb',
        'limite_envelopes_greensign',
        'creditos_ia_mensais',
        'valor_excedente_envelope',
        'ativo',
        'visivel_landing_page',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'limite_armazenamento_gb' => 'decimal:2',
            'valor_excedente_envelope' => 'decimal:2',
            'gratuito' => 'boolean',
            'modulos' => 'array',
            'ativo' => 'boolean',
            'visivel_landing_page' => 'boolean',
        ];
    }

    /**
     * Plano gratuito = flag explicita ou valor zero. Free pode ser assinado apenas 1x por empresa.
     */
    public function isFree(): bool
    {
        return (bool) $this->gratuito || (float) $this->valor <= 0.0;
    }

    /**
     * Empresa ja usou esse plano alguma vez? (Qualquer status — ativo/inativo/cancelado).
     * Usado para bloquear reuso de plano free.
     */
    public function jaFoiUsadoPor(int $empresaId): bool
    {
        return $this->assinaturas()->where('empresa_id', $empresaId)->exists();
    }

    /**
     * Empresa ja consumiu algum plano gratuito alguma vez? Limita a empresa a UM unico
     * plano gratuito durante toda sua existencia (qualquer plano free, nao apenas este).
     */
    public static function empresaJaUsouAlgumGratuito(int $empresaId): bool
    {
        return Assinatura::where('empresa_id', $empresaId)
            ->whereHas('plano', function ($q) {
                $q->where('gratuito', true)->orWhere('valor', '<=', 0);
            })
            ->exists();
    }

    /**
     * Intervalo de cobranca recorrente no Stripe — usa direto o campo `duracao` em dias.
     * Stripe day-based aceita interval_count de 1 a 365.
     *
     * @return array{interval: 'day', interval_count: int}
     */
    public function getStripeRecurringInterval(): array
    {
        return [
            'interval' => 'day',
            'interval_count' => max(1, min(365, (int) $this->duracao)),
        ];
    }

    public function itens(): HasMany
    {
        return $this->hasMany(ItemPlano::class);
    }

    public function assinaturas(): HasMany
    {
        return $this->hasMany(Assinatura::class);
    }

    /**
     * Verifica se o plano tem acesso a um módulo específico
     */
    public function temModulo(string $modulo): bool
    {
        return in_array($modulo, $this->modulos ?? []);
    }
}

