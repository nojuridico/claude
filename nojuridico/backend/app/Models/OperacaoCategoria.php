<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperacaoCategoria extends Model
{
    protected $table = 'operacao_categorias';

    protected $fillable = [
        'empresa_id',
        'nome',
    ];

    /**
     * Empresa dona da categoria
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
