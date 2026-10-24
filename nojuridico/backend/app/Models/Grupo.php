<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Grupo extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome',
        'descricao',
        'ativo',
        'empresa_id',
    ];

    protected $casts = [
        'ativo' => 'boolean',
    ];

    public function habilidades()
    {
        return $this->belongsToMany(Habilidade::class, 'grupo_habilidades');
    }

    public function userEmpresas()
    {
        return $this->hasMany(UserEmpresa::class);
    }
}
