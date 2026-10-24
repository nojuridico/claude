<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('assinaturas', function (Blueprint $table) {
            // ID do pagamento na MP — facilita conferencia direta no painel MP
            // Para PIX: o ID do payment criado. Para cartao recorrente, usamos stripe_subscription_id.
            $table->string('mp_payment_id')->nullable()->after('stripe_subscription_id');
        });
    }

    public function down(): void
    {
        Schema::table('assinaturas', function (Blueprint $table) {
            $table->dropColumn('mp_payment_id');
        });
    }
};
