<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoValor extends Model
{
    protected $table = 'documento_valores';

    protected $fillable = [
        'documento_id',
        'campo_nome',
        'campo_valor',
    ];

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }
}
