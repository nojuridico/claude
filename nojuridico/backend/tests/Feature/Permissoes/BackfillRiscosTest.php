<?php

namespace Tests\Feature\Permissoes;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O backfill e o que impede a Fase 4 de virar regressao: `riscos.*` existia na
 * tabela mas nao estava em nenhum grupo de producao, entao passar a exigi-la
 * sem conceder tiraria a tela de riscos de todo usuario nao-owner.
 *
 * A migration ja rodou quando o teste comeca, entao aqui ela e executada de
 * novo sobre dados criados no teste — e idempotente de proposito.
 */
class BackfillRiscosTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_08_27_100002_conceder_riscos_a_quem_ja_ve_documentos.php');
    }

    private function grupoCom(string $nome, array $habilidades): Grupo
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => $nome,
            'cnpj' => sprintf('%02d.111.222/0001-33', random_int(10, 99)),
            'email' => strtolower(str_replace(' ', '', $nome)) . '@exemplo.test',
        ]);

        $grupo = Grupo::forceCreate(['nome' => $nome, 'empresa_id' => $empresa->id, 'ativo' => true]);

        foreach ($habilidades as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        return $grupo;
    }

    public function test_quem_ve_documento_passa_a_ver_risco(): void
    {
        $grupo = $this->grupoCom('Ve documentos', ['arquivos.visualizar']);

        $this->assertFalse($grupo->habilidades()->where('nome', 'riscos.visualizar')->exists());

        $this->migration()->up();

        $this->assertTrue(
            $grupo->fresh()->habilidades()->where('nome', 'riscos.visualizar')->exists(),
            'Grupo com arquivos.visualizar deveria ter recebido riscos.visualizar'
        );
    }

    public function test_quem_nao_ve_documento_nao_ganha_risco(): void
    {
        $grupo = $this->grupoCom('So partes', ['partes.visualizar']);

        $this->migration()->up();

        $this->assertFalse(
            $grupo->fresh()->habilidades()->where('nome', 'riscos.visualizar')->exists(),
            'Backfill nao pode conceder risco a quem nao ve documento'
        );
    }

    public function test_rodar_duas_vezes_nao_duplica(): void
    {
        $grupo = $this->grupoCom('Ve documentos bis', ['arquivos.visualizar']);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(
            1,
            $grupo->fresh()->habilidades()->where('nome', 'riscos.visualizar')->count(),
            'A migration precisa ser idempotente — grupo_habilidades tem unique (grupo_id, habilidade_id)'
        );
    }

    public function test_quem_recebe_notificacao_passa_a_receber_aviso_de_obrigacao(): void
    {
        $grupo = $this->grupoCom('Recebe notificacao', ['notificacoes.receber']);

        $migration = require database_path('migrations/2026_08_27_100005_criar_habilidade_receber_aviso_de_obrigacao.php');
        $migration->up();

        $this->assertTrue(
            $grupo->fresh()->habilidades()->where('nome', 'obrigacoes.receber_aviso')->exists(),
            'Sem isto o aviso de obrigacao deixaria de chegar a quem hoje recebe'
        );
    }

    public function test_quem_nao_recebe_notificacao_nao_ganha_aviso(): void
    {
        $grupo = $this->grupoCom('Sem notificacao', ['arquivos.visualizar']);

        $migration = require database_path('migrations/2026_08_27_100005_criar_habilidade_receber_aviso_de_obrigacao.php');
        $migration->up();

        $this->assertFalse(
            $grupo->fresh()->habilidades()->where('nome', 'obrigacoes.receber_aviso')->exists()
        );
    }

    public function test_grupo_que_ve_documento_recupera_o_aviso_de_obrigacao(): void
    {
        // O backfill por notificacoes.receber tirou o aviso de quem o recebia.
        $grupo = $this->grupoCom('Ve doc sem notificacao', ['arquivos.visualizar']);

        $migration = require database_path('migrations/2026_08_28_120000_restaurar_aviso_de_obrigacao_para_grupos_leitores.php');
        $migration->up();
        $migration->up(); // idempotente: grupo_habilidades tem unique

        $this->assertSame(
            1,
            $grupo->fresh()->habilidades()->where('nome', 'obrigacoes.receber_aviso')->count()
        );
    }

    public function test_grupo_que_nao_ve_documento_nao_recupera(): void
    {
        $grupo = $this->grupoCom('So partes bis', ['partes.visualizar']);

        $migration = require database_path('migrations/2026_08_28_120000_restaurar_aviso_de_obrigacao_para_grupos_leitores.php');
        $migration->up();

        $this->assertFalse(
            $grupo->fresh()->habilidades()->where('nome', 'obrigacoes.receber_aviso')->exists()
        );
    }
}
