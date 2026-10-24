<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Empresa extends Model
{
    protected $fillable = [
        'tipo_pessoa',
        'razao_social',
        'nome_fantasia',
        'cnpj',
        'cpf',
        'nome_completo',
        'ie',
        'email',
        'telefone',
        'cep',
        'logradouro',
        'bairro',
        'cidade',
        'numero',
        'uf',
        'logo',
        'cor_primaria',
        'cor_secundaria',
        'ativo',
        'alertas_config',
        'prompt_risco_personalizado',
        'ia_origem',
        'limite_armazenamento_gb_customizado',
        'stripe_customer_id',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'alertas_config' => 'array',
        'limite_armazenamento_gb_customizado' => 'decimal:2',
    ];

    /** A empresa usa a propria chave da OpenAI. */
    public const IA_PROPRIA = 'propria';

    /** A empresa usa a IA da NoJuridico e paga em creditos. */
    public const IA_PLATAFORMA = 'plataforma';

    /**
     * De onde sai a IA desta empresa.
     *
     * Nunca devolve vazio: o fallback e `plataforma`, que e o lado seguro —
     * empresa sem origem definida consome credito (e e bloqueada ao esgotar)
     * em vez de gastar a chave de alguem sem debitar nada.
     */
    public function iaOrigem(): string
    {
        return $this->ia_origem === self::IA_PROPRIA ? self::IA_PROPRIA : self::IA_PLATAFORMA;
    }

    /**
     * Origem da IA por id, sem hidratar a empresa inteira. E o que o
     * `IaExecutor` consulta em toda chamada de IA. Empresa inexistente cai no
     * lado seguro, `plataforma`.
     */
    public static function iaOrigemDe(?int $empresaId): string
    {
        if ($empresaId === null) {
            return self::IA_PLATAFORMA;
        }

        $origem = static::whereKey($empresaId)->value('ia_origem');

        return $origem === self::IA_PROPRIA ? self::IA_PROPRIA : self::IA_PLATAFORMA;
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_empresas')
            ->withPivot('is_owner')
            ->withTimestamps();
    }

    public function assinaturas(): HasMany
    {
        return $this->hasMany(Assinatura::class);
    }
}
