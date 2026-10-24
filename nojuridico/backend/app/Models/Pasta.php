<?php

namespace App\Models;

use App\Models\Concerns\RespeitaPastaSigilosa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pasta extends Model
{
    use RespeitaPastaSigilosa;

    protected $fillable = [
        'empresa_id',
        'pasta_pai_id',
        'nome',
        'cor',
        'ordem',
        'sigilosa',
    ];

    protected $casts = [
        'sigilosa' => 'boolean',
    ];

    public function acessos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PastaAcesso::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Pasta::class, 'pasta_pai_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Pasta::class, 'pasta_pai_id')->orderBy('ordem')->orderBy('nome');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(Documento::class);
    }

    /**
     * Retorna todas as pastas filhas recursivamente
     */
    public function allChildren(): HasMany
    {
        return $this->children()->with('allChildren');
    }
}
