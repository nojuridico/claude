<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificacaoExtrajudicialAnexo extends Model
{
    protected $table = 'notificacao_extrajudicial_anexos';

    protected $fillable = [
        'notificacao_extrajudicial_id',
        'empresa_id',
        'tipo',
        'titulo',
        'nome_original',
        'caminho',
        'tipo_mime',
        'tamanho',
        'uploaded_by_id',
    ];

    public const TIPO_RESPOSTA_RECEBIDA = 'resposta_recebida';
    public const TIPO_CRONOGRAMA = 'cronograma';
    public const TIPO_EVIDENCIA_CUMPRIMENTO = 'evidencia_cumprimento';
    public const TIPO_COMPROVANTE = 'comprovante';
    public const TIPO_FOTO = 'foto';
    public const TIPO_OUTRO = 'outro';

    /**
     * Os tipos aceitos, em lista -- e daqui que a validacao da rota de upload
     * sai. Um `in:` escrito a mao no controller vira mentira na primeira vez
     * que alguem acrescentar um tipo aqui e esquecer de la.
     */
    public const TIPOS = [
        self::TIPO_RESPOSTA_RECEBIDA,
        self::TIPO_CRONOGRAMA,
        self::TIPO_EVIDENCIA_CUMPRIMENTO,
        self::TIPO_COMPROVANTE,
        self::TIPO_FOTO,
        self::TIPO_OUTRO,
    ];

    protected $casts = [
        'tamanho' => 'integer',
    ];

    public function notificacaoExtrajudicial(): BelongsTo
    {
        return $this->belongsTo(NotificacaoExtrajudicial::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }
}
