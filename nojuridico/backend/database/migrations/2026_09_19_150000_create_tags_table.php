<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes 09/26 (item de PRIORIDADE ESPECIAL do cliente -- os comentarios
 * nativos do "Ajustes-09.26.pptx" nos slides 4, 5 e 7 pediam tags em quase
 * todos os itens: "a possibilidade de incluir tags nos meus documentos,
 * notificações, procurações"). Decisao do dono do produto: um sistema de
 * TAGS NOVO e transversal, em PARALELO a "Categorias de Operação"
 * (OperacaoCategoria) -- essa tela continua exatamente como esta, sem
 * migracao nem remocao.
 *
 * Nome unico por empresa, sem diferenciar maiusculas/minusculas: a collation
 * padrao do projeto e utf8mb4_unicode_ci (config/database.php), que ja
 * compara strings ignorando caixa -- um unique index comum em
 * (empresa_id, nome) ja e case-insensitive sozinho, sem precisar de coluna
 * gerada nem de DB::statement (o projeto nao tem doctrine/dbal instalado,
 * mas este CREATE TABLE nem chega a precisar dele).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->string('nome');
            // Cor em hex (#RRGGBB) -- e so o que o chip da tag no front precisa
            // pra se colorir; sem catalogo fechado de cores de proposito, o
            // cliente pediu "personalizavel".
            $table->string('cor', 7)->default('#6366F1');
            $table->timestamps();

            $table->unique(['empresa_id', 'nome']);
        });

        /**
         * Vinculo polimorfico tag <-> item marcado (Documento, Procuracao,
         * NotificacaoExtrajudicial, e o que mais vier depois).
         *
         * `taggable_type` grava o APELIDO CURTO do morph map explicito
         * registrado em App\Providers\AppServiceProvider::boot() --
         * 'documento', 'procuracao', 'notificacao_extrajudicial' -- em vez
         * do FQCN do model (o projeto nao tinha morph map nenhum ate aqui).
         * Duas razoes: (1) um namespace ou nome de classe renomeado no
         * futuro (ja aconteceu na base com outros models) nao pode
         * invalidar em silencio linhas ja gravadas com o FQCN antigo
         * espalhado pela tabela; (2) o apelido curto ocupa uma fracao do
         * espaco de "App\\Models\\NotificacaoExtrajudicial" repetido em
         * cada uma das linhas.
         */
        Schema::create('taggables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tag_id')->constrained('tags')->onDelete('cascade');
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
            $table->timestamps();

            $table->unique(['tag_id', 'taggable_type', 'taggable_id'], 'taggables_unicidade');
            $table->index(['taggable_type', 'taggable_id'], 'taggables_polimorfico_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('tags');
    }
};
