<?php

namespace App\Models\Societario;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Minuta, assinado, registrado e anexo sao objetos DISTINTOS do mesmo ato.
 * Reenviar um papel NUNCA substitui: cria linha com `versao + 1` e a anterior
 * permanece como historico. O ativo de um papel e o de maior `versao`.
 */
class AtoDocumento extends Model
{
    use Auditable;

    protected $table = 'ato_documentos';

    public const PAPEL_MINUTA = 'minuta';
    public const PAPEL_ASSINADO = 'assinado';
    public const PAPEL_REGISTRADO = 'registrado';
    public const PAPEL_ANEXO = 'anexo';

    public const PAPEIS = [
        self::PAPEL_MINUTA,
        self::PAPEL_ASSINADO,
        self::PAPEL_REGISTRADO,
        self::PAPEL_ANEXO,
    ];

    public const ORIGEM_UPLOAD = 'upload';
    public const ORIGEM_GERADO = 'gerado';
    public const ORIGEM_IA = 'ia';

    public const ORIGENS = [self::ORIGEM_UPLOAD, self::ORIGEM_GERADO, self::ORIGEM_IA];

    protected $fillable = [
        'empresa_id',
        'ato_id',
        'papel',
        'documento_id',
        'arquivo',
        'nome_original',
        'mime',
        'tamanho',
        'hash_sha256',
        'versao',
        'origem',
        'uploaded_by',
    ];

    protected $attributes = [
        'versao' => 1,
        'origem' => self::ORIGEM_UPLOAD,
    ];

    protected $casts = [
        'tamanho' => 'integer',
        'versao' => 'integer',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
    }

    /** So para a minuta: o Word editavel E um Documento do modulo Documentos. */
    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function scopeDoPapel(Builder $query, string $papel): Builder
    {
        return $query->where('papel', $papel);
    }

    /** A versao mais recente de cada papel primeiro. */
    public function scopeMaisRecentesPrimeiro(Builder $query): Builder
    {
        return $query->orderByDesc('versao')->orderByDesc('id');
    }
}
