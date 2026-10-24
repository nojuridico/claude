<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Tag transversal por empresa (Ajustes 09/26 -- pedido de prioridade
 * especial do cliente nos slides 4/5/7: tags "em quase todos os itens").
 *
 * Decisao do dono do produto: sistema NOVO, em paralelo a "Categorias de
 * Operação" (OperacaoCategoria), que continua existindo sem alteração --
 * NÃO migre nem remova categorias por causa disto.
 */
class Tag extends Model
{
    protected $fillable = [
        'empresa_id',
        'nome',
        'cor',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function documentos(): MorphToMany
    {
        return $this->morphedByMany(Documento::class, 'taggable');
    }

    public function procuracoes(): MorphToMany
    {
        return $this->morphedByMany(Procuracao::class, 'taggable');
    }

    public function notificacoesExtrajudiciais(): MorphToMany
    {
        return $this->morphedByMany(NotificacaoExtrajudicial::class, 'taggable');
    }
}
