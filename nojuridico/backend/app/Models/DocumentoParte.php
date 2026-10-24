<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoParte extends Model
{
    protected $fillable = [
        'documento_id',
        'parte_id',
        'papel',
    ];

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function parte(): BelongsTo
    {
        return $this->belongsTo(Parte::class);
    }
}
