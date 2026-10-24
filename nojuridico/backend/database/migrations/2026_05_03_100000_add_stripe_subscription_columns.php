<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            // Stripe Customer reusado entre renovacoes
            $table->string('stripe_customer_id')->nullable()->after('ativo');
        });

        Schema::table('assinaturas', function (Blueprint $table) {
            // Quando cartao recorrente, fica preenchido. PIX/free ficam null.
            $table->string('stripe_subscription_id')->nullable()->after('valor_plano');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('stripe_customer_id');
        });
        Schema::table('assinaturas', function (Blueprint $table) {
            $table->dropColumn('stripe_subscription_id');
        });
    }
};
