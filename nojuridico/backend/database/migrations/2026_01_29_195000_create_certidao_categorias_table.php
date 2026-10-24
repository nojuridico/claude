<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Criar tabela de categorias
        Schema::create('certidao_categorias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->string('nome');
            $table->boolean('ativa')->default(true);
            $table->timestamps();

            $table->index('empresa_id');
            $table->unique(['empresa_id', 'nome']);
        });

        // Adicionar coluna categoria_id na tabela de certidões
        Schema::table('certidoes', function (Blueprint $table) {
            $table->foreignId('categoria_id')->nullable()->after('categoria')->constrained('certidao_categorias')->nullOnDelete();
        });

        // Migrar categorias texto existentes para a nova tabela
        $categoriasExistentes = DB::table('certidoes')
            ->select('empresa_id', 'categoria')
            ->whereNotNull('categoria')
            ->where('categoria', '!=', '')
            ->distinct()
            ->get();

        foreach ($categoriasExistentes as $cat) {
            // Criar categoria na nova tabela
            $categoriaId = DB::table('certidao_categorias')->insertGetId([
                'empresa_id' => $cat->empresa_id,
                'nome' => $cat->categoria,
                'ativa' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Atualizar certidões com a categoria_id
            DB::table('certidoes')
                ->where('empresa_id', $cat->empresa_id)
                ->where('categoria', $cat->categoria)
                ->update(['categoria_id' => $categoriaId]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->dropForeign(['categoria_id']);
            $table->dropColumn('categoria_id');
        });

        Schema::dropIfExists('certidao_categorias');
    }
};
