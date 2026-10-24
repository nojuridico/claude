<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pagamentos', function (Blueprint $table) {
            // Provider generico: 'mercado_pago' (PIX) ou 'stripe' (cartao)
            $table->string('provider')->default('mercado_pago')->after('forma_pagamento');
            $table->string('stripe_payment_intent_id')->nullable()->after('mp_payment_type');
            $table->string('stripe_charge_id')->nullable()->after('stripe_payment_intent_id');
            $table->string('stripe_status')->nullable()->after('stripe_charge_id');
        });
    }

    public function down(): void
    {
        Schema::table('pagamentos', function (Blueprint $table) {
            $table->dropColumn([
                'provider',
                'stripe_payment_intent_id',
                'stripe_charge_id',
                'stripe_status',
            ]);
        });
    }
};
