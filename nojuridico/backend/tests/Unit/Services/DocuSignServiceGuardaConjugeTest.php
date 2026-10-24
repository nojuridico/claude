<?php

namespace Tests\Unit\Services;

use App\Models\Documento;
use App\Models\DocumentoHistorico;
use App\Services\DocuSignService;
use PHPUnit\Framework\TestCase;

/**
 * Rodada 2 da revisao da Tarefa 1 -- residuo de C1/I4: quando uma parte N
 * esta ATIVA no envio (tem signatario com papel "PARTE_N") e o(s)
 * documento(s) do envelope tem ancora de conjuge pra ela
 * ({{ASSINATURA_CONJUGE_PARTE_N}}/{{RUBRICA_CONJUGE_PARTE_N}}), mas nenhum
 * signatario enviado tem o papel "CONJUGE_PARTE_N" correspondente, o envio
 * bloqueia (422, erro=conjuge_ausente) em vez de sair sem o conjuge que o
 * modelo exige -- a menos que $opcoes['ignorar_conjuge'] === true confirme
 * o envio mesmo assim, e nesse caso registra no historico de cada
 * documento.
 *
 * IMPORTANTE: a remocao do MARCADOR de sufixo inativo em
 * resolverBlocosAssinatura continua sendo o recurso legitimo de slot/papel
 * OPCIONAL nao usado -- essa guarda nao mexe nela, so bloqueia ANTES dela
 * ser alcancada, e so quando a parte em questao ESTA sendo usada no envio.
 *
 * Nao faz nenhuma chamada HTTP nem toca banco: as instancias de
 * DocuSignService abaixo sao subclasses anonimas com extrairTextoPlano()
 * sobrescrito (texto fixo por id de documento, sem ler arquivo), e as de
 * Documento com registrarHistorico() sobrescrito (grava numa lista em
 * memoria em vez de inserir no banco).
 */
class DocuSignServiceGuardaConjugeTest extends TestCase
{
    /** Documento "leve" -- so o id, usado como chave por obterAncorasAssinatura(). */
    private function documento(int $id): Documento
    {
        $doc = new Documento();
        $doc->id = $id;

        return $doc;
    }

    /**
     * Subclasse do DocuSignService cujo extrairTextoPlano() devolve texto
     * fixo por id de documento (sem tocar disco) e cujo
     * partesComConjugeFaltante()/aplicarGuardaConjuge() ficam publicos pra
     * chamar direto (sem Reflection, mais legivel nos testes abaixo).
     */
    private function servicoComTextos(array $textosPorId): DocuSignService
    {
        return new class($textosPorId) extends DocuSignService {
            public function __construct(private array $textosPorId) {}

            protected function extrairTextoPlano(Documento $doc): ?string
            {
                return $this->textosPorId[$doc->id] ?? null;
            }

            public function partesComConjugeFaltantePublico(array $documentos, array $papeisAtivos): array
            {
                return $this->partesComConjugeFaltante($documentos, $papeisAtivos);
            }

            public function aplicarGuardaConjugePublico(array $documentos, array $papeisAtivos, array $opcoes): ?array
            {
                return $this->aplicarGuardaConjuge($documentos, $papeisAtivos, $opcoes);
            }
        };
    }

    // ===== partesComConjugeFaltante() =====

    public function test_detecta_parte_ativa_com_ancora_de_conjuge_e_sem_signatario_conjuge(): void
    {
        $svc = $this->servicoComTextos([1 => 'Assine: {{ASSINATURA_PARTE_1}} {{ASSINATURA_CONJUGE_PARTE_1}}']);
        $doc = $this->documento(1);

        $faltantes = $svc->partesComConjugeFaltantePublico([$doc], ['PARTE_1']);

        $this->assertSame([1], $faltantes);
    }

    public function test_vazio_quando_ja_ha_signatario_conjuge_da_parte(): void
    {
        $svc = $this->servicoComTextos([1 => 'Assine: {{ASSINATURA_PARTE_1}} {{ASSINATURA_CONJUGE_PARTE_1}}']);
        $doc = $this->documento(1);

        $faltantes = $svc->partesComConjugeFaltantePublico([$doc], ['PARTE_1', 'CONJUGE_PARTE_1']);

        $this->assertSame([], $faltantes);
    }

    public function test_vazio_quando_nao_ha_ancora_de_conjuge_no_documento(): void
    {
        $svc = $this->servicoComTextos([1 => 'Assine: {{ASSINATURA_PARTE_1}}']); // so a parte, sem ancora de conjuge

        $doc = $this->documento(1);
        $faltantes = $svc->partesComConjugeFaltantePublico([$doc], ['PARTE_1']);

        $this->assertSame([], $faltantes);
    }

