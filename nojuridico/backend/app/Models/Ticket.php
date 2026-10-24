<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $fillable = [
        'empresa_id',
        'user_id',
        'setor_id',
        'titulo',
        'descricao',
        'status',
        'prioridade',
        'tipo',
    ];

    // Tipos de ticket
    public const TIPO_SUPORTE_TECNICO = 'suporte_tecnico';
    public const TIPO_SUPORTE_JURIDICO = 'suporte_juridico';

    public static function getTiposOptions(): array
    {
        return [
            self::TIPO_SUPORTE_TECNICO => 'Suporte Técnico',
            self::TIPO_SUPORTE_JURIDICO => 'Suporte Jurídico',
        ];
    }

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function empresa()
    {
        return $this->belongsTo(Empresa::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function setor()
    {
        return $this->belongsTo(Setor::class);
    }

    public function mensagens()
    {
        return $this->hasMany(TicketMensagem::class)->orderBy('created_at', 'asc');
    }

    public function ultimaMensagem()
    {
        return $this->hasOne(TicketMensagem::class)->latestOfMany();
    }

    public function anexos()
    {
        return $this->hasMany(TicketAnexo::class);
    }
}
