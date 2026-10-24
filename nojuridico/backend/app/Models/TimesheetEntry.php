<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Carbon\Carbon;

class TimesheetEntry extends Model
{
    protected $fillable = [
        'demanda_id',
        'usuario_id',
        'inicio',
        'fim',
        'duracao_segundos',
        'fechado',
        'manual',
        'valor_hora_usado',
        'observacao',
    ];

    protected $casts = [
        'inicio' => 'datetime',
        'fim' => 'datetime',
        'duracao_segundos' => 'integer',
        'fechado' => 'boolean',
        'manual' => 'boolean',
        'valor_hora_usado' => 'decimal:2',
    ];

    public function demanda(): BelongsTo
    {
        return $this->belongsTo(Demanda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * Verifica se o timer está rodando
     */
    public function isRodando(): bool
    {
        return is_null($this->fim);
    }

    /**
     * Calcula duração e fecha o timer
     */
    public function parar(?string $clientTime = null, bool $fechado = true): void
    {
        $this->fim = $clientTime ? Carbon::parse($clientTime) : Carbon::now();
        $this->duracao_segundos = abs($this->inicio->diffInSeconds($this->fim));
        $this->fechado = $fechado;
        $this->save();
    }
}
