<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrige o defeito da fila unica de `documentos:extrair-textos`: antes,
 * `TextoDocumentoService::precisaOcr()` reparseava o PDF inteiro A CADA
 * EXECUCAO (a cada minuto) so para decidir se um documento pendente
 * precisava de OCR -- CPU jogada fora, e sem gravar a decisao nenhures o
 * mesmo documento escaneado era reclassificado indefinidamente enquanto
 * esperava a vez (limite-ocr por execucao).
 *
 * `precisa_ocr` persiste essa classificacao (feita UMA vez, dentro da
 * propria tentativa de extracao nativa -- ver
 * `TextoDocumentoService::extrairDePdf()`): a partir dela, o comando monta
 * DUAS filas independentes por uma unica coluna, sem reparseamento algum:
 *   - fila NATIVA: status=pendente AND precisa_ocr=false (+ backfill sem linha)
 *   - fila de OCR: status=pendente AND precisa_ocr=true
 *
 * Indice composto (status, precisa_ocr) pela mesma razao de todo indice
 * desta casa: serve exatamente a consulta que cada fila faz (`WHERE status
 * = ? AND precisa_ocr = ? ORDER BY id LIMIT ?`), com id como chave primaria
 * ja ordenavel sem coluna extra no indice.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('documento_textos', function (Blueprint $table) {
            $table->boolean('precisa_ocr')->default(false)->after('status');
            $table->index(['status', 'precisa_ocr']);
        });
    }

    public function down(): void
    {
        Schema::table('documento_textos', function (Blueprint $table) {
            $table->dropIndex(['status', 'precisa_ocr']);
            $table->dropColumn('precisa_ocr');
        });
    }
};
