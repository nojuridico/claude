<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\Empresa;
use App\Models\Parte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `certidoes:organizar --revalidar-titular` -- defeito real do legado: a IA
 * antiga vinculou duas "Certidão Simplificada" de EMPRESAS DIFERENTES (NIREs
 * e CNPJs diferentes) ao MESMO titular. Esta opção reconfere o titular de
 * cada certidão com PDF pelo documento lido no PRÓPRIO texto
 * (`ExtratorDocumentoTitular` + `TitularResolver`) e corrige quando aponta
 * pra uma Parte diferente -- ANTES da reconstrução do C3.
 */
class RevalidarTitularCommandTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Revalidação', 'cnpj' => '11.222.333/0001-44',
            'email' => 'revalidar@exemplo.test', 'ativo' => true,
        ]);
    }

    /** Um PDF de verdade (FPDF) com o texto dado, uma linha por Cell. */
    private function anexarPdfComTexto(Certidao $certidao, string $texto): void
    {
        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 11);
        foreach (explode("\n", $texto) as $linha) {
            $pdf->Cell(0, 6, trim($linha), 0, 1);
        }
        $bytes = $pdf->Output('S');

        $path = "certidoes/{$this->empresa->id}/certidao_{$certidao->id}.pdf";
        Storage::disk('public')->put($path, $bytes);

        $certidao->update(['anexo' => asset('storage/' . $path)]);
    }

    public function test_corrige_titular_quando_cnpj_do_texto_aponta_pra_outra_parte(): void
    {
        $parteErrada = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Errada Ltda', 'documento' => '12.345.678/0001-95', 'ativo' => true,
        ]);
        $parteCerta = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Certa Ltda', 'documento' => '50.166.848/0001-63', 'ativo' => true,
        ]);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parteErrada->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, "CERTIDAO SIMPLIFICADA\nEMPRESA CERTA LTDA\nCNPJ: 50.166.848/0001-63\n");

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
        ])
            ->expectsOutputToContain('titular corrigido pelo PDF')
            ->expectsOutputToContain('titulares corrigidos pelo PDF: 1')
            ->assertExitCode(0);

        $this->assertSame($parteCerta->id, $certidao->fresh()->parte_id);
    }

    public function test_nao_mexe_quando_titular_ja_esta_correto(): void
    {
        $parteCerta = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Certa Ltda', 'documento' => '50.166.848/0001-63', 'ativo' => true,
        ]);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parteCerta->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, "CERTIDAO SIMPLIFICADA\nEMPRESA CERTA LTDA\nCNPJ: 50.166.848/0001-63\n");

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
        ])
            ->expectsOutputToContain('titulares corrigidos pelo PDF: 0')
            ->assertExitCode(0);

        $this->assertSame($parteCerta->id, $certidao->fresh()->parte_id);
    }

    public function test_documento_do_texto_sem_parte_correspondente_vira_conferir_sem_criar_parte(): void
    {
        $parteQualquer = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Qualquer Ltda', 'ativo' => true,
        ]);

        $totalPartesAntes = Parte::where('empresa_id', $this->empresa->id)->count();

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parteQualquer->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        // CNPJ válido, mas de uma empresa que não tem Parte cadastrada nesta empresa.
        $this->anexarPdfComTexto($certidao, "CERTIDAO SIMPLIFICADA\nOUTRA EMPRESA LTDA\nCNPJ: 99.887.766/0001-05\n");

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
        ])
            // Nota: não checar também a substring genérica "conferir" aqui --
            // o mock de output do Laravel casa cada chamada com a PRIMEIRA
            // expectativa de substring que bater, então uma checagem por
            // "conferir" (que também aparece dentro de "titulares a
            // conferir: 1") "rouba" o match da linha do resumo e o teste
            // falha mesmo com as duas linhas presentes no output real.
            ->expectsOutputToContain('não casa com nenhuma parte da empresa -- conferir.')
            ->expectsOutputToContain('titulares a conferir: 1')
            ->assertExitCode(0);

        // Não mexeu no titular, e não criou parte nova.
        $this->assertSame($parteQualquer->id, $certidao->fresh()->parte_id);
        $this->assertSame($totalPartesAntes, Parte::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_sem_cnpj_no_texto_nao_mexe_no_titular(): void
    {
        $parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Sem CNPJ no Texto Ltda', 'ativo' => true,
        ]);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parte->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, "CERTIDAO SIMPLIFICADA\nNIRE: 35224272267\nDATA DA CONSTITUICAO: 18/05/2010\n");

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
        ])
            ->expectsOutputToContain('titulares corrigidos pelo PDF: 0')
            ->expectsOutputToContain('titulares a conferir: 0')
            ->assertExitCode(0);

        $this->assertSame($parte->id, $certidao->fresh()->parte_id);
    }

    public function test_ignora_cnpj_de_socio_em_secao_de_quadro_societario(): void
    {
        $parteCerta = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Certa Ltda', 'ativo' => true,
        ]);
        $parteSocio = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Sócio Pessoa Jurídica Ltda', 'documento' => '99.887.766/0001-05', 'ativo' => true,
        ]);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parteCerta->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, <<<'TXT'
            CERTIDAO SIMPLIFICADA
            NIRE: 35224272267
            DATA DA CONSTITUICAO: 18/05/2010
            QUADRO SOCIETARIO
            SOCIO: SOCIO PESSOA JURIDICA LTDA CNPJ: 99.887.766/0001-05
            TXT);

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
        ])
            ->expectsOutputToContain('titulares corrigidos pelo PDF: 0')
            ->expectsOutputToContain('titulares a conferir: 0')
            ->assertExitCode(0);

        // Não reatribuiu ao sócio -- o CNPJ dele foi ignorado (seção societária).
        $this->assertSame($parteCerta->id, $certidao->fresh()->parte_id);
        $this->assertNotSame($parteSocio->id, $certidao->fresh()->parte_id);
    }

    /**
     * O caso real da spec: duas "Certidão Simplificada" da JUCESP no MESMO
     * titular (erro da IA antiga), mas o texto de cada uma traz um NIRE e um
     * CNPJ (mais abaixo, antes do quadro societário) de empresas
     * DIFERENTES -- devem ir para titulares diferentes.
     */
    public function test_duas_simplificadas_no_mesmo_titular_vao_para_titulares_diferentes(): void
    {
        $tituladoErrado = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Titular Errado (Legado) Ltda', 'ativo' => true,
        ]);
        $parteA = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa A Ltda', 'documento' => '50.166.848/0001-63', 'ativo' => true,
        ]);
        $parteB = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa B Ltda', 'documento' => '12.345.678/0001-95', 'ativo' => true,
        ]);

        $preenchimento = str_repeat('Texto de preenchimento sem nenhum documento aqui. ', 60);

        $simplificadaA = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $tituladoErrado->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($simplificadaA, "CERTIDAO SIMPLIFICADA\nEMPRESA A LTDA\nNIRE 35224272267\nDATA DA CONSTITUICAO 18/05/2010\nCNPJ: 50.166.848/0001-63\n");

        $simplificadaB = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $tituladoErrado->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($simplificadaB, "CERTIDAO SIMPLIFICADA\nEMPRESA B LTDA\nNIRE 35603203077\nCONSTITUICAO 08/06/2021\nCNPJ: 12.345.678/0001-95\n");

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
        ])
            ->expectsOutputToContain('titulares corrigidos pelo PDF: 2')
            ->assertExitCode(0);

        $this->assertSame($parteA->id, $simplificadaA->fresh()->parte_id);
        $this->assertSame($parteB->id, $simplificadaB->fresh()->parte_id);
        $this->assertNotSame($simplificadaA->fresh()->parte_id, $simplificadaB->fresh()->parte_id);
    }

    public function test_sem_a_opcao_nao_reconfere_titular_nenhum(): void
    {
        $parteErrada = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Errada Ltda', 'ativo' => true,
        ]);
        $parteCerta = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Certa Ltda', 'documento' => '50.166.848/0001-63', 'ativo' => true,
        ]);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parteErrada->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, "CERTIDAO SIMPLIFICADA\nEMPRESA CERTA LTDA\nCNPJ: 50.166.848/0001-63\n");

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame($parteErrada->id, $certidao->fresh()->parte_id, 'Sem --revalidar-titular, o titular não deve mudar.');
        unset($parteCerta);
    }

    public function test_dry_run_com_revalidar_titular_nao_grava_nada(): void
    {
        $parteErrada = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Errada Ltda', 'ativo' => true,
        ]);
        Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Empresa Certa Ltda', 'documento' => '50.166.848/0001-63', 'ativo' => true,
        ]);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parteErrada->id,
            'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, "CERTIDAO SIMPLIFICADA\nEMPRESA CERTA LTDA\nCNPJ: 50.166.848/0001-63\n");

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--revalidar-titular' => true,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('titulares corrigidos pelo PDF: 1')
            ->assertExitCode(0);

        $this->assertSame($parteErrada->id, $certidao->fresh()->parte_id, 'dry-run não grava nada.');
    }
}
