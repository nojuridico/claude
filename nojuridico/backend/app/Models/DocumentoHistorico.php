<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoHistorico extends Model
{
    protected $table = 'documento_historico';

    protected $fillable = [
        'documento_id',
        'acao',
        'detalhes',
        'user_id',
        'user_nome',
    ];

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
