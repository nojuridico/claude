<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Camada 0 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): o texto de CADA documento,
 * extraido uma vez e guardado aqui -- para a busca FULLTEXT entre varios
 * documentos (fatia D) e para a leitura integral de um documento so (fatia
 * C) nao dependerem de reextrair nada na hora da pergunta.
 *
 * Uma linha por documento (`documento_id` unique) -- o arquivo ATUAL, nao
 * historico de versoes. `empresa_id` e desnormalizado de proposito: a busca
 * entre documentos (fatia D) filtra por empresa ANTES de tocar no texto, e
 * isso so e uma query direta (sem join em `documentos`) se a coluna estiver
 * aqui tambem -- e o mesmo raciocinio de outras tabelas do projeto
 * (`ato_documentos`, `obrigacao_documentos`) que carregam `empresa_id` alem
 * da FK para o dono real.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('documento_textos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->unique()->constrained('documentos')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();

            // LONGTEXT: documento de centenas de paginas cabe (o contexto de
            // 1.050.000 tokens do Luna e o que permite ler o documento
            // inteiro de uma vez -- ver decisao central da spec). Marcadores
            // `[[PAGINA n]]` dentro do texto quando a origem tem paginas.
            $table->longText('texto')->nullable();

            // html | docx | pdf_texto | ocr_ia -- de onde o texto veio.
            $table->string('metodo', 20)->nullable();

            // pendente | pronto | sem_texto | falhou
            $table->string('status', 20)->default('pendente');

            // Motivo legivel quando status = falhou/sem_texto -- nunca so um
            // stacktrace: quem le isso (painel, fatia C/D) precisa mostrar
            // pro usuario POR QUE nao ha texto.
            $table->text('erro')->nullable();

            // sha256 do arquivo (ou do conteudo_html, quando a origem e o
            // editor) -- extrair() e idempotente por aqui: arquivo/conteudo
            // que nao mudou nao reextrai nem re-aciona o OCR.
            $table->string('hash_origem', 64)->nullable();

            $table->unsignedInteger('paginas')->nullable();

            // ceil(mb_strlen(texto) / 4) -- estimativa grosseira, so para o
            // painel e para decidir se um documento cabe inteiro no contexto
            // sem gastar tokenizer de verdade.
            $table->unsignedInteger('tokens_estimados')->nullable();

            $table->timestamp('extraido_em')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'status']);
        });

        // FULLTEXT nao tem metodo dedicado consistente em todas as versoes
        // do Blueprint para MySQL/MariaDB neste projeto (ver ausencia de uso
        // em qualquer outra migration da casa) -- SQL puro e o jeito direto
        // e sem depender de doctrine/dbal (nao instalado, ver migration de
        // `tags`).
        DB::statement('ALTER TABLE documento_textos ADD FULLTEXT documento_textos_texto_fulltext (texto)');
    }

    public function down(): void
    {
        Schema::dropIfExists('documento_textos');
    }
};
