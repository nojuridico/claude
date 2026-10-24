<?php

namespace App\Exceptions\Societario;

/**
 * Recusa de dominio da geracao com IA -- sempre 422, sempre com codigo.
 *
 * O codigo e o contrato com a tela: `sem_versao_vigente` manda explicar que
 * falta base, `resposta_ia_invalida` manda oferecer "Regenerar". A excecao
 * carrega tambem o `geracao_id` quando a linha de auditoria ja existe: resposta
 * quebrada tambem foi paga, e o usuario precisa poder achar o registro dela.
 */
class GeracaoIaException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $codigo,
        string $mensagem,
        public readonly array $extra = [],
    ) {
        parent::__construct($mensagem);
    }

    public static function semVersaoVigente(): self
    {
        return new self(
            'sem_versao_vigente',
            'Esta sociedade ainda não tem versão societária vigente. A geração parte sempre do '
            .'contrato em vigor: valide o ato de constituição (ou a última alteração registrada) '
            .'para que exista uma base a alterar.',
        );
    }

    /** @param array<int, string> $erros */
    public static function respostaInvalida(int $geracaoId, string $motivo, array $erros): self
    {
        return new self(
            'resposta_ia_invalida',
            'A resposta da IA não obedeceu ao formato exigido e nada foi registrado. '
            .'A geração ficou gravada para auditoria — ajuste a instrução e gere de novo.',
            ['geracao_id' => $geracaoId, 'motivo' => $motivo, 'erros' => $erros],
        );
    }

    /**
     * A resposta veio cortada no meio por bater no teto de tokens
     * (`finish_reason = "length"`), não malformada.
     *
     * Código próprio, e não `resposta_ia_invalida`, porque a causa e a saída
     * são outras: não adianta "ajustar a instrução e gerar de novo" com o
     * mesmo pedido -- ou o documento pedido encolhe (não consolidar o
     * contrato, por exemplo), ou o teto da ação sobe em `config/ia.php`.
     * Dizer "a resposta não é um JSON válido" aqui manda investigar formato
     * quando o problema é tamanho.
     */
    public static function respostaTruncada(int $geracaoId): self
    {
        return new self(
            'resposta_ia_truncada',
            'A resposta da IA excedeu o limite de tokens e veio cortada antes do fim: o documento '
            .'ficaria incompleto e nada foi registrado. A geração ficou gravada para auditoria — gere '
            .'de novo pedindo um documento mais curto (por exemplo, sem consolidar o contrato ao '
            .'final) ou peça ao suporte para aumentar o limite desta ação.',
            ['geracao_id' => $geracaoId, 'motivo' => 'limite_de_tokens'],
        );
    }

    /**
     * O contrato vigente não tinha texto extraível, o arquivo foi ao modelo
     * (o caminho de fallback de `propor()`) e o PROVEDOR recusou -- arquivo
     * que ele não aceita, PDF sem conteúdo aproveitável, erro 400 do
     * endpoint.
     *
     * Sem isto, a `RuntimeException` do `AiService` subia até o handler e
     * virava 500 com stack trace -- expondo caminho de arquivo do servidor
     * para dizer, no fim das contas, "anexe um PDF com texto". É o caminho
     * que a revisão da Tarefa 3 apontou como sem teste ponta a ponta.
     */
    public static function documentoBaseIlegivel(): self
    {
        return new self(
            'documento_base_ilegivel',
            'O contrato registrado desta sociedade não pôde ser lido: o arquivo anexado não tem texto '
            .'extraível e o provedor de IA não conseguiu interpretá-lo. Anexe ao ato da versão vigente '
            .'uma versão do contrato com texto (PDF gerado digitalmente ou DOCX, não uma digitalização) '
            .'e gere de novo.',
        );
    }

    /**
     * A obrigação tem um `tipo` que não mapeia para nenhuma entrada do
     * catálogo (C4, §17) -- ex.: `reuniao_conselho`, `integralizacao_capital`.
     * Resposta clara, não erro genérico: a pessoa cadastra o ato à mão.
     */
    public static function semDocumentoParaTipoDeObrigacao(string $tipo): self
    {
        return new self(
            'tipo_obrigacao_sem_documento',
            "Obrigações do tipo \"{$tipo}\" não têm um documento correspondente no catálogo de "
            .'geração. Cadastre o ato manualmente para cumprir esta obrigação.',
            ['tipo' => $tipo],
        );
    }

    /**
     * Um ou mais `campos_deliberacao` obrigatórios do catálogo não vieram
     * preenchidos -- nomeia exatamente quais, para a pessoa não ter de
     * adivinhar.
     *
     * @param  array<int, array{nome: string, rotulo: string}>  $camposFaltando
     */
    public static function deliberacaoIncompleta(array $camposFaltando): self
    {
        $rotulos = array_map(static fn (array $c) => $c['rotulo'], $camposFaltando);

        return new self(
            'deliberacao_incompleta',
            'Faltam dados da deliberação: ' . implode(', ', $rotulos) . '.',
            [
                'campos_faltando' => array_map(static fn (array $c) => $c['nome'], $camposFaltando),
                'campos' => $camposFaltando,
            ],
        );
    }

    /**
     * Um ou mais `campos_deliberacao` vieram preenchidos, mas em formato ou
     * valor que o catálogo não aceita -- um `selecao` fora das opções, uma
     * data fora de `AAAA-MM-DD`, um `numero`/`moeda`/`percentual` que não é
     * número. Nomeia o campo e diz o que ele espera, no mesmo padrão de
     * `deliberacaoIncompleta()`, para a pessoa não ter de adivinhar.
     *
     * @param  array<int, array{nome: string, rotulo: string, esperado: string}>  $camposInvalidos
     */
    public static function deliberacaoInvalida(array $camposInvalidos): self
    {
        $detalhes = array_map(
            static fn (array $c) => "{$c['rotulo']} (esperado: {$c['esperado']})",
            $camposInvalidos,
        );

        return new self(
            'deliberacao_invalida',
            'Dados da deliberação em formato inválido: ' . implode('; ', $detalhes) . '.',
            [
                'campos_invalidos' => array_map(static fn (array $c) => $c['nome'], $camposInvalidos),
                'campos' => $camposInvalidos,
            ],
        );
    }
}
