<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailVerificacao extends Model
{
    protected $table = 'email_verificacoes';

    protected $fillable = ['user_id', 'token', 'codigo', 'expira_em', 'tentativas'];

    protected $casts = [
        'expira_em' => 'datetime',
        'tentativas' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function expirou(): bool
    {
        return $this->expira_em->isPast();
    }
}
