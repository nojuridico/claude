<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertidaoCategoria extends Model
{
    protected $table = 'certidao_categorias';

    protected $fillable = [
        'empresa_id',
        'nome',
        'ativa',
        // C1 da spec de certidoes v3 -- `certidao_categorias` vira o
        // catalogo de TIPOS. Colunas novas, tabela e nome antigos.
        'validade_padrao_dias',
        // Janela de "vencendo" do tipo; null = padrao do sistema.
        'aviso_vencimento_dias',
        'exigida',
        'esfera',
        'ordem',
        'palavras_chave',
        'descricao',
    ];

    protected $casts = [
        'ativa' => 'boolean',
        'exigida' => 'boolean',
        'validade_padrao_dias' => 'integer',
        'aviso_vencimento_dias' => 'integer',
        'ordem' => 'integer',
        'palavras_chave' => 'array',
    ];

    /**
     * Empresa dona da categoria
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Certidões desta categoria
     */
    public function certidoes(): HasMany
    {
        return $this->hasMany(Certidao::class, 'categoria_id');
    }
}
