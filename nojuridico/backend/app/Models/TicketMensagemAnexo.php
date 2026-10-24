<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketMensagemAnexo extends Model
{
    protected $table = 'ticket_mensagem_anexos';

    protected $fillable = [
        'ticket_mensagem_id',
        'nome_original',
        'caminho',
        'tipo_mime',
        'tamanho',
    ];

    public function mensagem()
    {
        return $this->belongsTo(TicketMensagem::class, 'ticket_mensagem_id');
    }
}
