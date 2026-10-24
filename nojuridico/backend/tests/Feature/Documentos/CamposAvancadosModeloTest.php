<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\ModeloCampo;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cobre o pedido do cliente no slide "Preview do Formulario de Geracao"
 * (Ajustes-09.26.pptx): tipos de campo de verdade (select, multiselect,
 * checkbox, radio, percentual, calculado) persistidos em modelo_campos e
 * resolvidos de ponta a ponta na geracao do documento (DocumentoController::
 * storeFromTemplate -> resolverCamposEspeciais).
 *
 * storeFromTemplate (POST /empresa/documentos/gerar) e o ponto certo pra
 * testar a resolucao: ele grava `dados_preenchidos` ja resolvido, e NAO toca
 * no arquivo do modelo (isso so acontece em finalizar()) — dispensa ter um
 * .docx real no storage pra este teste.
 */
class CamposAvancadosModeloTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Campos Avancados',
            'cnpj' => '11.222.333/0001-99',
            'email' => 'campos@exemplo.test',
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

    private function criarModelo(array $extra = []): Modelo
    {
        return Modelo::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Modelo de teste ' . uniqid(),
            'arquivo_docx' => 'modelos/inexistente.docx', // storeFromTemplate nao le o arquivo
            'tipo_template' => 'html',
            'conteudo_html' => '<p>{{texto_livre}}</p>',
            'versao' => '1.0',
            'ativo' => true,
        ], $extra));
    }

    private function criarCampo(Modelo $modelo, array $attrs): ModeloCampo
    {
        return ModeloCampo::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'modelo_id' => $modelo->id,
            'origem' => 'avulsa',
            'obrigatorio' => false,
            'mascara' => 'nenhuma',
            'tamanho' => 50,
            'ordem' => 0,
        ], $attrs));
    }

    private function gerarDocumento(Modelo $modelo, array $dadosPreenchidos): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/empresa/documentos/gerar', [
            'modelo_id' => $modelo->id,
            'titulo' => 'Documento de teste ' . uniqid(),
            'dados_preenchidos' => $dadosPreenchidos,
        ], $this->headers);
    }

    // --- Persistencia de cada tipo novo (definicao do campo, via salvarCampos) ---

    public function test_salvar_campos_persiste_cada_tipo_novo_com_suas_opcoes_e_formula(): void
    {
        $modelo = $this->criarModelo();

        $payload = [
            'campos' => [
                ['variavel' => 'plano', 'label' => 'Plano', 'tipo' => 'select', 'origem' => 'avulsa', 'opcoes' => ['Mensal', 'Anual'], 'ordem' => 0],
                ['variavel' => 'servicos', 'label' => 'Serviços', 'tipo' => 'multiselect', 'origem' => 'avulsa', 'opcoes' => ['Suporte', 'Consultoria', 'Treinamento'], 'ordem' => 1],
                ['variavel' => 'aceite', 'label' => 'Aceite', 'tipo' => 'checkbox', 'origem' => 'avulsa', 'texto_ajuda' => 'Marque se concorda', 'ordem' => 2],
                ['variavel' => 'forma_pagto', 'label' => 'Forma de pagamento', 'tipo' => 'radio', 'origem' => 'avulsa', 'opcoes' => ['Boleto', 'Cartão'], 'ordem' => 3],
                ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual', 'origem' => 'avulsa', 'ordem' => 4],
                ['variavel' => 'valor_total', 'label' => 'Valor total', 'tipo' => 'numero', 'origem' => 'avulsa', 'ordem' => 5],
                ['variavel' => 'valor_comissao', 'label' => 'Valor da comissão', 'tipo' => 'calculado', 'origem' => 'avulsa', 'formula' => '{valor_total} * {percentual_comissao} / 100', 'ordem' => 6],
            ],
        ];

        $resposta = $this->postJson("/api/empresa/modelos/{$modelo->id}/campos", $payload, $this->headers);

        $resposta->assertOk();

        $this->assertDatabaseHas('modelo_campos', ['modelo_id' => $modelo->id, 'variavel' => 'aceite', 'tipo' => 'checkbox', 'texto_ajuda' => 'Marque se concorda']);
        $this->assertDatabaseHas('modelo_campos', ['modelo_id' => $modelo->id, 'variavel' => 'valor_comissao', 'tipo' => 'calculado', 'formula' => '{valor_total} * {percentual_comissao} / 100']);
        $this->assertDatabaseHas('modelo_campos', ['modelo_id' => $modelo->id, 'variavel' => 'percentual_comissao', 'tipo' => 'percentual']);

        $campoSelect = ModeloCampo::where('modelo_id', $modelo->id)->where('variavel', 'plano')->first();
        $this->assertSame(['Mensal', 'Anual'], $campoSelect->opcoes);

        $campoMulti = ModeloCampo::where('modelo_id', $modelo->id)->where('variavel', 'servicos')->first();
        $this->assertSame(['Suporte', 'Consultoria', 'Treinamento'], $campoMulti->opcoes);
    }

    public function test_salvar_campos_rejeita_select_sem_opcoes_suficientes(): void
    {
        $modelo = $this->criarModelo();

        $resposta = $this->postJson("/api/empresa/modelos/{$modelo->id}/campos", [
            'campos' => [
                ['variavel' => 'plano', 'label' => 'Plano', 'tipo' => 'select', 'origem' => 'avulsa', 'opcoes' => ['Só uma opção'], 'ordem' => 0],
            ],
        ], $this->headers);

        $resposta->assertStatus(422);
        $this->assertDatabaseMissing('modelo_campos', ['modelo_id' => $modelo->id, 'variavel' => 'plano']);
    }

    public function test_salvar_campos_rejeita_calculado_sem_formula(): void
    {
        $modelo = $this->criarModelo();

        $resposta = $this->postJson("/api/empresa/modelos/{$modelo->id}/campos", [
            'campos' => [
                ['variavel' => 'valor_comissao', 'label' => 'Comissão', 'tipo' => 'calculado', 'origem' => 'avulsa', 'ordem' => 0],
            ],
        ], $this->headers);

        $resposta->assertStatus(422);
    }

    public function test_campo_texto_antigo_continua_sendo_salvo_normalmente(): void
    {
        // Regressao: modelo com campo tipo 'texto' (o unico tipo que existia
        // antes desta tarefa, junto com numero/moeda/data/textarea/select)
        // precisa continuar funcionando exatamente como antes.
        $modelo = $this->criarModelo();

        $resposta = $this->postJson("/api/empresa/modelos/{$modelo->id}/campos", [
            'campos' => [
                ['variavel' => 'nome_cliente', 'label' => 'Nome do cliente', 'tipo' => 'texto', 'origem' => 'avulsa', 'ordem' => 0],
            ],
        ], $this->headers);

        $resposta->assertOk();
        $this->assertDatabaseHas('modelo_campos', ['modelo_id' => $modelo->id, 'variavel' => 'nome_cliente', 'tipo' => 'texto']);
    }

    // --- Resolucao na geracao do documento (storeFromTemplate) ---

    public function test_campo_texto_antigo_nao_e_alterado_ao_gerar_documento(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'nome_cliente', 'label' => 'Nome', 'tipo' => 'texto']);

        $resposta = $this->gerarDocumento($modelo, ['nome_cliente' => 'João da Silva']);

        $resposta->assertCreated();
        $documento = Documento::find($resposta->json('documento.id'));
        $this->assertSame('João da Silva', $documento->dados_preenchidos['nome_cliente']);
    }

    public function test_percentual_e_formatado_com_sufixo_ao_gerar_documento(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);

        $resposta = $this->gerarDocumento($modelo, ['percentual_comissao' => '12,5']);

        $resposta->assertCreated();
        $documento = Documento::find($resposta->json('documento.id'));
        // Fracionario ganha 2 casas decimais fixas (ver formatarNumeroBr) —
        // so o inteiro exato ("50") fica sem ",00" a toa.
        $this->assertSame('12,50%', $documento->dados_preenchidos['percentual_comissao']);
    }

    public function test_percentual_inteiro_nao_ganha_casas_decimais_desnecessarias(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);

        $resposta = $this->gerarDocumento($modelo, ['percentual_comissao' => '50']);

        $resposta->assertCreated();
        $documento = Documento::find($resposta->json('documento.id'));
        $this->assertSame('50%', $documento->dados_preenchidos['percentual_comissao']);
    }

    public function test_percentual_aceita_os_limites_0_e_100(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);

        $zero = $this->gerarDocumento($modelo, ['percentual_comissao' => '0']);
        $zero->assertCreated();
        $this->assertSame('0%', Documento::find($zero->json('documento.id'))->dados_preenchidos['percentual_comissao']);

        $cem = $this->gerarDocumento($modelo, ['percentual_comissao' => '100']);
        $cem->assertCreated();
        $this->assertSame('100%', Documento::find($cem->json('documento.id'))->dados_preenchidos['percentual_comissao']);
    }

    public function test_percentual_acima_de_100_e_rejeitado(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);

        $resposta = $this->gerarDocumento($modelo, ['percentual_comissao' => '150']);

        $resposta->assertStatus(422);
        $this->assertDatabaseCount('documentos', 0);
    }

    public function test_percentual_negativo_e_rejeitado(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);

        $resposta = $this->gerarDocumento($modelo, ['percentual_comissao' => '-5']);

        $resposta->assertStatus(422);
    }

    public function test_percentual_nao_numerico_e_rejeitado(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);

        $resposta = $this->gerarDocumento($modelo, ['percentual_comissao' => 'abc']);

        $resposta->assertStatus(422);
    }

    public function test_checkbox_marcado_vira_sim_e_desmarcado_vira_nao(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'aceite', 'label' => 'Aceite', 'tipo' => 'checkbox']);

        $marcado = $this->gerarDocumento($modelo, ['aceite' => 'true']);
        $marcado->assertCreated();
        $this->assertSame('Sim', Documento::find($marcado->json('documento.id'))->dados_preenchidos['aceite']);

        $desmarcado = $this->gerarDocumento($modelo, ['aceite' => 'false']);
        $desmarcado->assertCreated();
        $this->assertSame('Não', Documento::find($desmarcado->json('documento.id'))->dados_preenchidos['aceite']);

        $ausente = $this->gerarDocumento($modelo, []);
        $ausente->assertCreated();
        $this->assertSame('Não', Documento::find($ausente->json('documento.id'))->dados_preenchidos['aceite']);
    }

    public function test_select_multiselect_e_radio_sao_gravados_como_texto_puro(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'plano', 'label' => 'Plano', 'tipo' => 'select', 'opcoes' => ['Mensal', 'Anual']]);
        $this->criarCampo($modelo, ['variavel' => 'servicos', 'label' => 'Serviços', 'tipo' => 'multiselect', 'opcoes' => ['Suporte', 'Consultoria']]);
        $this->criarCampo($modelo, ['variavel' => 'forma_pagto', 'label' => 'Pagamento', 'tipo' => 'radio', 'opcoes' => ['Boleto', 'Cartão']]);

        $resposta = $this->gerarDocumento($modelo, [
            'plano' => 'Anual',
            'servicos' => 'Suporte, Consultoria',
            'forma_pagto' => 'Boleto',
        ]);

        $resposta->assertCreated();
        $dados = Documento::find($resposta->json('documento.id'))->dados_preenchidos;
        $this->assertSame('Anual', $dados['plano']);
        $this->assertSame('Suporte, Consultoria', $dados['servicos']);
        $this->assertSame('Boleto', $dados['forma_pagto']);
    }

    public function test_campo_calculado_e_recalculado_no_backend_ignorando_valor_do_frontend(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'valor_total', 'label' => 'Valor total', 'tipo' => 'numero']);
        $this->criarCampo($modelo, ['variavel' => 'percentual_comissao', 'label' => 'Comissão', 'tipo' => 'percentual']);
        $this->criarCampo($modelo, [
            'variavel' => 'valor_comissao',
            'label' => 'Valor da comissão',
            'tipo' => 'calculado',
            'formula' => '{valor_total} * {percentual_comissao} / 100',
        ]);

        // O frontend manda um valor calculado (propositalmente) errado para
        // 'valor_comissao' -- o backend NUNCA deve confiar nele.
        $resposta = $this->gerarDocumento($modelo, [
            'valor_total' => '1000',
            'percentual_comissao' => '10',
            'valor_comissao' => '999999',
        ]);

        $resposta->assertCreated();
        $documento = Documento::find($resposta->json('documento.id'));
        $this->assertSame('100', $documento->dados_preenchidos['valor_comissao']);
        // Confirma tambem que o percentual referenciado foi normalizado antes
        // de entrar na formula (a formula usa o NUMERO 10, nao a string "10%").
        $this->assertSame('10%', $documento->dados_preenchidos['percentual_comissao']);
    }

    public function test_campo_calculado_com_formula_invalida_e_rejeitado(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, [
            'variavel' => 'valor_comissao',
            'label' => 'Valor da comissão',
            'tipo' => 'calculado',
            'formula' => '{campo_que_nao_existe} * 2',
        ]);

        $resposta = $this->gerarDocumento($modelo, []);

        $resposta->assertStatus(422);
        $this->assertStringContainsString('campo_que_nao_existe', $resposta->json('message'));
    }

    public function test_campo_calculado_com_divisao_por_zero_e_rejeitado(): void
    {
        $modelo = $this->criarModelo();
        $this->criarCampo($modelo, ['variavel' => 'divisor', 'label' => 'Divisor', 'tipo' => 'numero']);
        $this->criarCampo($modelo, [
            'variavel' => 'resultado',
            'label' => 'Resultado',
            'tipo' => 'calculado',
            'formula' => '100 / {divisor}',
        ]);

        $resposta = $this->gerarDocumento($modelo, ['divisor' => '0']);

        $resposta->assertStatus(422);
        $this->assertStringContainsString('Divisão por zero', $resposta->json('message'));
    }
}
