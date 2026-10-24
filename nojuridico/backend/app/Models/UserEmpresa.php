<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserEmpresa extends Model
{
    protected $fillable = [
        'user_id',
        'empresa_id',
        'is_owner',
        'grupo_id',
        'ativo',
        'notificacoes_ativas',
    ];

    protected function casts(): array
    {
        return [
            'is_owner' => 'boolean',
            'ativo' => 'boolean',
            'notificacoes_ativas' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function grupo(): BelongsTo
    {
        return $this->belongsTo(Grupo::class);
    }
}
