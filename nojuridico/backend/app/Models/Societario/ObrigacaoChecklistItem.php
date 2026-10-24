<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um passo concreto da obrigacao. Nasce do template por tipo em
 * `config('societario.checklists')`, mas vira linha de verdade: a partir da
 * criacao a lista pertence a obrigacao, e mudar o config nao mexe no que ja
 * esta em andamento.
 */
class ObrigacaoChecklistItem extends Model
{
    use Auditable;

    protected $table = 'obrigacao_checklist_itens';

    protected $fillable = [
        'empresa_id',
        'obrigacao_id',
        'ordem',
        'descricao',
        'concluido',
        'concluido_por',
        'concluido_em',
    ];

    protected $attributes = [
        'ordem' => 1,
        'concluido' => false,
    ];

    protected $casts = [
        'ordem' => 'integer',
        'concluido' => 'boolean',
        'concluido_em' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function obrigacao(): BelongsTo
    {
        return $this->belongsTo(ObrigacaoSocietaria::class, 'obrigacao_id');
    }

    public function concluidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'concluido_por');
    }

    public function scopePendentes(Builder $query): Builder
    {
        return $query->where('concluido', false);
    }
}
