<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->enum('tipo_pessoa', ['PJ', 'PF'])->default('PJ')->after('id');
            $table->string('cpf', 14)->nullable()->after('cnpj');
            $table->string('nome_completo')->nullable()->after('cpf');
        });

        // Make cnpj nullable (PF won't have CNPJ)
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('cnpj', 18)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['tipo_pessoa', 'cpf', 'nome_completo']);
            $table->string('cnpj', 18)->nullable(false)->change();
        });
    }
};
