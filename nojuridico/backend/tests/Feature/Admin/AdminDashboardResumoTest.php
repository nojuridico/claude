<?php

namespace Tests\Feature\Admin;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Plano;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4 (dashboard do admin): o card "Acessos à landing page" era um texto
 * placeholder sem nenhum número real, o que o cliente lia como "quebrado".
 * Este endpoint devolve métricas reais (documentos criados e empresas novas
 * na janela) que substituem o placeholder, sem exigir instrumentação nova.
 *
 * Rodada 2 (FIX_BASE 1b62dcf): o endpoint passou a cobrir também os 4 KPIs
 * do topo do dashboard (Empresas, Planos, Assinaturas, Pagamentos) e a
 * Receita total — antes calculados no front com `.length`/`.reduce` sobre
 * listas paginadas em 15 itens por página (`/admin/empresas` etc.), o que
 * subcontava com mais de 15 registros.
 */
class AdminDashboardResumoTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['tipo' => 'admin', 'ativo' => true, 'email_verified_at' => now()]);
    }

    /** Sequencia propria: CNPJ sorteado colide (empresas_cnpj_unique) e deixa a suite flaky. */
    private static int $sequenciaDeEmpresas = 0;

    private function empresa(array $extra = []): Empresa
    {
        $seq = ++self::$sequenciaDeEmpresas;

        return Empresa::forceCreate(array_merge([
            'razao_social' => 'Empresa Resumo ' . $seq,
            // 14 digitos: 11 . {milhar} . {unidade} / 0001-00
            'cnpj' => sprintf('11.%03d.%03d/0001-00', intdiv($seq, 1000) % 1000, $seq % 1000),
            'email' => 'empresa.resumo.' . $seq . '@exemplo.test',
            'ativo' => true,
        ], $extra));
    }

    public function test_conta_documentos_e_empresas_criados_dentro_da_janela(): void
    {
        $empresaAntiga = $this->empresa(['created_at' => now()->subDays(60)]);
        $empresaNova = $this->empresa(['created_at' => now()->subDays(5)]);

        Documento::forceCreate([
            'empresa_id' => $empresaAntiga->id,
            'titulo' => 'Doc antigo',
            'status' => 'em_execucao',
            'created_at' => now()->subDays(60),
        ]);
        Documento::forceCreate([
            'empresa_id' => $empresaNova->id,
            'titulo' => 'Doc novo 1',
            'status' => 'em_execucao',
            'created_at' => now()->subDays(3),
        ]);
        Documento::forceCreate([
            'empresa_id' => $empresaNova->id,
            'titulo' => 'Doc novo 2',
            'status' => 'em_execucao',
            'created_at' => now(),
        ]);

        Sanctum::actingAs($this->admin());
        $response = $this->getJson('/api/admin/dashboard/resumo');

        $response->assertOk();
        $response->assertJson([
            'dias' => 30,
            'documentos_criados' => 2,
            'novas_empresas' => 1,
        ]);
    }

    public function test_aceita_janela_customizada_via_query_param(): void
    {
        $empresaNova = $this->empresa(['created_at' => now()->subDays(3)]);
        Documento::forceCreate([
            'empresa_id' => $empresaNova->id,
            'titulo' => 'Doc recente',
            'status' => 'em_execucao',
            'created_at' => now()->subDays(2),
        ]);

        Sanctum::actingAs($this->admin());
        $response = $this->getJson('/api/admin/dashboard/resumo?dias=1');

        $response->assertOk();
        $response->assertJson([
            'dias' => 1,
            'documentos_criados' => 0,
            'novas_empresas' => 0,
        ]);
    }

    public function test_kpis_do_topo_sao_contagem_real_nao_a_pagina_paginada(): void
    {
        // /admin/empresas pagina 15 por pagina — 20 aqui prova que o total nao fica
        // preso em 15 (o bug real por tras do "os indicadores funcionam?": o front lia
        // so `.data.data.length` da primeira pagina de cada endpoint paginado).
        for ($i = 0; $i < 18; $i++) {
            $this->empresa();
        }
        $empresaAtiva = $this->empresa();
        $empresaInativa = $this->empresa();

        $planoA = Plano::create(['nome' => 'Plano A', 'valor' => 100, 'duracao' => 30, 'ativo' => true]);
        $planoB = Plano::create(['nome' => 'Plano B', 'valor' => 200, 'duracao' => 30, 'ativo' => true]);

        DB::table('assinaturas')->insert([
            [
                'plano_id' => $planoA->id, 'empresa_id' => $empresaAtiva->id,
                'data_inicio' => now()->subMonth()->toDateString(), 'data_fim' => now()->addYear()->toDateString(),
                'ativo' => true, 'valor_plano' => 100, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'plano_id' => $planoA->id, 'empresa_id' => $empresaAtiva->id,
                'data_inicio' => now()->subMonth()->toDateString(), 'data_fim' => now()->addYear()->toDateString(),
                'ativo' => true, 'valor_plano' => 100, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'plano_id' => $planoB->id, 'empresa_id' => $empresaInativa->id,
                'data_inicio' => now()->subYear()->toDateString(), 'data_fim' => now()->subMonth()->toDateString(),
                'ativo' => false, 'valor_plano' => 200, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
        $assinaturaAtivaId = DB::table('assinaturas')->where('ativo', true)->value('id');

        DB::table('pagamentos')->insert([
            [
                'assinatura_id' => $assinaturaAtivaId, 'plano_id' => $planoA->id, 'forma_pagamento' => 'pix',
                'valor' => 100, 'desconto' => 0, 'valor_pago' => 100, 'data_pagamento' => now()->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'assinatura_id' => $assinaturaAtivaId, 'plano_id' => $planoA->id, 'forma_pagamento' => 'pix',
                'valor' => 150.5, 'desconto' => 0, 'valor_pago' => 150.5, 'data_pagamento' => now()->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        Sanctum::actingAs($this->admin());
        $response = $this->getJson('/api/admin/dashboard/resumo');

        $response->assertOk();
        $response->assertJson([
            'total_empresas' => 20,
            'total_planos' => 2,
            'total_assinaturas' => 3,
            'assinaturas_ativas' => 2,
            'total_pagamentos' => 2,
            'receita_total' => 250.5,
        ]);
    }

    public function test_exige_autenticacao_de_admin(): void
    {
        $usuarioComum = User::factory()->create(['tipo' => 'empresa', 'ativo' => true]);
        Sanctum::actingAs($usuarioComum);

        $response = $this->getJson('/api/admin/dashboard/resumo');

        $response->assertStatus(403);
    }
}
