<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            // Override do catalogo de creditos de IA (config/ia.php), editavel
            // pelo Admin sem deploy. So guarda o que difere do default —
            // ausente aqui usa o valor do config. Ver App\Services\Ia\IaCatalogo.
            $table->json('ia_catalogo')->nullable()->after('valor_hora');
        });
    }

    public function down(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->dropColumn('ia_catalogo');
        });
    }
};
