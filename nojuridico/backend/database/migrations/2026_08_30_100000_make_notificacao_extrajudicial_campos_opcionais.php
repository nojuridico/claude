<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Enviar AR digital" e "Enviar como notificação" viram uma ação só --
 * tipo/providência/parte deixam de ser obrigatórios pra quem só quer um
 * envio rápido continuar podendo fazer isso sem preencher os campos de
 * acompanhamento jurídico. Usa DB::statement (não ->nullable()->change())
 * pelo mesmo motivo das outras migrations deste projeto que alteram coluna
 * com FK: doctrine/dbal não está instalado, e mexer no tipo/nullability de
 * uma coluna com foreign key via Schema::table()->change() é frágil sem ele.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN tipo VARCHAR(100) NULL');
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN providencia_exigida TEXT NULL');
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN parte_id BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN tipo VARCHAR(100) NOT NULL');
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN providencia_exigida TEXT NOT NULL');
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN parte_id BIGINT UNSIGNED NOT NULL');
    }
};
