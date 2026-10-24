<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContratoParte extends Model
{
    protected $table = 'contrato_partes';

    protected $fillable = [
        'contrato_id',
        'parte_id',
        'papel',
        'ordem',
    ];

    protected $casts = [
        'ordem' => 'integer',
    ];

    // Papéis válidos
    public const PAPEIS = [
        'PARTE_1' => 'Parte 1',
        'PARTE_2' => 'Parte 2',
        'PARTE_3' => 'Parte 3',
        'PARTE_4' => 'Parte 4',
        'PARTE_5' => 'Parte 5',
        'PARTE_6' => 'Parte 6',
        'PARTE_7' => 'Parte 7',
        'PARTE_8' => 'Parte 8',
        'PARTE_9' => 'Parte 9',
        'PARTE_10' => 'Parte 10',
        'PARTE_11' => 'Parte 11',
        'PARTE_12' => 'Parte 12',
        'PARTE_13' => 'Parte 13',
        'PARTE_14' => 'Parte 14',
        'PARTE_15' => 'Parte 15',
    ];

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function parte(): BelongsTo
    {
        return $this->belongsTo(Parte::class);
    }
}
