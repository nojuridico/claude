<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Models\Parte;
use App\Models\User;
use App\Models\UserEmpresa;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * T1/T2 da spec de certidoes v3: painel, matriz, dossie, relatorio (PDF) e
 * pacote (PDF unico via FPDI), com isolamento por empresa.
 */
class DossieEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes';

    private Empresa $empresa;

    private Empresa $outraEmpresa;

    private User $dono;

    private Parte $parte;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-24 09:00:00'));
        Storage::fake('public');

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Espírito Santo Holding', 'cnpj' => '11.222.333/0001-44',
            'email' => 'dossie@exemplo.test', 'ativo' => true,
        ]);
        $this->outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Alheia', 'cnpj' => '55.666.777/0001-88',
            'email' => 'dossie-alheia@exemplo.test', 'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->outraEmpresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);

        $this->parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Espírito Santo SPE Ltda', 'documento' => '12.081.176/0001-02', 'ativo' => true,
        ]);

        Sanctum::actingAs($this->dono);
    }

    private function cabecalho(?Empresa $empresa = null): array
    {
        return ['X-Empresa-Id' => (string) ($empresa ?? $this->empresa)->id];
    }

    private function tipo(string $nome): CertidaoCategoria
    {
        return CertidaoCategoria::where('empresa_id', $this->empresa->id)->where('nome', $nome)->firstOrFail();
    }

    /** Anexa um PDF de UMA pagina, gerado pelo dompdf -- o FPDI precisa conseguir abri-lo de verdade. */
    private function certidaoComAnexoPdf(CertidaoCategoria $tipo, string $emissao, string $vencimento): Certidao
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => $tipo->nome, 'data_emissao' => $emissao, 'data_vencimento' => $vencimento,
            'resultado' => 'negativa', 'ativa' => true,
        ]);

        $bytes = \Barryvdh\DomPDF\Facade\Pdf::loadHTML('<h1>' . $tipo->nome . '</h1><p>Certidão de teste.</p>')->output();
        $path = 'certidoes/' . $this->empresa->id . '/teste_' . $certidao->id . '.pdf';
        Storage::disk('public')->put($path, $bytes);
        $certidao->update(['anexo' => asset('storage/' . $path)]);

        return $certidao->fresh();
    }

    // ---- painel/matriz semeiam o catalogo sob demanda ----

    public function test_painel_semeia_o_catalogo_quando_a_empresa_nao_tem_nenhum_tipo(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk();

        $this->assertGreaterThan(0, CertidaoCategoria::where('empresa_id', $this->empresa->id)->count());
    }

    // ---- painel ----

    public function test_painel_mostra_empresa_irregular_por_tipo_exigido_faltando(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        // O titular so aparece no painel quando tem ALGUMA certidao -- esta
        // e sem tipo, so pra "apresentar" o titular, e nao conta pra
        // nenhuma exigida (todas ficam faltando).
        Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'Certidão qualquer', 'ativa' => true,
        ]);

        $resposta = $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk();

        $empresas = collect($resposta->json('empresas'));
        $linha = $empresas->firstWhere('parte.id', $this->parte->id);

        $this->assertNotNull($linha);
        $this->assertSame('irregular', $linha['regularidade']);
        $this->assertGreaterThan(0, $linha['faltando']);
        $this->assertSame(0, $resposta->json('sem_titular'));

        $indicadores = $resposta->json('indicadores');
        $this->assertArrayHasKey('empresas_irregulares', $indicadores);
        $this->assertGreaterThanOrEqual(1, $indicadores['empresas_irregulares']);
    }

    public function test_painel_fica_regular_quando_todas_as_exigidas_estao_em_dia(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        foreach (CertidaoCategoria::where('empresa_id', $this->empresa->id)->where('exigida', true)->get() as $tipo) {
            $this->certidaoComAnexoPdf($tipo, '2026-09-01', '2026-12-01');
        }

        $resposta = $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk();
        $linha = collect($resposta->json('empresas'))->firstWhere('parte.id', $this->parte->id);

        $this->assertSame('regular', $linha['regularidade']);
        $this->assertSame(0, $linha['faltando']);
        $this->assertSame(0, $linha['vencidas']);
    }

    public function test_painel_e_isolado_por_empresa(): void
    {
        $parteAlheia = Parte::create([
            'empresa_id' => $this->outraEmpresa->id, 'tipo' => 'pj', 'razao_social' => 'Alheia', 'ativo' => true,
        ]);
        Certidao::create([
            'empresa_id' => $this->outraEmpresa->id, 'parte_id' => $parteAlheia->id,
            'nome' => 'CND alheia', 'ativa' => true,
        ]);

        $resposta = $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk();

        $this->assertNull(collect($resposta->json('empresas'))->firstWhere('parte.id', $parteAlheia->id));
    }

    // ---- matriz ----

    public function test_matriz_traz_uma_celula_por_tipo_exigido_e_titular(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        $crf = $this->tipo('CRF — Regularidade do FGTS');
        $this->certidaoComAnexoPdf($crf, '2026-09-01', '2026-10-01'); // vencendo (dentro de 15 dias de 24/09)

        $resposta = $this->getJson(self::BASE . '/matriz', $this->cabecalho())->assertOk();

        $linha = collect($resposta->json('linhas'))->firstWhere('parte.id', $this->parte->id);
        $this->assertNotNull($linha);
        $this->assertArrayHasKey((string) $crf->id, $linha['celulas']);
        $this->assertSame('vencendo', $linha['celulas'][$crf->id]['situacao']);
    }

    // ---- dossie ----

    public function test_dossie_traz_esferas_pendencias_e_percentual(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        $crf = $this->tipo('CRF — Regularidade do FGTS');
        $certidaoPositiva = $this->certidaoComAnexoPdf($crf, '2026-09-01', '2026-12-01');
        $certidaoPositiva->update(['resultado' => 'positiva']);
        \App\Models\CertidaoApontamento::create([
            'empresa_id' => $this->empresa->id, 'certidao_id' => $certidaoPositiva->id,
            'nome' => 'Débito em aberto', 'gravidade' => 'grave',
        ]);

        $resposta = $this->getJson(self::BASE . '/dossie/' . $this->parte->id, $this->cabecalho())->assertOk();

        $this->assertSame($this->parte->id, $resposta->json('parte.id'));
        $this->assertSame('irregular', $resposta->json('regularidade')); // positiva -> irregular mesmo com data valida
        $this->assertNotEmpty($resposta->json('pendencias'));
        $this->assertSame('Débito em aberto', $resposta->json('pendencias.0.apontamentos.0.nome'));

        $esferas = collect($resposta->json('esferas'))->pluck('esfera');
        $this->assertContains('federal', $esferas);
    }

    public function test_dossie_de_parte_de_outra_empresa_e_404(): void
    {
        $parteAlheia = Parte::create([
            'empresa_id' => $this->outraEmpresa->id, 'tipo' => 'pj', 'razao_social' => 'Alheia', 'ativo' => true,
        ]);

        $this->getJson(self::BASE . '/dossie/' . $parteAlheia->id, $this->cabecalho($this->empresa))
            ->assertNotFound();
    }

    public function test_dossie_de_parte_inexistente_e_404(): void
    {
        $this->getJson(self::BASE . '/dossie/999999', $this->cabecalho())->assertNotFound();
    }

    // ---- relatorio / pacote (PDF) ----

    public function test_relatorio_gera_um_pdf_valido(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        $resposta = $this->getJson(self::BASE . '/dossie/' . $this->parte->id . '/relatorio', $this->cabecalho());

        $resposta->assertOk();
        $this->assertSame('application/pdf', $resposta->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $resposta->getContent());
    }

    public function test_pacote_junta_relatorio_e_certidoes_vigentes_e_o_fpdi_consegue_reabrir(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        $crf = $this->tipo('CRF — Regularidade do FGTS');
        $this->certidaoComAnexoPdf($crf, '2026-09-01', '2026-12-01');

        // Uma exigida vigente SEM arquivo -- nao pode derrubar o pacote.
        $trf = $this->tipo('Distribuição Federal (TRF)');
        Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $trf->id,
            'nome' => $trf->nome, 'data_emissao' => '2026-09-01', 'data_vencimento' => '2026-12-01',
            'resultado' => 'negativa', 'ativa' => true,
        ]);

        $resposta = $this->getJson(self::BASE . '/dossie/' . $this->parte->id . '/pacote', $this->cabecalho());

        $resposta->assertOk();
        $this->assertSame('application/pdf', $resposta->headers->get('Content-Type'));

        $bytes = $resposta->getContent();
        $this->assertStringStartsWith('%PDF', $bytes);

        $tmp = tempnam(sys_get_temp_dir(), 'pacote_teste_');
        file_put_contents($tmp, $bytes);

        $fpdi = new \setasign\Fpdi\Fpdi();
        $totalPaginas = $fpdi->setSourceFile($tmp);
        unlink($tmp);

        // Ao menos: 1+ pagina do relatorio + 1 da certidao do CRF anexada.
        $this->assertGreaterThanOrEqual(2, $totalPaginas);
    }

    public function test_pacote_de_parte_de_outra_empresa_e_404(): void
    {
        $parteAlheia = Parte::create([
            'empresa_id' => $this->outraEmpresa->id, 'tipo' => 'pj', 'razao_social' => 'Alheia', 'ativo' => true,
        ]);

        $this->getJson(self::BASE . '/dossie/' . $parteAlheia->id . '/pacote', $this->cabecalho($this->empresa))
            ->assertNotFound();
    }

    // ---- janela de "vencendo" por tipo ----

    public function test_janela_do_tipo_decide_se_a_certidao_esta_vencendo(): void
    {
        $this->getJson(self::BASE . '/painel', $this->cabecalho())->assertOk(); // semeia

        $exigidas = CertidaoCategoria::where('empresa_id', $this->empresa->id)->where('exigida', true)->get();
        $curta = $exigidas->first();
        foreach ($exigidas as $tipo) {
            Certidao::create([
                'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
                'nome' => $tipo->nome, 'data_emissao' => '2026-09-01',
                // hoje + 10 so para a de validade curta; as demais bem longe.
                'data_vencimento' => $tipo->is($curta) ? '2026-10-04' : '2026-12-31',
                'resultado' => 'negativa', 'ativa' => true,
            ]);
        }

        // Padrao (15 dias): a curta esta vencendo -> atencao.
        $linha = collect($this->getJson(self::BASE . '/painel', $this->cabecalho())->json('empresas'))->firstWhere('parte.id', $this->parte->id);
        $this->assertSame('atencao', $linha['regularidade']);
        $this->assertSame(1, $linha['vencendo']);
        $this->assertTrue($linha['proximo_vencimento_vencendo']);

        // Aviso de 5 dias no tipo: hoje + 10 ainda nao e "vencendo".
        $curta->update(['aviso_vencimento_dias' => 5]);

        $linha = collect($this->getJson(self::BASE . '/painel', $this->cabecalho())->json('empresas'))->firstWhere('parte.id', $this->parte->id);
        $this->assertSame('regular', $linha['regularidade']);
        $this->assertSame(0, $linha['vencendo']);
        $this->assertFalse($linha['proximo_vencimento_vencendo']);

        $celula = collect($this->getJson(self::BASE . '/matriz', $this->cabecalho())->json('linhas'))
            ->firstWhere('parte.id', $this->parte->id)['celulas'][$curta->id] ?? null;
        $this->assertSame('valida', $celula['situacao'] ?? null);

        $certidao = Certidao::where('categoria_id', $curta->id)->first();
        $this->assertSame('valida', $certidao->situacao);
    }
}
