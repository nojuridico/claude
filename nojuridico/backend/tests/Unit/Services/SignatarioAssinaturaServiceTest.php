<?php

namespace Tests\Unit\Services;

use App\Models\Documento;
use App\Models\DocumentoParte;
use App\Models\Modelo;
use App\Models\ModeloCampo;
use App\Models\Parte;
use App\Services\SignatarioAssinaturaService;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

/**
 * S23: o envio pra assinatura deve incluir automaticamente o conjuge de uma
 * parte quando o modelo do documento tem ancora {{ASSINATURA_CONJUGE_PARTE_N}}
 * (ou {{RUBRICA_CONJUGE_PARTE_N}}) pra ela, e a parte tem conjuge cadastrado.
 *
 * I4 (revisao da Tarefa 1): quando a ancora existe mas a parte NAO tem
 * conjuge cadastrado, a linha ainda entra na lista -- como placeholder
 * `pendente: true` -- em vez de ser omitida em silencio (era o
 * comportamento anterior, fixado pelo teste que este arquivo substituiu).
 *
 * Monta Documento/DocumentoParte/Parte/Modelo/ModeloCampo em memoria (via
 * setRelation, sem tocar banco) -- SignatarioAssinaturaService::montar() e
 * puramente funcional sobre relacoes ja carregadas.
 */
class SignatarioAssinaturaServiceTest extends TestCase
{
    private function parte(array $attrs): Parte
    {
        $parte = new Parte();
        $parte->forceFill(array_merge([
            'tipo' => 'pf',
            'conjuge' => false,
        ], $attrs));

        return $parte;
    }

    private function documentoParte(string $papel, Parte $parte): DocumentoParte
    {
        $dp = new DocumentoParte();
        $dp->forceFill(['papel' => $papel]);
        $dp->setRelation('parte', $parte);

        return $dp;
    }

    private function campo(string $variavel): ModeloCampo
    {
        $campo = new ModeloCampo();
        $campo->forceFill(['variavel' => $variavel]);

        return $campo;
    }

    private function documento(array $partes, array $campos = [], array $partesLabels = []): Documento
    {
        $modelo = new Modelo();
        $modelo->forceFill(['partes_labels' => $partesLabels]);
        $modelo->setRelation('campos', new Collection($campos));

        $documento = new Documento();
        $documento->setRelation('modelo', $modelo);
        $documento->setRelation('partes', new Collection($partes));

        return $documento;
    }

