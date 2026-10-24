<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketMensagem extends Model
{
    protected $table = 'ticket_mensagens';

    protected $fillable = [
        'ticket_id',
        'user_id',
        'mensagem',
        'is_admin',
    ];

    protected $casts = [
        'is_admin' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function anexos()
    {
        return $this->hasMany(TicketMensagemAnexo::class, 'ticket_mensagem_id');
    }
}
