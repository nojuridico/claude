<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('tentativas_login_falhas')->default(0)->after('ativo');
            $table->timestamp('bloqueado_ate')->nullable()->after('tentativas_login_falhas');
            $table->timestamp('ultima_tentativa_falha')->nullable()->after('bloqueado_ate');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['tentativas_login_falhas', 'bloqueado_ate', 'ultima_tentativa_falha']);
        });
    }
};
