<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('documento_ar_digital_envios', function (Blueprint $table) {
            $table->text('corpo')->nullable()->after('assunto');
        });
    }

    public function down(): void
    {
        Schema::table('documento_ar_digital_envios', function (Blueprint $table) {
            $table->dropColumn('corpo');
        });
    }
};
