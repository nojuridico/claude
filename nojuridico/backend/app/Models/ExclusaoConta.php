<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExclusaoConta extends Model
{
    protected $table = 'exclusoes_conta';

    protected $fillable = [
        'user_id',
        'solicitado_em',
        'executado_em',
        'ip_address',
        'origem',
        'codigo',
        'codigo_expira_em',
        'tentativas',
    ];

    protected $casts = [
        'solicitado_em' => 'datetime',
        'executado_em' => 'datetime',
        'codigo_expira_em' => 'datetime',
    ];

    protected $hidden = ['codigo'];

    public function codigoExpirou(): bool
    {
        return $this->codigo_expira_em === null || $this->codigo_expira_em->isPast();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
