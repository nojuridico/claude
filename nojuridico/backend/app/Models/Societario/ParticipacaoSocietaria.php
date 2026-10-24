<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\Parte;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro temporal do quadro societario. Linha encerrada nao e apagada nem
 * editada: ganha `data_fim`, `status = encerrada` e `ato_encerramento_id`. E o
 * que permite reconstruir a posicao numa data passada.
 */
class ParticipacaoSocietaria extends Model
{
    use Auditable;

    protected $table = 'participacoes_societarias';

    public const STATUS_VIGENTE = 'vigente';
    public const STATUS_ENCERRADA = 'encerrada';

    public const STATUS = [self::STATUS_VIGENTE, self::STATUS_ENCERRADA];

    /** Tolerancia do fechamento do quadro em 100,0000%. */
    public const TOLERANCIA_PERCENTUAL = 0.01;

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'socio_parte_id',
        'percentual',
        'quantidade_quotas',
        'valor_participacao',
        'data_inicio',
        'data_fim',
        'ato_origem_id',
        'ato_encerramento_id',
        'status',
        'observacoes',
    ];

    protected $attributes = [
        'status' => self::STATUS_VIGENTE,
    ];

    protected $casts = [
        'percentual' => 'decimal:4',
        'quantidade_quotas' => 'integer',
        'valor_participacao' => 'decimal:2',
        'data_inicio' => 'date',
        'data_fim' => 'date',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    /** O socio pode ser PF ou PJ -- inclusive a Parte de outra Sociedade. */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Parte::class, 'socio_parte_id');
    }

    public function atoOrigem(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_origem_id');
    }

    public function atoEncerramento(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_encerramento_id');
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VIGENTE);
    }

    public function scopeHistorico(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ENCERRADA);
    }

    public function estaVigente(): bool
    {
        return $this->status === self::STATUS_VIGENTE;
    }
}
