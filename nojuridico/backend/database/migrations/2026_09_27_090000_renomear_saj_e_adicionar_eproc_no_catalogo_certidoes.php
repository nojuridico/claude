<?php

use App\Models\CertidaoCategoria;
use App\Services\Certidoes\CatalogoTipos;
use Illuminate\Database\Migrations\Migration;

/**
 * TJSP emite a certidão de distribuição cível de 1º grau por DOIS sistemas
 * (SAJ e eproc) -- o escritório precisa das DUAS, mas ambas foram salvas no
 * legado com o mesmo nome de tipo "Distribuição Cível — 1º grau (TJ)"
 * (`CatalogoTipos::CATALOGO_PADRAO`), fazendo uma "substituir" a outra na
 * regra C3 (vigente x substituída).
 *
 * Esta fatia:
 * (a) renomeia a categoria existente para "... SAJ (TJ)" -- SÓ quando o nome
 *     atual for EXATAMENTE o padrão antigo, pra não tocar numa categoria já
 *     renomeada/editada a mão (idempotente: rodar de novo não acha mais
 *     nenhuma linha com o nome antigo e não faz nada);
 * (b) acrescenta o tipo novo "Distribuição Cível — 1º grau eproc (TJ)" em
 *     toda empresa que já tem catálogo -- via `CatalogoTipos::garantir()`,
 *     que só ACRESCENTA o que falta pelo nome (idempotente, mesmo padrão das
 *     migrations de catálogo anteriores).
 */
return new class extends Migration {
    private const NOME_ANTIGO = 'Distribuição Cível — 1º grau (TJ)';

    private const NOME_NOVO_SAJ = 'Distribuição Cível — 1º grau SAJ (TJ)';

    public function up(): void
    {
        CertidaoCategoria::where('nome', self::NOME_ANTIGO)->update(['nome' => self::NOME_NOVO_SAJ]);

        $catalogo = new CatalogoTipos();

        CertidaoCategoria::query()
            ->select('empresa_id')
            ->distinct()
            ->pluck('empresa_id')
            ->each(fn (int $empresaId) => $catalogo->garantir($empresaId));
    }

    public function down(): void
    {
        // O acréscimo do tipo novo não é desfeito -- mesmo motivo de sempre
        // (não há como distinguir um tipo semeado desta migration de um
        // editado a mão depois). A renomeação SAJ, por ser puramente
        // textual e reversível sem perda de informação, volta ao nome
        // antigo.
        CertidaoCategoria::where('nome', self::NOME_NOVO_SAJ)->update(['nome' => self::NOME_ANTIGO]);
    }
};
