<?php

namespace Tests\Feature\Certidoes;

use App\Mail\ParteCadastradaMail;
use App\Models\Certidao;
use App\Models\Empresa;
use App\Models\Parte;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D5 (filtro/lista/relatório por titular), D6 (visualizar o arquivo) e D2
 * (criar parte a partir do titular lido) da spec de certidoes v2.
 */
class TitularesEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes';

    private Empresa $empresa;

    private Empresa $outraEmpresa;

    private User $dono;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Titulares Endpoints', 'cnpj' => '11.222.333/0001-44',
            'email' => 'titulares-endpoints@exemplo.test', 'ativo' => true,
        ]);
        $this->outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Alheia', 'cnpj' => '55.666.777/0001-88',
            'email' => 'alheia-titulares@exemplo.test', 'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);
        // Vínculo (sem is_owner) com a empresa alheia, só pra provar que o
        // isolamento é por empresa do CONTEXTO (header), não por usuário.
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->outraEmpresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);
    }

    private function cabecalho(?Empresa $empresa = null): array
    {
        return ['X-Empresa-Id' => (string) ($empresa ?? $this->empresa)->id];
    }

    private function parte(array $atributos = []): Parte
    {
        return Parte::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pj',
            'ativo' => true,
        ], $atributos));
    }

    private function certidao(array $atributos = []): Certidao
    {
        return Certidao::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Certidão',
            'ativa' => true,
        ], $atributos));
    }

    // ---- Filtro parte_id / sem_titular ----

    public function test_filtro_parte_id_recorta_so_as_certidoes_daquela_parte(): void
    {
        Sanctum::actingAs($this->dono);

        $parte = $this->parte(['razao_social' => 'Alfa Holding']);
        $daParte = $this->certidao(['nome' => 'CND da Alfa', 'parte_id' => $parte->id]);
        $this->certidao(['nome' => 'CND de outra parte']);

        $resposta = $this->getJson(self::BASE . '?parte_id=' . $parte->id, $this->cabecalho())->assertOk();

        $this->assertSame([$daParte->id], array_column($resposta->json('data'), 'id'));
        $this->assertSame($parte->id, $resposta->json('data.0.titular.id'));
        $this->assertSame('Alfa Holding', $resposta->json('data.0.titular.nome'));
    }

    public function test_filtro_sem_titular_recorta_so_as_certidoes_sem_parte(): void
    {
        Sanctum::actingAs($this->dono);

        $parte = $this->parte(['razao_social' => 'Alfa Holding']);
        $this->certidao(['nome' => 'CND da Alfa', 'parte_id' => $parte->id]);
        $semTitular = $this->certidao(['nome' => 'CND sem titular']);

        $resposta = $this->getJson(self::BASE . '?parte_id=sem_titular', $this->cabecalho())->assertOk();

        $this->assertSame([$semTitular->id], array_column($resposta->json('data'), 'id'));
        $this->assertNull($resposta->json('data.0.titular'));
    }

    public function test_filtro_envolvido_antigo_continua_funcionando(): void
    {
        Sanctum::actingAs($this->dono);

        $alvo = $this->certidao(['nome' => 'CND antiga', 'nome_envolvidos' => 'ALFA HOLDING LTDA CNPJ 11.111.111/0001-11']);
        $this->certidao(['nome' => 'CND de outro', 'nome_envolvidos' => 'BETA LTDA CNPJ 22.222.222/0001-22']);

        $resposta = $this->getJson(self::BASE . '?envolvido=alfa', $this->cabecalho())->assertOk();

        $this->assertSame([$alvo->id], array_column($resposta->json('data'), 'id'));
    }

    // ---- GET certidoes/titulares ----

    public function test_titulares_lista_partes_com_contagem_e_sem_titular(): void
    {
        Sanctum::actingAs($this->dono);

        $alfa = $this->parte(['razao_social' => 'Alfa Holding']);
        $beta = $this->parte(['razao_social' => 'Beta Participações']);

        $this->certidao(['nome' => 'CND 1', 'parte_id' => $alfa->id]);
        $this->certidao(['nome' => 'CND 2', 'parte_id' => $alfa->id]);
        $this->certidao(['nome' => 'CND 3', 'parte_id' => $beta->id]);
        $this->certidao(['nome' => 'CND 4']);
        $this->certidao(['nome' => 'CND 5']);

        $resposta = $this->getJson(self::BASE . '/titulares', $this->cabecalho())->assertOk();

        $this->assertSame(2, $resposta->json('sem_titular'));

        $titulares = collect($resposta->json('titulares'))->keyBy('id');
        $this->assertSame(2, $titulares[$alfa->id]['total']);
        $this->assertSame(1, $titulares[$beta->id]['total']);
    }

    public function test_titulares_e_isolado_por_empresa(): void
    {
        Sanctum::actingAs($this->dono);

        $parteAlheia = Parte::create([
            'empresa_id' => $this->outraEmpresa->id, 'tipo' => 'pj',
            'razao_social' => 'Parte Alheia', 'ativo' => true,
        ]);
        Certidao::create([
            'empresa_id' => $this->outraEmpresa->id, 'nome' => 'CND alheia',
            'parte_id' => $parteAlheia->id, 'ativa' => true,
        ]);

        $resposta = $this->getJson(self::BASE . '/titulares', $this->cabecalho())->assertOk();

        $this->assertSame([], $resposta->json('titulares'));
        $this->assertSame(0, $resposta->json('sem_titular'));
    }

    // ---- POST certidoes/titulares ----

    public function test_criar_titular_cria_parte_sem_enviar_email_nem_notificacao(): void
    {
        Mail::fake();
        Notification::fake();
        Sanctum::actingAs($this->dono);

        $resposta = $this->postJson(self::BASE . '/titulares', [
            'nome' => 'Nova Empresa Titular Ltda',
            'tipo' => 'pj',
            'documento' => '11444777000161',
        ], $this->cabecalho())->assertCreated();

        $this->assertTrue($resposta->json('criada'));
        $this->assertNotNull($resposta->json('parte.id'));

        $parte = Parte::findOrFail($resposta->json('parte.id'));
        $this->assertSame($this->empresa->id, $parte->empresa_id);
        $this->assertSame('aprovada', $parte->status_cadastro);

        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_criar_titular_reaproveita_parte_existente_em_vez_de_duplicar(): void
    {
        Mail::fake();
        Sanctum::actingAs($this->dono);

        $existente = $this->parte(['razao_social' => 'Alfa Holding', 'documento' => '11.444.777/0001-61']);

        $resposta = $this->postJson(self::BASE . '/titulares', [
            'nome' => 'Alfa Holding',
            'tipo' => 'pj',
            'documento' => '11444777000161',
        ], $this->cabecalho())->assertOk();

        $this->assertFalse($resposta->json('criada'));
        $this->assertSame($existente->id, $resposta->json('parte.id'));
        $this->assertSame(1, Parte::where('empresa_id', $this->empresa->id)->count());

        Mail::assertNothingSent();
    }

    // ---- GET certidoes/{id}/arquivo ----

    public function test_arquivo_devolve_o_anexo_inline(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->dono);

        Storage::disk('public')->put('certidoes/' . $this->empresa->id . '/arquivo.pdf', '%PDF-1.4 conteudo');
        $certidao = $this->certidao([
            'nome' => 'CND com anexo',
            'anexo' => asset('storage/certidoes/' . $this->empresa->id . '/arquivo.pdf'),
        ]);

        $resposta = $this->get(self::BASE . '/' . $certidao->id . '/arquivo', $this->cabecalho());

        $resposta->assertOk();
        $this->assertStringStartsWith('inline', $resposta->headers->get('Content-Disposition'));
    }

    public function test_arquivo_bloqueia_certidao_de_outra_empresa_com_404(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->dono);

        Storage::disk('public')->put('certidoes/' . $this->outraEmpresa->id . '/arquivo.pdf', '%PDF-1.4 conteudo');
        $certidaoAlheia = Certidao::create([
            'empresa_id' => $this->outraEmpresa->id,
            'nome' => 'CND alheia',
            'anexo' => asset('storage/certidoes/' . $this->outraEmpresa->id . '/arquivo.pdf'),
            'ativa' => true,
        ]);

        // Header manda o contexto da MINHA empresa -- a certidão é da outra.
        $resposta = $this->get(self::BASE . '/' . $certidaoAlheia->id . '/arquivo', $this->cabecalho($this->empresa));

        $resposta->assertNotFound();
    }

    public function test_arquivo_rejeita_travessia_de_diretorio(): void
    {
        Sanctum::actingAs($this->dono);

        $certidao = $this->certidao([
            'nome' => 'CND com anexo malicioso',
            'anexo' => asset('storage/../../.env'),
        ]);

        $resposta = $this->get(self::BASE . '/' . $certidao->id . '/arquivo', $this->cabecalho());

        $resposta->assertNotFound();
    }
}
