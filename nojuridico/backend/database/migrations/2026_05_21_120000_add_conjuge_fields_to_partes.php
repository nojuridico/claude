<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('partes', function (Blueprint $table) {
            $table->string('estado_civil', 40)->nullable()->after('telefone');
            $table->string('regime_casamento', 60)->nullable()->after('estado_civil');
            $table->string('profissao', 120)->nullable()->after('regime_casamento');
            $table->string('nacionalidade', 60)->nullable()->after('profissao');

            $table->boolean('conjuge')->default(false)->after('nacionalidade');
            $table->string('conjuge_nome', 255)->nullable()->after('conjuge');
            $table->string('conjuge_documento', 20)->nullable()->after('conjuge_nome');
            $table->string('conjuge_telefone', 20)->nullable()->after('conjuge_documento');
            $table->string('conjuge_email', 255)->nullable()->after('conjuge_telefone');
            $table->text('conjuge_endereco')->nullable()->after('conjuge_email');
            $table->string('conjuge_nacionalidade', 60)->nullable()->after('conjuge_endereco');
            $table->string('conjuge_profissao', 120)->nullable()->after('conjuge_nacionalidade');
        });
    }

    public function down(): void
    {
        Schema::table('partes', function (Blueprint $table) {
            $table->dropColumn([
                'estado_civil',
                'regime_casamento',
                'profissao',
                'nacionalidade',
                'conjuge',
                'conjuge_nome',
                'conjuge_documento',
                'conjuge_telefone',
                'conjuge_email',
                'conjuge_endereco',
                'conjuge_nacionalidade',
                'conjuge_profissao',
            ]);
        });
    }
};
