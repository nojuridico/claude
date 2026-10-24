<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trilha de auditoria da obrigacao societaria -- append-only por design de
 * dominio: evento nunca e corrigido in-place, apenas complementado por um
 * evento novo. Ver booted() para o reforco em runtime e ::registrar() para a
 * unica porta de escrita. Mesmo desenho de AtoEvento.
 *
 * Nao usa Auditable: auditar a auditoria seria gravar duas vezes o mesmo fato.
 */
class ObrigacaoEvento extends Model
{
    protected $table = 'obrigacao_eventos';

    public const UPDATED_AT = null;

    public const EVENTO_CRIADA = 'criada';
    public const EVENTO_ATUALIZADA = 'atualizada';
    public const EVENTO_STATUS_ALTERADO = 'status_alterado';
    public const EVENTO_CHECKLIST_ITEM_CONCLUIDO = 'checklist_item_concluido';
    public const EVENTO_CHECKLIST_ITEM_REABERTO = 'checklist_item_reaberto';
    public const EVENTO_CHECKLIST_ALTERADO = 'checklist_alterado';
    public const EVENTO_RESPONSAVEL_ALTERADO = 'responsavel_alterado';
    public const EVENTO_ATO_VINCULADO = 'ato_vinculado';
    public const EVENTO_ATO_CONCLUIDO = 'ato_concluido';
    public const EVENTO_DOCUMENTO_VINCULADO = 'documento_vinculado';
    public const EVENTO_DOCUMENTO_REMOVIDO = 'documento_removido';
    public const EVENTO_CONCLUIDA = 'concluida';
    public const EVENTO_CANCELADA = 'cancelada';
    public const EVENTO_COMENTARIO = 'comentario';

    protected $fillable = [
        'obrigacao_id',
        'empresa_id',
        'tipo_evento',
        'user_id',
        'descricao',
        'dados',
    ];

    protected $casts = [
        'dados' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException(
                'Eventos de obrigação societária são append-only e não podem ser alterados.'
            );
        });

        static::deleting(function () {
            throw new \LogicException(
                'Eventos de obrigação societária são append-only e não podem ser excluídos.'
            );
        });
    }

    /**
     * Unica porta de escrita da trilha. O `empresa_id` vem sempre da obrigacao
     * -- nao do request -- para a trilha nao poder ser gravada na empresa errada.
     */
    public static function registrar(
        ObrigacaoSocietaria $obrigacao,
        ?User $user = null,
        string $tipoEvento = self::EVENTO_COMENTARIO,
        ?string $descricao = null,
        ?array $dados = null
    ): self {
        return static::create([
            'obrigacao_id' => $obrigacao->id,
            'empresa_id' => $obrigacao->empresa_id,
            'tipo_evento' => $tipoEvento,
            'user_id' => $user?->id,
            'descricao' => $descricao,
            'dados' => $dados,
        ]);
    }

    public function obrigacao(): BelongsTo
    {
        return $this->belongsTo(ObrigacaoSocietaria::class, 'obrigacao_id');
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
