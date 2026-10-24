<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->string('mp_access_token')->nullable()->after('politicas_privacidade');
            $table->string('mp_public_key')->nullable()->after('mp_access_token');
            $table->string('mp_webhook_secret')->nullable()->after('mp_public_key');
            $table->boolean('mp_sandbox')->default(true)->after('mp_webhook_secret');
        });
    }

    public function down(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->dropColumn(['mp_access_token', 'mp_public_key', 'mp_webhook_secret', 'mp_sandbox']);
        });
    }
};
