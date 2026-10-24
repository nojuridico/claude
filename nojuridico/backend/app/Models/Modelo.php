<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Modelo extends Model
{
    use HasFactory;

    protected $fillable = [
        'empresa_id',
        'modelo_admin_id',
        'origem_versao',
        'nome',
        'categoria',
        'descricao',
        'partes_labels',
        'arquivo_docx',
        'tamanho_bytes',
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

    protected $appends = [
        'desatualizado',
    ];

    // Relacionamentos
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function modeloAdmin(): BelongsTo
    {
        return $this->belongsTo(ModeloAdmin::class, 'modelo_admin_id');
    }

    /**
     * A biblioteca tem versao mais nova que a copiada.
     *
     * E aviso, nunca atualizacao automatica: sobrescrever um modelo que o
     * cliente adaptou destruiria trabalho dele.
     */
    public function getDesatualizadoAttribute(): bool
    {
        if ($this->modelo_admin_id === null || $this->origem_versao === null) {
            return false;
        }

        return $this->modeloAdmin?->versao !== null
            && $this->modeloAdmin->versao !== $this->origem_versao;
    }

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function campos(): HasMany
    {
        return $this->hasMany(ModeloCampo::class)->orderBy('ordem');
    }

    // Scopes
    public function scopeAtivo($query)
    {
        return $query->where('ativo', true);
    }

    public function scopeDaEmpresa($query, $empresaId)
    {
        return $query->where('empresa_id', $empresaId);
    }
}
