<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('partes', function (Blueprint $table) {
            $table->enum('status_cadastro', ['pendente', 'aprovada', 'reprovada'])->default('aprovada')->after('ativo');
            $table->string('token_cadastro', 64)->nullable()->unique()->after('status_cadastro');
            $table->timestamp('token_expira_em')->nullable()->after('token_cadastro');
            $table->text('observacao_status')->nullable()->after('token_expira_em');
            $table->string('ip_cadastro')->nullable()->after('observacao_status');
            $table->string('user_agent_cadastro')->nullable()->after('ip_cadastro');
            $table->timestamp('cadastro_externo_em')->nullable()->after('user_agent_cadastro');
        });
    }

    public function down(): void
    {
        Schema::table('partes', function (Blueprint $table) {
            $table->dropColumn([
                'status_cadastro',
                'token_cadastro',
                'token_expira_em',
                'observacao_status',
                'ip_cadastro',
                'user_agent_cadastro',
                'cadastro_externo_em',
            ]);
        });
    }
};
