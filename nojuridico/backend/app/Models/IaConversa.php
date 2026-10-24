<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma conversa de chat com a IA. Pertence ao usuario que a iniciou, nao a
 * empresa: colega da mesma empresa nao pode ver o historico de outro (chat
 * pode falar de contrato sigiloso). Toda consulta filtra por `user_id`.
 */
class IaConversa extends Model
{
    protected $table = 'ia_conversas';

    protected $fillable = ['empresa_id', 'user_id', 'titulo'];

    public function mensagens(): HasMany
    {
        return $this->hasMany(IaMensagem::class, 'conversa_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
