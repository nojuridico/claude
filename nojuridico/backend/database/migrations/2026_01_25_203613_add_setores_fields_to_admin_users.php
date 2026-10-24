<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('ver_todos_tickets')->default(false)->after('password');
            $table->json('setores_ids')->nullable()->after('ver_todos_tickets');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ver_todos_tickets', 'setores_ids']);
        });
    }
};
