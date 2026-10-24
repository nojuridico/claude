<?php

namespace App\Exceptions\Societario;

/**
 * Recusa de dominio da conferencia registrado x minuta (C3) -- sempre 422,
 * sempre com codigo. Mesmo desenho de `GeracaoIaException` (Tarefa 3): o
 * `conferencia_id` viaja na excecao quando a linha de auditoria ja existe,
 * porque resposta invalida tambem foi paga.
 */
class ConferenciaException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $codigo,
        string $mensagem,
        public readonly array $extra = [],
    ) {
        parent::__construct($mensagem);
    }

    public static function documentosAusentes(bool $semMinuta, bool $semRegistrado): self
    {
        $partes = array_filter([
            $semMinuta ? 'a minuta aprovada' : null,
            $semRegistrado ? 'o documento registrado' : null,
        ]);

        return new self(
            'documentos_ausentes',
            'Não é possível conferir: anexe ' . implode(' e ', $partes) . ' a este ato antes de conferir.',
            ['sem_minuta' => $semMinuta, 'sem_registrado' => $semRegistrado],
        );
    }

    /**
     * Nem minuta nem registrado tem texto extraivel localmente. Mandar os
     * DOIS arquivos a IA na mesma chamada dobraria o custo de uma acao que ja
     * e cara (`analisarDocumento`) -- e `AiService::analisarDocumento` so
     * aceita um arquivo por chamada. Preferimos recusar com uma explicacao
     * acionavel a arriscar uma comparacao as cegas ou uma segunda chamada de
     * IA por conferencia.
     */
    public static function baseIndisponivel(): self
    {
        return new self(
            'base_documental_indisponivel',
            'Nem a minuta nem o documento registrado têm texto legível localmente (documento escaneado, '
            .'sem camada de texto). Não é possível enviar os dois arquivos à IA na mesma conferência — '
            .'anexe uma versão com texto extraível de pelo menos um dos dois papéis.',
        );
    }

    /**
     * O papel sem texto extraivel foi ao modelo como arquivo (o caminho de
     * fallback de `conferir()`) e o PROVEDOR recusou. Mesma recusa de dominio
     * de `GeracaoIaException::documentoBaseIlegivel()` e pelo mesmo motivo:
     * sem ela, a `RuntimeException` do `AiService` vira 500 com stack trace,
     * que expoe caminho de arquivo do servidor.
     */
    public static function documentoIlegivel(string $papel): self
    {
        $nome = $papel === 'minuta' ? 'a minuta aprovada' : 'o documento registrado';

        return new self(
            'documento_ilegivel',
            "Não foi possível conferir: {$nome} não tem texto extraível e o provedor de IA não "
            .'conseguiu interpretar o arquivo. Anexe uma versão com texto (PDF gerado digitalmente ou '
            .'DOCX, não uma digitalização) e confira de novo.',
            ['papel' => $papel],
        );
    }

    /**
     * A resposta veio cortada por bater no teto de tokens, nao malformada --
     * mesmo desenho de `GeracaoIaException::respostaTruncada()` e pelo mesmo
     * motivo: a causa (tamanho) e a saida (subir o teto da acao em
     * `config/ia.php`) sao outras, e "nao e um JSON valido" mandaria
     * investigar formato.
     */
    public static function respostaTruncada(int $conferenciaId): self
    {
        return new self(
            'resposta_ia_truncada',
            'A resposta da IA excedeu o limite de tokens e veio cortada antes do fim: a conferência '
            .'ficaria incompleta e nenhuma divergência foi registrada. A conferência ficou gravada '
            .'para auditoria — peça ao suporte para aumentar o limite desta ação.',
            ['conferencia_id' => $conferenciaId, 'motivo' => 'limite_de_tokens'],
        );
    }

    /** @param array<int, string> $erros */
    public static function respostaInvalida(int $conferenciaId, array $erros): self
    {
        return new self(
            'resposta_ia_invalida',
            'A resposta da IA não obedeceu ao formato exigido e nenhuma divergência foi registrada. '
            .'A conferência ficou gravada para auditoria — tente conferir de novo.',
            ['conferencia_id' => $conferenciaId, 'erros' => $erros],
        );
    }
}
