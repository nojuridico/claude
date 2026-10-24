<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModeloAdminCampo extends Model
{
    use HasFactory;

    protected $table = 'modelo_admin_campos';

    protected $fillable = [
        'modelo_admin_id',
        'variavel',
        'label',
        'texto_ajuda',
        'tipo',
        'mascara',
        'tamanho',
        'obrigatorio',
        'origem',
        'tabela_origem',
        'campo_origem',
        'papel_parte',
        'opcoes',
        'formula',
        'valor_padrao',
        'ordem',
    ];

    protected $casts = [
        'obrigatorio' => 'boolean',
        'opcoes' => 'array',
        'ordem' => 'integer',
    ];

    public function modeloAdmin(): BelongsTo
    {
        return $this->belongsTo(ModeloAdmin::class, 'modelo_admin_id');
    }
}
