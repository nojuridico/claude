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
        // 1. Criar tabela pivot contrato_partes
        Schema::create('contrato_partes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrato_id')->constrained()->onDelete('cascade');
            $table->foreignId('parte_id')->constrained()->onDelete('cascade');
            $table->string('papel', 20); // PARTE_1, PARTE_2... PARTE_6
            $table->integer('ordem')->default(1);
            $table->timestamps();

            $table->unique(['contrato_id', 'papel']); // Apenas 1 parte por papel no contrato
        });

        // 2. Migrar dados existentes para a nova tabela
        $contratos = DB::table('contratos')->get();
        foreach ($contratos as $contrato) {
            if ($contrato->contratante_id) {
                DB::table('contrato_partes')->insert([
                    'contrato_id' => $contrato->id,
                    'parte_id' => $contrato->contratante_id,
                    'papel' => 'PARTE_1',
                    'ordem' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            if ($contrato->contratado_id) {
                DB::table('contrato_partes')->insert([
                    'contrato_id' => $contrato->id,
                    'parte_id' => $contrato->contratado_id,
                    'papel' => 'PARTE_2',
                    'ordem' => 2,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // 3. Remover colunas antigas da tabela contratos
        Schema::table('contratos', function (Blueprint $table) {
            $table->dropForeign(['contratante_id']);
            $table->dropForeign(['contratado_id']);
            $table->dropColumn(['contratante_id', 'contratado_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Recriar colunas antigas
        Schema::table('contratos', function (Blueprint $table) {
            $table->foreignId('contratante_id')->nullable()->after('nome')->constrained('partes')->nullOnDelete();
            $table->foreignId('contratado_id')->nullable()->after('contratante_id')->constrained('partes')->nullOnDelete();
        });

        // Migrar dados de volta
        $contratoPartes = DB::table('contrato_partes')->get();
        foreach ($contratoPartes as $cp) {
            if ($cp->papel === 'PARTE_1') {
                DB::table('contratos')->where('id', $cp->contrato_id)->update(['contratante_id' => $cp->parte_id]);
            }
            if ($cp->papel === 'PARTE_2') {
                DB::table('contratos')->where('id', $cp->contrato_id)->update(['contratado_id' => $cp->parte_id]);
            }
        }

        Schema::dropIfExists('contrato_partes');
    }
};
