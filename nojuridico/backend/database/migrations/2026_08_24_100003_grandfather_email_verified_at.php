<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Todo usuario que ja existia antes da verificacao de e-mail existir
        // e considerado verificado. Sem isso, a base inteira passaria a ver
        // banner e travas de acao simultaneamente no primeiro deploy.
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Irreversivel de proposito: nao ha como distinguir quem foi marcado
        // por esta migration de quem confirmou o e-mail de verdade.
    }
};
