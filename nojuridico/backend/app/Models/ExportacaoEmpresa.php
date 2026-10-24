<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExportacaoEmpresa extends Model
{
    protected $table = 'exportacoes_empresas';

    protected $fillable = [
        'empresa_id',
        'status',
        'caminho_arquivo',
        'nome_arquivo',
        'mensagem_erro',
        'concluido_em',
    ];

    protected $casts = [
        'concluido_em' => 'datetime',
    ];

    public function empresa()
    {
        return $this->belongsTo(Empresa::class);
    }
}
