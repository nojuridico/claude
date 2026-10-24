<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::dropIfExists('greensign_configs');
    }

    public function down(): void
    {
        Schema::create('greensign_configs', function (Blueprint $table) {
            $table->id();
            $table->text('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->string('user_id')->nullable();
            $table->string('email_remetente')->nullable();
            $table->string('nome_remetente')->nullable();
            $table->boolean('ambiente_producao')->default(false);
            $table->boolean('ativo')->default(false);
            $table->timestamps();
        });
    }
};
