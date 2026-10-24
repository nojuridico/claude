<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('partes', function (Blueprint $table) {
            if (Schema::hasColumn('partes', 'conjuge_endereco')) {
                $table->dropColumn('conjuge_endereco');
            }
        });

        Schema::table('partes', function (Blueprint $table) {
            $table->boolean('conjuge_endereco_diferente')->default(false)->after('conjuge_email');
            $table->string('conjuge_cep', 10)->nullable()->after('conjuge_endereco_diferente');
            $table->string('conjuge_logradouro', 255)->nullable()->after('conjuge_cep');
            $table->string('conjuge_numero', 20)->nullable()->after('conjuge_logradouro');
            $table->string('conjuge_complemento', 255)->nullable()->after('conjuge_numero');
            $table->string('conjuge_bairro', 255)->nullable()->after('conjuge_complemento');
            $table->string('conjuge_cidade', 255)->nullable()->after('conjuge_bairro');
            $table->string('conjuge_uf', 2)->nullable()->after('conjuge_cidade');
        });
    }

    public function down(): void
    {
        Schema::table('partes', function (Blueprint $table) {
            $table->dropColumn([
                'conjuge_endereco_diferente',
                'conjuge_cep',
                'conjuge_logradouro',
                'conjuge_numero',
                'conjuge_complemento',
                'conjuge_bairro',
                'conjuge_cidade',
                'conjuge_uf',
            ]);
            $table->text('conjuge_endereco')->nullable()->after('conjuge_email');
        });
    }
};
