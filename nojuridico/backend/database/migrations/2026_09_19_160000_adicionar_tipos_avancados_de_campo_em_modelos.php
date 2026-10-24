<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comentario do cliente no slide "Preview do Formulario de Geracao" (Ajustes-09.26.pptx)
 * pediu tipos de campo de verdade (hoje e basicamente texto): selecao unica,
 * multipla selecao, checkbox, radio, percentual e campo calculado — alem de
 * um texto de ajuda ("balao de ajuda") por campo.
 *
 * doctrine/dbal nao esta instalado (Schema::table()->tipo->change() nao
 * funciona), entao a alteracao do ENUM existente e feita via DB::statement
 * direto, igual a migration 2026_01_24_183500_add_assinatura_tipo_to_modelo_campos.
 * As colunas novas (texto_ajuda, formula) sao criacao pura via Schema::table,
 * que funciona normalmente sem dbal.
 *
 * Nao e destrutiva: nenhum dado existente muda de valor, so o range de
 * valores aceitos pelo ENUM cresce e duas colunas nullable sao adicionadas.
 */
return new class extends Migration {
    private const TIPOS_ANTIGOS = ['texto', 'numero', 'moeda', 'data', 'textarea', 'select', 'assinatura'];

    private const TIPOS_NOVOS = [
        'texto', 'numero', 'moeda', 'data', 'textarea', 'select', 'assinatura',
        'multiselect', 'checkbox', 'radio', 'percentual', 'calculado',
    ];

    public function up(): void
    {
        $listaNova = "'" . implode("','", self::TIPOS_NOVOS) . "'";
        DB::statement("ALTER TABLE modelo_campos MODIFY COLUMN tipo ENUM({$listaNova}) NOT NULL DEFAULT 'texto'");
        DB::statement("ALTER TABLE modelo_admin_campos MODIFY COLUMN tipo ENUM({$listaNova}) NOT NULL DEFAULT 'texto'");

        Schema::table('modelo_campos', function (Blueprint $table) {
            // Texto de ajuda opcional exibido como tooltip ("balao de ajuda")
            // ao lado do label, no formulario de geracao de documento.
            $table->text('texto_ajuda')->nullable()->after('label');
            // Formula do campo tipo 'calculado', ex.: "{valor_total} * {percentual_comissao} / 100".
            // Avaliada por App\Services\FormulaCalculadaService (sem eval), tanto
            // no front (feedback em tempo real) quanto no back (fonte da verdade
            // no momento de gerar o documento).
            $table->string('formula', 500)->nullable()->after('opcoes');
        });

        Schema::table('modelo_admin_campos', function (Blueprint $table) {
            $table->text('texto_ajuda')->nullable()->after('label');
            $table->string('formula', 500)->nullable()->after('opcoes');
        });
    }

    public function down(): void
    {
        Schema::table('modelo_campos', function (Blueprint $table) {
            $table->dropColumn(['texto_ajuda', 'formula']);
        });

        Schema::table('modelo_admin_campos', function (Blueprint $table) {
            $table->dropColumn(['texto_ajuda', 'formula']);
        });

        $listaAntiga = "'" . implode("','", self::TIPOS_ANTIGOS) . "'";
        DB::statement("ALTER TABLE modelo_campos MODIFY COLUMN tipo ENUM({$listaAntiga}) NOT NULL DEFAULT 'texto'");
        DB::statement("ALTER TABLE modelo_admin_campos MODIFY COLUMN tipo ENUM({$listaAntiga}) NOT NULL DEFAULT 'texto'");
    }
};
