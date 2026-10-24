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
            // 'cartao_recorrente' (Stripe), 'pix_unico' (MP), 'gratuito'
            $table->string('forma_cobranca')->nullable()->after('stripe_subscription_id');
        });
    }

    public function down(): void
    {
        Schema::table('assinaturas', function (Blueprint $table) {
            $table->dropColumn('forma_cobranca');
        });
    }
};
