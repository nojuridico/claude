<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pagamentos', function (Blueprint $table) {
            $table->string('mp_payment_id')->nullable()->after('observacao');
            $table->string('mp_status')->nullable()->after('mp_payment_id');
            $table->string('mp_payment_type')->nullable()->after('mp_status');
            $table->string('mp_qr_code')->nullable()->after('mp_payment_type');
            $table->text('mp_qr_code_base64')->nullable()->after('mp_qr_code');
            $table->string('status')->default('pendente')->after('mp_qr_code_base64');
        });
    }

    public function down(): void
    {
        Schema::table('pagamentos', function (Blueprint $table) {
            $table->dropColumn(['mp_payment_id', 'mp_status', 'mp_payment_type', 'mp_qr_code', 'mp_qr_code_base64', 'status']);
        });
    }
};
