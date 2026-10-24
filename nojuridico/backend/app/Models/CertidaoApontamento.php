<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertidaoApontamento extends Model
{
    protected $table = 'certidao_apontamentos';

    protected $fillable = [
        'empresa_id',
        'certidao_id',
        'nome',
        'descricao_apontamento',
        'gravidade',
    ];

    /**
     * Empresa dona do apontamento
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Certidão associada
     */
    public function certidao(): BelongsTo
    {
        return $this->belongsTo(Certidao::class, 'certidao_id');
    }
}
