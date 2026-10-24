<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma mensagem (do usuario ou da IA) dentro de uma IaConversa.
 */
class IaMensagem extends Model
{
    protected $table = 'ia_mensagens';

    protected $fillable = ['conversa_id', 'papel', 'conteudo', 'ia_consumo_id', 'fontes', 'fontes_documentos'];

    /**
     * `fontes`: nomes das ferramentas de consulta (ver
     * app/Services/Ia/Ferramentas) que a IA usou para montar esta mensagem.
     * Cast pra array pra quem consome o JSON nao precisar decodificar na
     * mao. Fica `null` (nao `[]`) quando a coluna esta vazia -- mensagem de
     * usuario, mensagem antiga (antes desta coluna existir) ou resposta que
     * o modelo deu sem consultar nada; quem le confere com `!empty()`.
     *
     * `fontes_documentos`: `[{"id": int, "titulo": string}, ...]` dos
     * documentos que `buscar_em_documentos`/`ler_documento` (Camada 2, spec
     * `2026-09-22-ia-busca-em-documentos.md`) referenciaram para montar
     * ESTA mensagem -- ver `IaChatController::enviarMensagem`. Tambem
     * `null` (nao `[]`) fora desse caso.
     */
    protected $casts = [
        'fontes' => 'array',
        'fontes_documentos' => 'array',
    ];

    public function conversa(): BelongsTo
    {
        return $this->belongsTo(IaConversa::class, 'conversa_id');
    }

    public function consumo(): BelongsTo
    {
        return $this->belongsTo(IaConsumo::class, 'ia_consumo_id');
    }
}
