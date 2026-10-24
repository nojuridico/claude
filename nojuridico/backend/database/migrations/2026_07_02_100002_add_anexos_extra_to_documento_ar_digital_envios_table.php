<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('documento_ar_digital_envios', function (Blueprint $table) {
            $table->json('anexos_extra')->nullable()->after('destinatarios');
        });
    }

    public function down(): void
    {
        Schema::table('documento_ar_digital_envios', function (Blueprint $table) {
            $table->dropColumn('anexos_extra');
        });
    }
};
