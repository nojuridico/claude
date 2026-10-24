<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PastaAcesso extends Model
{
    protected $table = 'pasta_acessos';

    protected $fillable = ['pasta_id', 'grupo_id', 'user_id'];

    public function pasta(): BelongsTo
    {
        return $this->belongsTo(Pasta::class);
    }

    public function grupo(): BelongsTo
    {
        return $this->belongsTo(Grupo::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