    public function test_inclui_conjuge_quando_ha_ancora_de_conjuge_e_parte_tem_conjuge_cadastrado(): void
    {
        $parte = $this->parte([
            'nome_fantasia' => 'João Silva',
            'email' => 'joao@example.com',
            'telefone' => '11999990000',
            'conjuge' => true,
            'conjuge_nome' => 'Maria Silva',
            'conjuge_email' => 'maria@example.com',
            'conjuge_telefone' => '11988880000',
        ]);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_1', $parte)],
            campos: [$this->campo('ASSINATURA_CONJUGE_PARTE_1')],
        );

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertCount(2, $signatarios);
        $this->assertSame('PARTE_1', $signatarios[0]['papel']);
        $this->assertSame('João Silva', $signatarios[0]['nome']);
        $this->assertFalse($signatarios[0]['pendente']);
        $this->assertSame('CONJUGE_PARTE_1', $signatarios[1]['papel']);
        $this->assertSame('Maria Silva', $signatarios[1]['nome']);
        $this->assertSame('maria@example.com', $signatarios[1]['email']);
        $this->assertSame('conjuge', $signatarios[1]['origem']);
        $this->assertFalse($signatarios[1]['pendente']);
    }

    public function test_reconhece_ancora_de_conjuge_mesmo_com_espaco_no_nome_da_variavel(): void
    {
        $parte = $this->parte([
            'nome_fantasia' => 'João Silva',
            'conjuge' => true,
            'conjuge_nome' => 'Maria Silva',
            'conjuge_email' => 'maria@example.com',
        ]);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_2', $parte)],
            campos: [$this->campo('ASSINATURA _CONJUGE_PARTE_2')],
        );

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertCount(2, $signatarios);
        $this->assertSame('CONJUGE_PARTE_2', $signatarios[1]['papel']);
    }

    public function test_nao_inclui_conjuge_quando_nao_ha_ancora_de_conjuge(): void
    {
        $parte = $this->parte([
            'nome_fantasia' => 'João Silva',
            'conjuge' => true,
            'conjuge_nome' => 'Maria Silva',
            'conjuge_email' => 'maria@example.com',
        ]);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_1', $parte)],
            campos: [$this->campo('ASSINATURA_PARTE_1')], // ancora so da parte, nao do conjuge
        );

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertCount(1, $signatarios);
    }

    // I4: ancora de conjuge existe, mas a parte NAO tem conjuge cadastrado --
    // antes esse caso era silencioso (linha nenhuma, nenhum aviso, envelope
    // saia sem o conjuge que o modelo pedia). Agora entra como placeholder
    // pendente, pro modal avisar e bloquear o envio ate ser resolvido.
    public function test_conjuge_nao_cadastrado_gera_placeholder_pendente_em_vez_de_omitir_em_silencio(): void
    {
        $parte = $this->parte([
            'nome_fantasia' => 'João Silva',
            'conjuge' => false,
        ]);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_1', $parte)],
            campos: [$this->campo('ASSINATURA_CONJUGE_PARTE_1')],
        );

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertCount(2, $signatarios);
        $this->assertSame('CONJUGE_PARTE_1', $signatarios[1]['papel']);
        $this->assertSame('conjuge', $signatarios[1]['origem']);
        $this->assertSame('', $signatarios[1]['nome']);
        $this->assertSame('', $signatarios[1]['email']);
        $this->assertTrue($signatarios[1]['pendente']);
    }

    public function test_conjuge_sem_email_ainda_entra_na_lista_com_email_vazio(): void
    {
        $parte = $this->parte([
            'nome_fantasia' => 'João Silva',
            'conjuge' => true,
            'conjuge_nome' => 'Maria Silva',
            'conjuge_email' => null,
        ]);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_1', $parte)],
            campos: [$this->campo('ASSINATURA_CONJUGE_PARTE_1')],
        );

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertCount(2, $signatarios);
        $this->assertSame('Maria Silva', $signatarios[1]['nome']);
        $this->assertSame('', $signatarios[1]['email']);
        // Cadastrado (so falta o e-mail) e diferente de "nao cadastrado"
        // (I4) -- so o segundo caso e "pendente" (sem nome NENHUM); este
        // aqui e resolvido pela validacao generica de e-mail do modal.
        $this->assertFalse($signatarios[1]['pendente']);
    }

    public function test_conjuge_de_parte_2_nao_afeta_parte_1_sem_ancora_de_conjuge(): void
    {
        $parte1 = $this->parte(['nome_fantasia' => 'Parte Um', 'conjuge' => true, 'conjuge_nome' => 'Conjuge Um', 'conjuge_email' => 'c1@example.com']);
        $parte2 = $this->parte(['nome_fantasia' => 'Parte Dois', 'conjuge' => true, 'conjuge_nome' => 'Conjuge Dois', 'conjuge_email' => 'c2@example.com']);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_1', $parte1), $this->documentoParte('PARTE_2', $parte2)],
            campos: [$this->campo('ASSINATURA_CONJUGE_PARTE_2')], // so parte 2 tem ancora de conjuge
        );

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertCount(3, $signatarios);
        $this->assertSame('PARTE_1', $signatarios[0]['papel']);
        $this->assertSame('PARTE_2', $signatarios[1]['papel']);
        $this->assertSame('CONJUGE_PARTE_2', $signatarios[2]['papel']);
    }

    public function test_pj_usa_dados_do_representante_legal(): void
    {
        $parte = $this->parte([
            'tipo' => 'pj',
            'razao_social' => 'Empresa LTDA',
            'representante_legal_nome' => 'Carlos Rep',
            'email_representante' => 'carlos@empresa.com',
        ]);
        $documento = $this->documento(partes: [$this->documentoParte('PARTE_1', $parte)]);

        $signatarios = SignatarioAssinaturaService::montar($documento);

        $this->assertSame('Carlos Rep', $signatarios[0]['nome']);
        $this->assertSame('carlos@empresa.com', $signatarios[0]['email']);
    }

    public function test_label_usa_partes_labels_do_modelo_com_fallback_para_parte_n(): void
    {
        $parte = $this->parte(['nome_fantasia' => 'João']);
        $documento = $this->documento(
            partes: [$this->documentoParte('PARTE_1', $parte)],
            partesLabels: ['PARTE_1' => 'Contratante'],
        );

        $semLabel = $this->documento(partes: [$this->documentoParte('PARTE_2', $this->parte(['nome_fantasia' => 'Maria']))]);

        $comLabel = SignatarioAssinaturaService::montar($documento);
        $fallback = SignatarioAssinaturaService::montar($semLabel);

        $this->assertSame('Contratante', $comLabel[0]['label']);
        $this->assertSame('Parte 2', $fallback[0]['label']);
    }
}
