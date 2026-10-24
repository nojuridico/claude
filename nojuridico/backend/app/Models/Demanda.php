<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Demanda extends Model
{
    protected $fillable = [
        'usuario_id',
        'empresa_id',
        'titulo',
        'descricao',
        'categoria',
        'status',
        'prioridade',
        'tempo_total_segundos',
        'valor_hora',
        'data_prazo',
        'concluida_em',
    ];

    protected $casts = [
        'data_prazo' => 'date',
        'concluida_em' => 'datetime',
        'tempo_total_segundos' => 'integer',
        'valor_hora' => 'decimal:2',
    ];

    // Status constants
    const STATUS_PENDENTE = 'pendente';
    const STATUS_EM_PROGRESSO = 'em_progresso';
    const STATUS_CONCLUIDA = 'concluida';
    const STATUS_CANCELADA = 'cancelada';

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function timesheetEntries(): HasMany
    {
        return $this->hasMany(TimesheetEntry::class);
    }

    /**
     * Formata tempo total em HH:MM:SS
     */
    public function tempoFormatado(): string
    {
        $total = $this->tempo_total_segundos;
        $h = floor($total / 3600);
        $m = floor(($total % 3600) / 60);
        $s = $total % 60;
        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }

    /**
     * Verifica se tem timer rodando
     */
    public function isEmProgresso(): bool
    {
        return $this->status === self::STATUS_EM_PROGRESSO;
    }

    /**
     * Recalcula tempo total a partir das entries
     */
    public function recalcularTempo(): void
    {
        $total = $this->timesheetEntries()
            ->whereNotNull('fim')
            ->sum('duracao_segundos');
        $this->update(['tempo_total_segundos' => $total]);
    }
}
