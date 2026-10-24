<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\OperacaoCategoria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 4 (Ajustes Finais, decisao 2): `tipo_operacao` virou combobox no
 * front (categorias da empresa + "Outra..."). O backend so precisa
 * capitalizar quando o valor NAO bate com uma categoria do catalogo — o
 * que cobre tanto o texto livre digitado em "Outra..." quanto o valor que a
 * IA preencheu e nao esta na lista.
 */
class TipoOperacaoComboboxTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Operacao Combobox',
            'cnpj' => '33.333.333/0001-33',
            'email' => 'operacao@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_texto_livre_e_capitalizado_ao_criar_documento(): void
    {
        $response = $this->postJson('/api/empresa/documentos', [
            'titulo' => 'Contrato de TI',
            'tipo_operacao' => 'prestação de serviços de TI',
        ], $this->headers);

        $response->assertCreated();
        $documento = Documento::where('titulo', 'Contrato de TI')->firstOrFail();
        $this->assertSame('Prestação de Serviços de TI', $documento->tipo_operacao);
    }

    public function test_texto_livre_e_capitalizado_ao_atualizar_documento(): void
    {
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'locação e venda',
        ], $this->headers)->assertOk();

        $this->assertSame('Locação e Venda', $documento->fresh()->tipo_operacao);
    }

    public function test_valor_que_bate_com_categoria_do_catalogo_nao_e_alterado(): void
    {
        OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresa->id,
            'nome' => 'compra e venda',
        ]);

        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'compra e venda',
        ], $this->headers)->assertOk();

        // A categoria do catalogo e a fonte da capitalizacao — o backend nao
        // sobrescreve um valor que ja bate (case-insensitive) com ela.
        $this->assertSame('compra e venda', $documento->fresh()->tipo_operacao);
    }

    public function test_valor_da_ia_fora_da_lista_continua_aceito_e_capitalizado(): void
    {
        // Simula o backend recebendo, no PUT de metadados, um valor que a IA
        // sugeriu no front (endpoint de analise nao muda) e que nao esta no
        // catalogo da empresa.
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'consultoria jurídica avulsa',
        ], $this->headers)->assertOk();

        $this->assertSame('Consultoria Jurídica Avulsa', $documento->fresh()->tipo_operacao);
    }

    public function test_sigla_de_dominio_e_preservada_ao_capitalizar(): void
    {
        // Fix round 1 (revisao Important #1): "CNPJ"/"NDA" nao podem virar
        // "Cnpj"/"Nda" so por terem mais de 3 letras.
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'acordo de NDA envolvendo CNPJ e LGPD',
        ], $this->headers)->assertOk();

        $this->assertSame(
            'Acordo de NDA Envolvendo CNPJ e LGPD',
            $documento->fresh()->tipo_operacao
        );
    }

    public function test_sigla_no_limite_superior_de_5_letras_e_preservada(): void
    {
        // ISSQN — sigla tributaria real de 5 letras: extremo de cima da
        // faixa (2 a 5) que ainda conta como sigla preservada.
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'declaração de ISSQN',
        ], $this->headers)->assertOk();

        $this->assertSame('Declaração de ISSQN', $documento->fresh()->tipo_operacao);
    }

    public function test_palavra_toda_maiuscula_com_6_ou_mais_letras_e_capitalizada_normalmente(): void
    {
        // Do outro lado do limite (6+ letras) ja nao da pra distinguir sigla
        // de palavra digitada em caps lock — capitaliza normal.
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'CONTRATO DE LOCAÇÃO',
        ], $this->headers)->assertOk();

        $this->assertSame('Contrato de Locação', $documento->fresh()->tipo_operacao);
    }

    public function test_string_vazia_nao_quebra_a_normalizacao(): void
    {
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_operacao' => 'Locação',
        ]);

        // O middleware padrao do Laravel converte string vazia em null antes
        // da validacao — o PUT limpa a operacao do documento.
        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => '',
        ], $this->headers)->assertOk();

        $this->assertNull($documento->fresh()->tipo_operacao);
    }
}
