<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            // Stripe (cartao)
            $table->text('stripe_secret_key')->nullable()->after('mp_sandbox');
            $table->string('stripe_publishable_key')->nullable()->after('stripe_secret_key');
            $table->string('stripe_webhook_secret')->nullable()->after('stripe_publishable_key');
            $table->boolean('stripe_sandbox')->default(true)->after('stripe_webhook_secret');

            // Google OAuth
            $table->string('google_client_id')->nullable()->after('stripe_sandbox');
            $table->text('google_client_secret')->nullable()->after('google_client_id');
            $table->string('google_redirect_uri')->nullable()->after('google_client_secret');
        });
    }

    public function down(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->dropColumn([
                'stripe_secret_key',
                'stripe_publishable_key',
                'stripe_webhook_secret',
                'stripe_sandbox',
                'google_client_id',
                'google_client_secret',
                'google_redirect_uri',
            ]);
        });
    }
};
