<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `fontes_documentos`: metadado (id + título) dos documentos que as
     * ferramentas `buscar_em_documentos`/`ler_documento` (Camada 2, spec
     * `2026-09-22-ia-busca-em-documentos.md`, parte D) referenciaram para
     * montar ESTA resposta -- ex.: `[{"id": 42, "titulo": "Contrato X"}]`.
     * Separado de `fontes` (que só guarda o NOME da ferramenta, ex.:
     * "buscar_em_documentos") porque `fontes` já tem formato e testes
     * fechados em `string[]`; este campo é só para o frontend poder linkar
     * o documento certo (`/arquivos?documento=<id>`, ver AiAssistantPanel)
     * sem precisar re-perguntar ao backend "quais documentos exatamente".
     * Nulo/vazio quando a resposta não usou nenhuma dessas ferramentas, ou
     * quando usou mas nenhum documento foi de fato encontrado.
     */
    public function up(): void
    {
        Schema::table('ia_mensagens', function (Blueprint $table) {
            $table->json('fontes_documentos')->nullable()->after('fontes');
        });
    }

    public function down(): void
    {
        Schema::table('ia_mensagens', function (Blueprint $table) {
            $table->dropColumn('fontes_documentos');
        });
    }
};
