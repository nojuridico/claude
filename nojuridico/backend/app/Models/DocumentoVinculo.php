<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentoVinculo extends Model
{
    protected $table = 'documento_vinculos';

    protected $fillable = [
        'documento_id',
        'documento_vinculado_id',
        'tipo_vinculo',
        'observacao',
    ];

    public function documento()
    {
        return $this->belongsTo(Documento::class, 'documento_id');
    }

    public function documentoVinculado()
    {
        return $this->belongsTo(Documento::class, 'documento_vinculado_id');
    }
}
