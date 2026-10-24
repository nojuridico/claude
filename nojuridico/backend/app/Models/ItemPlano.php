<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemPlano extends Model
{
    protected $fillable = [
        'plano_id',
        'descricao',
    ];

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class);
    }
}
