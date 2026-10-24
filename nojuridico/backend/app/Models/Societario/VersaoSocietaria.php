<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * V1, V2... a foto da sociedade depois de cada ato validado. No maximo uma
 * `vigente` por sociedade -- invariante mantida pelo servico de validacao
 * (transacao unica: a antiga vira `historica` antes da nova nascer).
 */
class VersaoSocietaria extends Model
{
    use Auditable;

    protected $table = 'versoes_societarias';

    public const SITUACAO_VIGENTE = 'vigente';
    public const SITUACAO_HISTORICA = 'historica';

    public const SITUACOES = [self::SITUACAO_VIGENTE, self::SITUACAO_HISTORICA];

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'numero',
        'ato_id',
        'situacao',
        'vigente_desde',
        'vigente_ate',
        'validada_por',
        'validada_em',
    ];

    protected $attributes = [
        'situacao' => self::SITUACAO_VIGENTE,
    ];

    protected $casts = [
        'numero' => 'integer',
        'vigente_desde' => 'date',
        'vigente_ate' => 'date',
        'validada_em' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    /** O ato cuja validacao produziu esta versao. */
    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
    }

    public function validadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validada_por');
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('situacao', self::SITUACAO_VIGENTE);
    }

    public function scopeHistorico(Builder $query): Builder
    {
        return $query->where('situacao', self::SITUACAO_HISTORICA);
    }

    public function getRotuloAttribute(): string
    {
        return 'V' . $this->numero;
    }
}
