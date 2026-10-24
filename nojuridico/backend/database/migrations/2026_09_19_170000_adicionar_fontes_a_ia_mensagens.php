<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `fontes`: quais ferramentas de consulta (function calling fechado, ver
     * app/Services/Ia/Ferramentas) a IA usou para montar ESTA resposta —
     * ex.: ["consultar_documentos"]. Nulo/vazio para toda mensagem antiga e
     * para qualquer resposta que o modelo deu sem consultar nada.
     *
     * Existe para o frontend mostrar um rodapé discreto ("consultei:
     * documentos") na mensagem certa, sem precisar re-perguntar ao backend
     * "essa resposta veio de onde" -- e para auditoria futura, se um dia for
     * preciso conferir se a IA respondeu um numero citando dado real ou so
     * conversou.
     */
    public function up(): void
    {
        Schema::table('ia_mensagens', function (Blueprint $table) {
            $table->json('fontes')->nullable()->after('conteudo');
        });
    }

    public function down(): void
    {
        Schema::table('ia_mensagens', function (Blueprint $table) {
            $table->dropColumn('fontes');
        });
    }
};
