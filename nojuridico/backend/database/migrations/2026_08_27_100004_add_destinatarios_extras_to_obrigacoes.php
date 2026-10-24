<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('obrigacoes', function (Blueprint $table) {
            // E-mails escolhidos a dedo no cadastro da obrigacao. Somam-se a
            // quem tem `obrigacoes.receber_aviso`; nao substituem.
            $table->json('destinatarios_extras')->nullable()->after('alerta_dias');
        });
    }

    public function down(): void
    {
        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->dropColumn('destinatarios_extras');
        });
    }
};
