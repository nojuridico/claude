<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModeloAdmin extends Model
{
    use HasFactory;

    protected $table = 'modelos_admin';

    protected $fillable = [
        'nome',
        'categoria',
        'categoria_id',
        'descricao',
        'partes_labels',
        'arquivo_docx',
        'tipo_template',
        'conteudo_html',
        'versao',
        'ativo',
        'created_by',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'partes_labels' => 'array',
    ];

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function categoriaRel(): BelongsTo
    {
        return $this->belongsTo(ModeloAdminCategoria::class, 'categoria_id');
    }

    public function campos(): HasMany
    {
        return $this->hasMany(ModeloAdminCampo::class)->orderBy('ordem');
    }

    public function copias(): HasMany
    {
        return $this->hasMany(Modelo::class, 'modelo_admin_id');
    }

    public function scopeAtivo($query)
    {
        return $query->where('ativo', true);
    }
}
