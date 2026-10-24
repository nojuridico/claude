<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trilha de auditoria de uma NotificacaoExtrajudicial -- append-only por
 * design de dominio: eventos nunca sao corrigidos in-place, apenas
 * complementados por um evento novo. Ver booted() abaixo pro reforco em
 * runtime, e NotificacaoExtrajudicial::registrarEvento() pra unica porta
 * de entrada de escrita.
 */
class NotificacaoExtrajudicialEvento extends Model
{
    protected $table = 'notificacao_extrajudicial_eventos';

    public const UPDATED_AT = null;

    protected $fillable = [
        'notificacao_extrajudicial_id',
        'empresa_id',
        'tipo_evento',
        'user_id',
        'descricao',
        'dados_antes',
        'dados_depois',
    ];

    protected $casts = [
        'dados_antes' => 'array',
        'dados_depois' => 'array',
        'created_at' => 'datetime',
    ];

    public const EVENTO_GERADA = 'gerada';
    public const EVENTO_ENVIADA = 'enviada';
    public const EVENTO_ENTREGUE = 'entregue';
    public const EVENTO_ABERTA = 'aberta';
    public const EVENTO_ERRO = 'erro';
    public const EVENTO_REENVIADA = 'reenviada';
    public const EVENTO_RETORNO_REGISTRADO = 'retorno_registrado';
    public const EVENTO_CUMPRIMENTO_REGISTRADO = 'cumprimento_registrado';
    public const EVENTO_RESPONSAVEL_ATRIBUIDO = 'responsavel_atribuido';
    public const EVENTO_ENCERRADA = 'encerrada';
    public const EVENTO_COMENTARIO = 'comentario';
    public const EVENTO_ANEXO_ADICIONADO = 'anexo_adicionado';
    public const EVENTO_ANEXO_REMOVIDO = 'anexo_removido';

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \RuntimeException(
                'Eventos de notificação extrajudicial são append-only e não podem ser alterados.'
            );
        });

        static::deleting(function () {
            throw new \RuntimeException(
                'Eventos de notificação extrajudicial são append-only e não podem ser excluídos.'
            );
        });
    }

    public function notificacaoExtrajudicial(): BelongsTo
    {
        return $this->belongsTo(NotificacaoExtrajudicial::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
