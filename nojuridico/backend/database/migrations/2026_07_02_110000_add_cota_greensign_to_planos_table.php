<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            $table->integer('limite_envelopes_greensign')->nullable()->default(null)->after('limite_usuarios')
                ->comment('Limite de envelopes (destinatarios) GreenSign por mes. NULL = ilimitado');
            $table->decimal('valor_excedente_envelope', 10, 2)->nullable()->default(null)->after('limite_envelopes_greensign')
                ->comment('Valor cobrado por envelope excedente ao limite mensal');
        });
    }

    public function down(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            $table->dropColumn(['limite_envelopes_greensign', 'valor_excedente_envelope']);
        });
    }
};
