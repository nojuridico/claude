<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('documento_ar_digital_envios', function (Blueprint $table) {
            $table->date('prazo_retorno')->nullable()->after('anexos_extra')
                ->comment('Prazo opcional para o destinatario se manifestar/visualizar');
            $table->boolean('prazo_alerta_enviado')->default(false)->after('prazo_retorno');
        });
    }

    public function down(): void
    {
        Schema::table('documento_ar_digital_envios', function (Blueprint $table) {
            $table->dropColumn(['prazo_retorno', 'prazo_alerta_enviado']);
        });
    }
};
