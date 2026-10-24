<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('documento_assinaturas', function (Blueprint $table) {
            // Provedor da assinatura: clicksign | zapsign | docusign
            $table->string('provider', 32)->default('clicksign')->after('documento_id');
            // IDs genericos do provedor (espelham clicksign_envelope_id / clicksign_document_id)
            $table->string('provider_envelope_id')->nullable()->after('provider');
            $table->string('provider_document_id')->nullable()->after('provider_envelope_id');
            $table->index('provider_envelope_id');
            $table->index(['provider', 'status']);
        });

        // Backfill: copia clicksign_* para provider_* nos registros existentes
        DB::statement('UPDATE documento_assinaturas SET provider_envelope_id = clicksign_envelope_id WHERE provider_envelope_id IS NULL AND clicksign_envelope_id IS NOT NULL');
        DB::statement('UPDATE documento_assinaturas SET provider_document_id = clicksign_document_id WHERE provider_document_id IS NULL AND clicksign_document_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('documento_assinaturas', function (Blueprint $table) {
            $table->dropIndex(['provider', 'status']);
            $table->dropIndex(['provider_envelope_id']);
            $table->dropColumn(['provider', 'provider_envelope_id', 'provider_document_id']);
        });
    }
};
