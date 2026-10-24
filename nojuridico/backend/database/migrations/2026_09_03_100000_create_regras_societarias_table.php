<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * As regras da sociedade (§9): o que o motor de obrigacoes precisa saber
     * para gerar competencias sozinho. 1:1 com a sociedade -- `sociedade_id`
     * unique -- porque uma sociedade tem um estatuto, nao varios.
     *
     * `alertas_dias` fica nullable em vez de com default: MySQL nao aceita
     * DEFAULT em coluna JSON. O padrao vive em `config('societario.alertas_padrao')`
     * e e aplicado por RegraSocietaria::alertasEfetivos() -- assim mudar o
     * padrao nao exige migration nem backfill.
     */
    public function up(): void
    {
        Schema::create('regras_societarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->unique()->constrained('sociedades')->cascadeOnDelete();

            $table->boolean('aprovacao_contas_obrigatoria')->default(true);
            // 1..12 meses apos o fim do exercicio (validado na request, T2).
            $table->unsignedTinyInteger('prazo_aprovacao_contas_meses')->default(4);

            $table->boolean('possui_conselho')->default(false);
            $table->string('periodicidade_conselho', 20)->nullable()->default('trimestral');

            // Null = mandato por prazo indeterminado.
            $table->unsignedTinyInteger('mandato_administradores_anos')->nullable();

            $table->json('alertas_dias')->nullable();

            // Mesma competencia da aprovacao, com data_limite 30 dias antes.
            $table->boolean('gerar_demonstracoes_financeiras')->default(true);
            // Quantos meses para a frente o motor gera (3..24).
            $table->unsignedTinyInteger('horizonte_meses')->default(12);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('regras_societarias');
    }
};
