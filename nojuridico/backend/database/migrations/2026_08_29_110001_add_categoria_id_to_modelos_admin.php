<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modelos_admin', function (Blueprint $table) {
            $table->foreignId('categoria_id')->nullable()->after('categoria')
                ->constrained('modelo_admin_categorias')->nullOnDelete();
        });

        $this->backfill();

        // `categoria` (varchar) fica por um ciclo, para conferencia. A remocao
        // e decisao de outra entrega — apagar junto tira a rede de seguranca.
    }

    /**
     * Cada valor distinto de `categoria` vira categoria, comparando sem caixa:
     * "Saude" e "saude" sao a mesma coisa para quem le a tela. Publico e
     * idempotente para o teste exercitar sem derrubar a coluna.
     */
    public function backfill(): void
    {
        $nomes = DB::table('modelos_admin')
            ->whereNotNull('categoria')->where('categoria', '!=', '')
            ->distinct()->pluck('categoria');

        foreach ($nomes as $nome) {
            $id = DB::table('modelo_admin_categorias')
                ->whereRaw('LOWER(nome) = LOWER(?)', [$nome])
                ->value('id');

            if (!$id) {
                $id = DB::table('modelo_admin_categorias')->insertGetId([
                    'nome' => $nome, 'ativa' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('modelos_admin')
                ->whereRaw('LOWER(categoria) = LOWER(?)', [$nome])
                ->update(['categoria_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('modelos_admin', function (Blueprint $table) {
            $table->dropConstrainedForeignId('categoria_id');
        });
    }
};
