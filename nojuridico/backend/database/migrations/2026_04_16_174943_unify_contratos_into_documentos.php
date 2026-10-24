<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Add modelo_id and dados_preenchidos to documentos
        Schema::table('documentos', function (Blueprint $table) {
            $table->foreignId('modelo_id')->nullable()->after('parent_id')->constrained('modelos')->nullOnDelete();
            $table->json('dados_preenchidos')->nullable()->after('modelo_id');
        });

        // 2. Migrate contratos that don't already have a linked documento
        $contratos = DB::table('contratos')->get();
        foreach ($contratos as $contrato) {
            // Check if a documento already exists for this contrato
            $existingDoc = DB::table('documentos')->where('contrato_id', $contrato->id)->first();

            if ($existingDoc) {
                // Update the existing documento with modelo_id and dados_preenchidos
                DB::table('documentos')->where('id', $existingDoc->id)->update([
                    'modelo_id' => $contrato->modelo_id,
                    'dados_preenchidos' => $contrato->dados_preenchidos,
                ]);

                // Migrate contrato_partes to documento_partes (if not already there)
                $contratoPartes = DB::table('contrato_partes')->where('contrato_id', $contrato->id)->get();
                foreach ($contratoPartes as $cp) {
                    $exists = DB::table('documento_partes')
                        ->where('documento_id', $existingDoc->id)
                        ->where('parte_id', $cp->parte_id)
                        ->exists();
                    if (!$exists) {
                        DB::table('documento_partes')->insert([
                            'documento_id' => $existingDoc->id,
                            'parte_id' => $cp->parte_id,
                            'papel' => $cp->papel,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            } else {
                // Create a new documento from contrato
                $docId = DB::table('documentos')->insertGetId([
                    'empresa_id' => $contrato->empresa_id,
                    'modelo_id' => $contrato->modelo_id,
                    'dados_preenchidos' => $contrato->dados_preenchidos,
                    'titulo' => $contrato->nome,
                    'descricao' => $contrato->observacoes,
                    'status' => match ($contrato->status) {
                        'finalizado' => 'revisado',
                        'assinado' => 'assinado',
                        'cancelado' => 'cancelado',
                        default => 'rascunho',
                    },
                    'tipo_arquivo' => $contrato->arquivo_gerado ? 'docx' : null,
                    'arquivo_path' => $contrato->arquivo_gerado,
                    'is_externo' => false,
                    'versao' => 1,
                    'created_by' => $contrato->created_by,
                    'created_at' => $contrato->created_at,
                    'updated_at' => $contrato->updated_at,
                ]);

                // Migrate contrato_partes
                $contratoPartes = DB::table('contrato_partes')->where('contrato_id', $contrato->id)->get();
                foreach ($contratoPartes as $cp) {
                    DB::table('documento_partes')->insert([
                        'documento_id' => $docId,
                        'parte_id' => $cp->parte_id,
                        'papel' => $cp->papel,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // Migrate obrigacoes
                DB::table('obrigacoes')
                    ->where('contrato_id', $contrato->id)
                    ->whereNull('documento_id')
                    ->update(['documento_id' => $docId]);
            }
        }

        // 3. Move all remaining obrigacoes linked to contratos
        $remainingObrigacoes = DB::table('obrigacoes')->whereNotNull('contrato_id')->whereNull('documento_id')->get();
        foreach ($remainingObrigacoes as $ob) {
            $doc = DB::table('documentos')->where('contrato_id', $ob->contrato_id)->first();
            if ($doc) {
                DB::table('obrigacoes')->where('id', $ob->id)->update(['documento_id' => $doc->id]);
            }
        }

        // 4. Remove contrato_id from documentos and obrigacoes
        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->dropForeign(['contrato_id']);
            $table->dropColumn('contrato_id');
        });

        Schema::table('documentos', function (Blueprint $table) {
            $table->dropForeign(['contrato_id']);
            $table->dropColumn('contrato_id');
        });

        // 5. Drop contrato tables
        Schema::dropIfExists('contrato_partes');
        Schema::dropIfExists('contratos');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Recreate contratos table
        Schema::create('contratos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modelo_id')->constrained()->cascadeOnDelete();
            $table->string('nome');
            $table->json('dados_preenchidos')->nullable();
            $table->string('arquivo_gerado')->nullable();
            $table->enum('status', ['rascunho', 'finalizado', 'assinado', 'cancelado'])->default('rascunho');
            $table->text('observacoes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('contrato_partes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contrato_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parte_id')->constrained()->cascadeOnDelete();
            $table->string('papel', 20);
            $table->integer('ordem')->default(1);
            $table->timestamps();
            $table->unique(['contrato_id', 'papel']);
        });

        // Re-add contrato_id columns
        Schema::table('documentos', function (Blueprint $table) {
            $table->foreignId('contrato_id')->nullable()->after('pasta_id')->constrained()->nullOnDelete();
        });

        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->foreignId('contrato_id')->nullable()->after('empresa_id')->constrained()->nullOnDelete();
        });

        // Remove new columns
        Schema::table('documentos', function (Blueprint $table) {
            $table->dropForeign(['modelo_id']);
            $table->dropColumn(['modelo_id', 'dados_preenchidos']);
        });
    }
};
