<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Obrigacao extends Model
{
    protected $table = 'obrigacoes';

    protected $fillable = [
        'empresa_id',
        'documento_id',
        'descricao',
        'data_validade',
        'alerta_dias',
        'notificado',
        'concluido',
        'data_conclusao',
        'destinatarios_extras',
        'depende_de_obrigacao_id',
        'prazo_relativo_dias',
    ];

    protected $casts = [
        'alerta_dias' => 'array',
        'destinatarios_extras' => 'array',
        'data_validade' => 'date',
        'notificado' => 'boolean',
        'concluido' => 'boolean',
        'data_conclusao' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    /**
     * A obrigação base: a data desta obrigação é calculada a partir do
     * vencimento dela (`data_validade` + `prazo_relativo_dias`).
     */
    public function dependeDe(): BelongsTo
    {
        return $this->belongsTo(Obrigacao::class, 'depende_de_obrigacao_id');
    }

    /**
     * Obrigações cuja data depende diretamente desta.
     */
    public function dependentes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Obrigacao::class, 'depende_de_obrigacao_id');
    }

    public function isVinculada(): bool
    {
        return $this->depende_de_obrigacao_id !== null;
    }

    /**
     * Obrigação de prazo indeterminado — natureza contínua, sem data.
     *
     * Ela existe e é cobrada, só não vence: nada aqui pode tratá-la como
     * atrasada nem contar dias para um prazo que não existe.
     */
    public function isPrazoIndeterminado(): bool
    {
        return $this->data_validade === null;
    }

    /**
     * Verifica se a obrigação está vencida
     */
    public function isVencida(): bool
    {
        return $this->data_validade !== null && $this->data_validade->isPast();
    }

    /**
     * Verifica se a obrigação está próxima do vencimento
     */
    public function isProximaVencimento(int $dias = 30): bool
    {
        return $this->data_validade !== null
            && $this->data_validade->isBetween(now(), now()->addDays($dias));
    }

    /**
     * Dias restantes até o vencimento, ou null quando não há prazo.
     */
    public function getDiasRestantesAttribute(): ?int
    {
        if ($this->data_validade === null) {
            return null;
        }

        return (int) now()->diffInDays($this->data_validade, false);
    }
}
