<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModeloAdminCategoria extends Model
{
    use HasFactory;

    protected $table = 'modelo_admin_categorias';

    protected $fillable = [
        'nome',
        'descricao',
        'ativa',
        'created_by',
    ];

    protected $casts = [
        'ativa' => 'boolean',
    ];

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function modelos(): HasMany
    {
        return $this->hasMany(ModeloAdmin::class, 'categoria', 'nome');
    }

    /**
     * Resolve o id da categoria a partir do nome, comparando sem caixa —
     * mesma regra do backfill da migration 2026_08_29_110001 — criando a
     * categoria se ainda nao existir. Nome nulo ou vazio devolve null.
     *
     * Reutilizado por `ModeloAdminController::store` e `::update`, para que
     * `categoria_id` nunca fique orfao do varchar `categoria` que o form
     * ainda envia.
     */
    public static function idParaNome(?string $nome): ?int
    {
        $nome = trim((string) $nome);

        if ($nome === '') {
            return null;
        }

        $id = static::whereRaw('LOWER(nome) = LOWER(?)', [$nome])->value('id');

        if (!$id) {
            $id = static::create(['nome' => $nome, 'ativa' => true])->id;
        }

        return $id;
    }
}
