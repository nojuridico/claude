<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketAnexo extends Model
{
    protected $table = 'ticket_anexos';

    protected $fillable = [
        'ticket_id',
        'nome_original',
        'caminho',
        'tipo_mime',
        'tamanho',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }
}