    // Ancora de RUBRICA_CONJUGE_PARTE_N (nao so ASSINATURA_) tambem conta.
    public function test_detecta_via_ancora_de_rubrica_do_conjuge(): void
    {
        $svc = $this->servicoComTextos([1 => '{{RUBRICA_CONJUGE_PARTE_2}}']);
        $doc = $this->documento(1);

        $faltantes = $svc->partesComConjugeFaltantePublico([$doc], ['PARTE_2']);

        $this->assertSame([2], $faltantes);
    }

    // Parte INATIVA (sem signatario nenhum com papel "PARTE_N") com ancora de
    // conjuge no documento NAO bloqueia -- e um slot/papel opcional nao
    // usado nesse envio, comportamento legitimo que resolverBlocosAssinatura
    // ja trata (remove o marcador do texto).
    public function test_nao_bloqueia_parte_inativa_mesmo_com_ancora_de_conjuge(): void
    {
        $svc = $this->servicoComTextos([1 => '{{ASSINATURA_PARTE_1}} {{ASSINATURA_CONJUGE_PARTE_1}} {{ASSINATURA_PARTE_2}} {{ASSINATURA_CONJUGE_PARTE_2}}']);
        $doc = $this->documento(1);

        // So a parte 1 esta ativa neste envio -- a parte 2 (com ancora de
        // conjuge tambem) nao participa, entao nao deveria acusar pendencia.
        $faltantes = $svc->partesComConjugeFaltantePublico([$doc], ['PARTE_1', 'CONJUGE_PARTE_1']);

        $this->assertSame([], $faltantes);
    }

    // Ancora presente em QUALQUER documento do envelope (nao so o principal)
    // conta -- ex.: um anexo que tambem precisa da assinatura do conjuge.
    public function test_detecta_ancora_presente_em_qualquer_documento_do_envelope(): void
    {
        $svc = $this->servicoComTextos([
            1 => '{{ASSINATURA_PARTE_1}}', // documento principal, sem ancora de conjuge
            2 => '{{ASSINATURA_CONJUGE_PARTE_1}}', // anexo, com ancora de conjuge
        ]);
        $doc1 = $this->documento(1);
        $doc2 = $this->documento(2);

        $faltantes = $svc->partesComConjugeFaltantePublico([$doc1, $doc2], ['PARTE_1']);

        $this->assertSame([1], $faltantes);
    }

    // ===== aplicarGuardaConjuge() =====

    public function test_aplicarGuardaConjuge_bloqueia_sem_a_flag_ignorar_conjuge(): void
    {
        $svc = $this->servicoComTextos([1 => '{{ASSINATURA_PARTE_1}} {{ASSINATURA_CONJUGE_PARTE_1}}']);
        $doc = $this->documento(1);

        $resultado = $svc->aplicarGuardaConjugePublico([$doc], ['PARTE_1'], []);

        $this->assertSame([
            'sucesso' => false,
            'erro' => 'conjuge_ausente',
            'parte' => 1,
            'mensagem' => 'O modelo exige a assinatura do cônjuge da parte 1. Adicione o signatário ou confirme o envio sem ele.',
        ], $resultado);
    }

    public function test_aplicarGuardaConjuge_passa_e_registra_historico_com_ignorar_conjuge(): void
    {
        $svc = $this->servicoComTextos([1 => '{{ASSINATURA_PARTE_1}} {{ASSINATURA_CONJUGE_PARTE_1}}']);

        $doc = new class extends Documento {
            public array $chamadasHistorico = [];

            public function registrarHistorico(string $acao, ?string $detalhes = null, ?\App\Models\User $user = null): DocumentoHistorico
            {
                $this->chamadasHistorico[] = [$acao, $detalhes];

                return new DocumentoHistorico(); // instancia solta, nao salva -- so pra satisfazer o tipo de retorno
            }
        };
        $doc->id = 1;

        $resultado = $svc->aplicarGuardaConjugePublico([$doc], ['PARTE_1'], ['ignorar_conjuge' => true]);

        $this->assertNull($resultado);
        $this->assertSame(
            [['Envio sem assinatura de cônjuge', 'Parte 1 — confirmado pelo usuário']],
            $doc->chamadasHistorico
        );
    }

    public function test_aplicarGuardaConjuge_null_quando_nao_ha_pendencia_nenhuma(): void
    {
        // Sem ancora de conjuge no documento -- nada muda, e registrarHistorico
        // nunca deveria ser chamado (nao ha nada pra "confirmar").
        $svc = $this->servicoComTextos([1 => '{{ASSINATURA_PARTE_1}}']);

        $doc = new class extends Documento {
            public array $chamadasHistorico = [];

            public function registrarHistorico(string $acao, ?string $detalhes = null, ?\App\Models\User $user = null): DocumentoHistorico
            {
                $this->chamadasHistorico[] = [$acao, $detalhes];

                return new DocumentoHistorico();
            }
        };
        $doc->id = 1;

        $resultado = $svc->aplicarGuardaConjugePublico([$doc], ['PARTE_1'], ['ignorar_conjuge' => true]);

        $this->assertNull($resultado);
        $this->assertSame([], $doc->chamadasHistorico);
    }
}
