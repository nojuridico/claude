<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pastas', function (Blueprint $table) {
            $table->foreignId('pasta_pai_id')->nullable()->after('empresa_id')->constrained('pastas')->nullOnDelete();
            $table->unsignedInteger('ordem')->default(0)->after('cor');
        });
    }

    public function down(): void
    {
        Schema::table('pastas', function (Blueprint $table) {
            $table->dropForeign(['pasta_pai_id']);
            $table->dropColumn(['pasta_pai_id', 'ordem']);
        });
    }
};
