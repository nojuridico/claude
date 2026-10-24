<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModeloCampo extends Model
{
    use HasFactory;

    protected $fillable = [
        'empresa_id',
        'modelo_id',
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

    // Relacionamentos
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function modelo(): BelongsTo
    {
        return $this->belongsTo(Modelo::class);
    }

    // Helpers
    public function isOrigemSistema(): bool
    {
        return $this->origem === 'sistema';
    }

    public function isOrigemAvulsa(): bool
    {
        return $this->origem === 'avulsa';
    }

    /**
     * Tipos cuja definicao depende de uma lista de opcoes (coluna `opcoes`).
     */
    public function precisaDeOpcoes(): bool
    {
        return in_array($this->tipo, ['select', 'multiselect', 'radio'], true);
    }

    public function isCalculado(): bool
    {
        return $this->tipo === 'calculado';
    }

    public function isPercentual(): bool
    {
        return $this->tipo === 'percentual';
    }
}
