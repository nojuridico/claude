<?php

namespace App\Models\Societario;

use App\Models\Documento;
use App\Models\Empresa;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VINCULO, nao upload: o arquivo continua morando no ato (`ato_documentos`) ou
 * no modulo Documentos (`documentos`), e aqui so se registra "este papel
 * comprova esta obrigacao". Exatamente uma das duas FKs e preenchida.
 */
class ObrigacaoDocumento extends Model
{
    use Auditable;

    protected $table = 'obrigacao_documentos';

    protected $fillable = [
        'empresa_id',
        'obrigacao_id',
        'documento_id',
        'ato_documento_id',
        'titulo',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function obrigacao(): BelongsTo
    {
        return $this->belongsTo(ObrigacaoSocietaria::class, 'obrigacao_id');
    }

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function atoDocumento(): BelongsTo
    {
        return $this->belongsTo(AtoDocumento::class, 'ato_documento_id');
    }
}
