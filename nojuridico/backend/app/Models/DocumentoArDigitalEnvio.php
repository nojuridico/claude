<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoArDigitalEnvio extends Model
{
    protected $table = 'documento_ar_digital_envios';

    protected $fillable = [
        'documento_id',
        'empresa_id',
        'identificador_cliente',
        'assunto',
        'corpo',
        'status',
        'enviado_em',
        'destinatarios',
        'anexos_extra',
        'prazo_retorno',
        'prazo_alerta_enviado',
        'resposta_bruta',
        'erro_mensagem',
    ];

    protected $casts = [
        'enviado_em' => 'datetime',
        'destinatarios' => 'array',
        'anexos_extra' => 'array',
        'prazo_retorno' => 'date',
        'prazo_alerta_enviado' => 'boolean',
        'resposta_bruta' => 'array',
    ];

    public const STATUS_ENVIADO = 'enviado';
    public const STATUS_ENTREGUE = 'entregue';
    public const STATUS_VISUALIZADO = 'visualizado';
    public const STATUS_ERRO = 'erro';
    public const STATUS_CANCELADO = 'cancelado';

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function recalcularStatusGeral(): void
    {
        $dests = $this->destinatarios ?? [];
        if (empty($dests)) {
            return;
        }

        $statuses = array_column($dests, 'status');
        if (in_array(self::STATUS_ERRO, $statuses, true)) {
            $this->status = self::STATUS_ERRO;
        } elseif (count(array_filter($statuses, fn ($s) => $s === self::STATUS_VISUALIZADO)) === count($statuses)) {
            $this->status = self::STATUS_VISUALIZADO;
        } elseif (count(array_filter($statuses, fn ($s) => in_array($s, [self::STATUS_ENTREGUE, self::STATUS_VISUALIZADO], true))) === count($statuses)) {
            $this->status = self::STATUS_ENTREGUE;
        } else {
            $this->status = self::STATUS_ENVIADO;
        }

        $this->save();
    }

    /**
     * Prazo definido, ja vencido e ao menos um destinatario ainda nao visualizou.
     */
    public function estaComPrazoVencido(): bool
    {
        if (!$this->prazo_retorno || $this->status === self::STATUS_VISUALIZADO) {
            return false;
        }

        return $this->prazo_retorno->endOfDay()->isPast();
    }
}
