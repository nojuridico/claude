<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contrato extends Model
{
    protected $table = 'contratos';

    protected $fillable = [
        'empresa_id',
        'modelo_id',
        'nome',
        'dados_preenchidos',
        'arquivo_gerado',
        'status',
        'observacoes',
        'created_by',
    ];

    protected $casts = [
        'dados_preenchidos' => 'array',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function modelo(): BelongsTo
    {
        return $this->belongsTo(Modelo::class);
    }

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Partes do contrato via tabela pivot
     */
    public function contratoPartes(): HasMany
    {
        return $this->hasMany(ContratoParte::class)->orderBy('ordem');
    }

    /**
     * Partes do contrato (relação many-to-many)
     */
    public function partes()
    {
        return $this->belongsToMany(Parte::class, 'contrato_partes')
            ->withPivot('papel', 'ordem')
            ->orderByPivot('ordem');
    }

    /**
     * Buscar parte por papel (PARTE_1, PARTE_2, etc)
     */
    public function getParte(string $papel): ?Parte
    {
        return $this->partes()->wherePivot('papel', $papel)->first();
    }

    /**
     * Aliases para compatibilidade - PARTE_1 é o contratante
     */
    public function getContratanteAttribute(): ?Parte
    {
        return $this->getParte('PARTE_1');
    }

    /**
     * Aliases para compatibilidade - PARTE_2 é o contratado
     */
    public function getContratadoAttribute(): ?Parte
    {
        return $this->getParte('PARTE_2');
    }

    /**
     * Obrigações do contrato
     */
    public function obrigacoes(): HasMany
    {
        return $this->hasMany(Obrigacao::class);
    }
}
