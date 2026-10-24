<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('empresa_docusign_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            // OAuth/JWT do DocuSign
            $table->text('integration_key')->nullable(); // Client ID criptografado
            $table->text('user_id')->nullable(); // GUID do API Username criptografado
            $table->text('account_id')->nullable(); // API Account ID criptografado
            $table->text('private_key')->nullable(); // RSA private key (multi-line) criptografada
            $table->boolean('ambiente_producao')->default(false); // false = demo (account-d.docusign.com)
            $table->boolean('ativo')->default(false);
            $table->timestamps();

            $table->unique('empresa_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empresa_docusign_configs');
    }
};
