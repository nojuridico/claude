<?php

namespace App\Models\Concerns;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Trait pro lado "marcavel" do vinculo polimorfico de tags (Ajustes 09/26,
 * item de prioridade especial -- ver App\Models\Tag). Aplicada em Documento,
 * Procuracao e NotificacaoExtrajudicial -- nesta ordem de importancia pro
 * cliente (slides 4/5/7 do pptx de comentarios).
 *
 * O nome do relacionamento polimorfico ('taggable') usa os apelidos curtos
 * do morph map explicito (App\Providers\AppServiceProvider::boot()), nao o
 * FQCN do model -- ver o comentario da migration `create_tags_table` pro
 * motivo.
 */
trait TemTags
{
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->withTimestamps();
    }
}
