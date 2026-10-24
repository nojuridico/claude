<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\Parte;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Uma sociedade E uma Parte do tipo PJ (1:1 por `parte_id` unique). Razao
 * social, CNPJ, endereco e representante legal vivem na Parte -- fonte unica.
 * Aqui fica so o societario.
 */
class Sociedade extends Model
{
    use Auditable;

    protected $table = 'sociedades';

    public const TIPO_LTDA = 'ltda';
    public const TIPO_SA = 'sa';
    public const TIPO_EIRELI = 'eireli';
    public const TIPO_SLU = 'slu';
    public const TIPO_SIMPLES = 'simples';
    public const TIPO_OUTRO = 'outro';

    public const TIPOS = [
        self::TIPO_LTDA,
        self::TIPO_SA,
        self::TIPO_EIRELI,
        self::TIPO_SLU,
        self::TIPO_SIMPLES,
        self::TIPO_OUTRO,
    ];

    public const STATUS_ATIVA = 'ativa';
    public const STATUS_INATIVA = 'inativa';

    public const STATUS = [self::STATUS_ATIVA, self::STATUS_INATIVA];

    protected $fillable = [
        'empresa_id',
        'parte_id',
        'nire',
        'tipo_societario',
        'natureza_juridica',
        'data_constituicao',
        'orgao_registro',
        'objeto_social',
        'capital_social',
        'capital_integralizado',
        'quantidade_quotas',
        'valor_nominal',
        'exercicio_inicio',
        'exercicio_fim',
        'status',
        'observacoes',
    ];

    /** Espelha os defaults do banco para o objeto recem-instanciado nao mentir. */
    protected $attributes = [
        'exercicio_inicio' => '01-01',
        'exercicio_fim' => '12-31',
        'status' => self::STATUS_ATIVA,
    ];

    protected $casts = [
        'data_constituicao' => 'date',
        'capital_social' => 'decimal:2',
        'capital_integralizado' => 'decimal:2',
        'quantidade_quotas' => 'integer',
        'valor_nominal' => 'decimal:4',
    ];

    protected $appends = ['capital_a_integralizar'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** A Parte PJ que esta sociedade e. */
    public function parte(): BelongsTo
    {
        return $this->belongsTo(Parte::class);
    }

    public function participacoes(): HasMany
    {
        return $this->hasMany(ParticipacaoSocietaria::class);
    }

    public function administracoes(): HasMany
    {
        return $this->hasMany(AdministracaoSocietaria::class);
    }

    public function atos(): HasMany
    {
        return $this->hasMany(AtoSocietario::class);
    }

    public function versoes(): HasMany
    {
        return $this->hasMany(VersaoSocietaria::class);
    }

    /** As regras operacionais da sociedade (fatia B) -- no maximo uma. */
    public function regra(): HasOne
    {
        return $this->hasOne(RegraSocietaria::class, 'sociedade_id');
    }

    public function obrigacoes(): HasMany
    {
        return $this->hasMany(ObrigacaoSocietaria::class, 'sociedade_id');
    }

    /**
     * A versao vigente -- no maximo uma por sociedade (invariante garantida no
     * servico de validacao). Null enquanto nenhum ato foi validado.
     */
    public function versaoVigente(): ?VersaoSocietaria
    {
        return $this->versoes()
            ->where('situacao', VersaoSocietaria::SITUACAO_VIGENTE)
            ->orderByDesc('numero')
            ->first();
    }

    /**
     * Derivado, nunca persistido: capital subscrito menos o ja integralizado.
     * Null quando falta qualquer um dos dois -- zero seria mentira.
     */
    public function getCapitalAIntegralizarAttribute(): ?float
    {
        if ($this->capital_social === null || $this->capital_integralizado === null) {
            return null;
        }

        return (float) $this->capital_social - (float) $this->capital_integralizado;
    }

    public function estaAtiva(): bool
    {
        return $this->status === self::STATUS_ATIVA;
    }
}
