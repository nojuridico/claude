<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O estatuto operacional da sociedade (§9): o que o motor de obrigacoes precisa
 * saber para gerar competencias sozinho. 1:1 com a sociedade.
 *
 * O exercicio social NAO vive aqui -- vem de `sociedades.exercicio_inicio/fim`
 * (fatia A), fonte unica.
 */
class RegraSocietaria extends Model
{
    use Auditable;

    protected $table = 'regras_societarias';

    public const PERIODICIDADE_MENSAL = 'mensal';
    public const PERIODICIDADE_BIMESTRAL = 'bimestral';
    public const PERIODICIDADE_TRIMESTRAL = 'trimestral';
    public const PERIODICIDADE_SEMESTRAL = 'semestral';
    public const PERIODICIDADE_ANUAL = 'anual';

    public const PERIODICIDADES = [
        self::PERIODICIDADE_MENSAL,
        self::PERIODICIDADE_BIMESTRAL,
        self::PERIODICIDADE_TRIMESTRAL,
        self::PERIODICIDADE_SEMESTRAL,
        self::PERIODICIDADE_ANUAL,
    ];

    /** Quantos meses cada periodicidade avanca -- usado pelo motor (T3). */
    public const MESES_POR_PERIODICIDADE = [
        self::PERIODICIDADE_MENSAL => 1,
        self::PERIODICIDADE_BIMESTRAL => 2,
        self::PERIODICIDADE_TRIMESTRAL => 3,
        self::PERIODICIDADE_SEMESTRAL => 6,
        self::PERIODICIDADE_ANUAL => 12,
    ];

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'aprovacao_contas_obrigatoria',
        'prazo_aprovacao_contas_meses',
        'possui_conselho',
        'periodicidade_conselho',
        'mandato_administradores_anos',
        'alertas_dias',
        'gerar_demonstracoes_financeiras',
        'horizonte_meses',
    ];

    /** Espelha os defaults do banco para o objeto recem-instanciado nao mentir. */
    protected $attributes = [
        'aprovacao_contas_obrigatoria' => true,
        'prazo_aprovacao_contas_meses' => 4,
        'possui_conselho' => false,
        'periodicidade_conselho' => self::PERIODICIDADE_TRIMESTRAL,
        'gerar_demonstracoes_financeiras' => true,
        'horizonte_meses' => 12,
    ];

    protected $casts = [
        'aprovacao_contas_obrigatoria' => 'boolean',
        'prazo_aprovacao_contas_meses' => 'integer',
        'possui_conselho' => 'boolean',
        'mandato_administradores_anos' => 'integer',
        'alertas_dias' => 'array',
        'gerar_demonstracoes_financeiras' => 'boolean',
        'horizonte_meses' => 'integer',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    /** As obrigacoes que o motor gerou a partir desta regra. */
    public function obrigacoes(): HasMany
    {
        return $this->hasMany(ObrigacaoSocietaria::class, 'regra_origem_id');
    }

    /**
     * Limiares de alerta desta regra, ou o padrao da plataforma quando ela nao
     * define os proprios. Sempre inteiros, sem repetidos, do maior para o menor
     * -- o comando de alertas percorre em ordem e o front mostra a mesma lista.
     */
    public function alertasEfetivos(): array
    {
        return static::normalizarAlertas(
            $this->alertas_dias ?: config('societario.alertas_padrao', [])
        );
    }

    /** @internal Compartilhado com ObrigacaoSocietaria::alertasEfetivos(). */
    public static function normalizarAlertas(mixed $alertas): array
    {
        $limpos = array_map('intval', array_filter(
            is_array($alertas) ? $alertas : [],
            static fn ($dia) => is_numeric($dia)
        ));

        $limpos = array_values(array_unique($limpos));
        rsort($limpos);

        return $limpos;
    }

    /** Horizonte de geracao em meses, com o padrao da plataforma como rede. */
    public function horizonteEfetivo(): int
    {
        return $this->horizonte_meses ?: (int) config('societario.horizonte_padrao', 12);
    }
}
