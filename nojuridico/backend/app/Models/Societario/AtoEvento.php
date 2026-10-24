<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trilha de auditoria do ato societario -- append-only por design de dominio:
 * evento nunca e corrigido in-place, apenas complementado por um evento novo.
 * Ver booted() para o reforco em runtime e ::registrar() para a unica porta de
 * escrita. Mesmo desenho de NotificacaoExtrajudicialEvento.
 */
class AtoEvento extends Model
{
    protected $table = 'ato_eventos';

    public const UPDATED_AT = null;

    public const EVENTO_CRIADO = 'criado';
    public const EVENTO_TRANSICAO = 'transicao';
    public const EVENTO_CANCELADO = 'cancelado';
    public const EVENTO_DOCUMENTO_ANEXADO = 'documento_anexado';
    public const EVENTO_DOCUMENTO_REMOVIDO = 'documento_removido';
    public const EVENTO_MINUTA_VINCULADA = 'minuta_vinculada';
    public const EVENTO_ALTERACAO_REGISTRADA = 'alteracao_registrada';
    public const EVENTO_ALTERACAO_REMOVIDA = 'alteracao_removida';
    public const EVENTO_VALIDADO = 'validado';
    public const EVENTO_COMENTARIO = 'comentario';

    protected $fillable = [
        'ato_id',
        'empresa_id',
        'tipo_evento',
        'user_id',
        'de',
        'para',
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
                'Eventos de ato societário são append-only e não podem ser alterados.'
            );
        });

        static::deleting(function () {
            throw new \LogicException(
                'Eventos de ato societário são append-only e não podem ser excluídos.'
            );
        });
    }

    /**
     * Unica porta de escrita da trilha. O `empresa_id` vem sempre do ato -- nao
     * do request -- para a trilha nao poder ser gravada na empresa errada.
     */
    public static function registrar(
        AtoSocietario $ato,
        ?User $user = null,
        string $tipoEvento = self::EVENTO_COMENTARIO,
        ?string $de = null,
        ?string $para = null,
        ?string $descricao = null,
        ?array $dados = null
    ): self {
        return static::create([
            'ato_id' => $ato->id,
            'empresa_id' => $ato->empresa_id,
            'tipo_evento' => $tipoEvento,
            'user_id' => $user?->id,
            'de' => $de,
            'para' => $para,
            'descricao' => $descricao,
            'dados' => $dados,
        ]);
    }

    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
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
