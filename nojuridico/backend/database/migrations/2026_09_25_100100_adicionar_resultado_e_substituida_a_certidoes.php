<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C2 (resultado) e C3 (vigente x substituida) da spec de certidoes v3.
 *
 * `resultado` comeca em 'indeterminado' para toda linha existente -- e o
 * `certidoes:organizar` (e o proprio store/update, ver
 * `CertidaoController::aplicarResultadoPadrao`) quem aplica a regra legado
 * (C2) so quando o valor ainda esta no default, sem sobrescrever uma escolha
 * explicita do usuario.
 *
 * `substituida_por_id`: nullOnDelete -- apagar a certidao que substituiu
 * nunca pode arrastar a substituida com ela (nada e apagado por C3, so
 * historico e preservado).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->string('resultado', 30)->default('indeterminado')->after('possui_apontamentos_pendencias');
            $table->foreignId('substituida_por_id')->nullable()->after('resultado')
                ->constrained('certidoes')->nullOnDelete();

            $table->index(['empresa_id', 'parte_id', 'categoria_id']);
        });
    }

    public function down(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'parte_id', 'categoria_id']);
            $table->dropForeign(['substituida_por_id']);
            $table->dropColumn(['resultado', 'substituida_por_id']);
        });
    }
};
