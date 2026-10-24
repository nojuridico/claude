<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O texto extraido do arquivo ATUAL de um `Documento` -- Camada 0 da IA que
 * le e busca dentro dos documentos (spec `2026-09-22-ia-busca-em-documentos.md`).
 *
 * Uma linha por documento (`documento_id` unique): quando o arquivo/conteudo
 * muda, `TextoDocumentoService::marcarPendente()` volta esta MESMA linha para
 * `pendente` -- nao cria outra. Historico de versao do arquivo nao mora
 * aqui, mora em `documentos.versao` e nos historicos do documento.
 *
 * Quem grava e le esta tabela e sempre `TextoDocumentoService` (extracao) e
 * as partes C/D (leitura para responder/buscar) -- e ambas passam por
 * `Documento`, que tem o global scope `PastaSigilosaScope`. Nao ha rota que
 * devolva `texto` direto: texto de documento que a pessoa nao pode ver nao
 * pode chegar ao modelo.
 */
class DocumentoTexto extends Model
{
    protected $table = 'documento_textos';

    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_PRONTO = 'pronto';
    public const STATUS_SEM_TEXTO = 'sem_texto';
    public const STATUS_FALHOU = 'falhou';

    public const METODO_HTML = 'html';
    public const METODO_DOCX = 'docx';
    public const METODO_PDF_TEXTO = 'pdf_texto';
    public const METODO_OCR_IA = 'ocr_ia';
    // OCR local no proprio servidor (PP-OCRv6/PaddlePaddle) -- motor padrao
    // desde a decisao do dono do produto (config/documentos.php, `ocr.motor`).
    // NAO passa pelo IaExecutor: nao e chamada de IA, e um processo Python
    // local (ver TextoDocumentoService::extrairComOcrLocal).
    public const METODO_OCR_LOCAL = 'ocr_local';

    protected $fillable = [
        'documento_id',
        'empresa_id',
        'texto',
        'metodo',
        'status',
        // Classificacao persistida (fila NATIVA x fila de OCR, ver
        // TextoDocumentoService::extrairDePdf() e o comando
        // ExtrairTextosDosDocumentos) -- substitui o antigo precisaOcr(),
        // que reparseava o PDF a cada execucao do comando so para decidir a
        // mesma coisa de novo.
        'precisa_ocr',
        'erro',
        'hash_origem',
        'paginas',
        'tokens_estimados',
        'extraido_em',
    ];

    protected $casts = [
        'extraido_em' => 'datetime',
        'paginas' => 'integer',
        'tokens_estimados' => 'integer',
        'precisa_ocr' => 'boolean',
    ];

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
