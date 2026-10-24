<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoAssinatura extends Model
{
    protected $table = 'documento_assinaturas';

    protected $fillable = [
        'documento_id',
        'provider',                 // clicksign | zapsign | docusign
        'provider_envelope_id',     // ID generico do envelope no provedor
        'provider_document_id',     // ID generico do documento no provedor
        'clicksign_envelope_id',    // legado (mantido por compat)
        'clicksign_document_id',    // legado (mantido por compat)
        'status',
        'enviado_em',
        'assinado_em',
        'signatarios',
        'erro_mensagem',
    ];

    public const PROVIDER_CLICKSIGN = 'clicksign';
    public const PROVIDER_ZAPSIGN = 'zapsign';
    public const PROVIDER_DOCUSIGN = 'docusign';

    protected $casts = [
        'enviado_em' => 'datetime',
        'assinado_em' => 'datetime',
        'signatarios' => 'array',
    ];

    // Status possíveis
    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_ENVIADO = 'enviado';
    public const STATUS_ASSINADO = 'assinado';
    public const STATUS_CANCELADO = 'cancelado';
    public const STATUS_ERRO = 'erro';

    /**
     * Documento vinculado
     */
    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    /**
     * Verifica se está pendente
     */
    public function isPendente(): bool
    {
        return $this->status === self::STATUS_PENDENTE;
    }

    /**
     * Verifica se foi enviado para assinatura
     */
    public function isEnviado(): bool
    {
        return $this->status === self::STATUS_ENVIADO;
    }

    /**
     * Verifica se foi assinado
     */
    public function isAssinado(): bool
    {
        return $this->status === self::STATUS_ASSINADO;
    }
}
