<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\User;

/**
 * Ferramenta 5 (Camada 2, spec `2026-09-22-ia-busca-em-documentos.md`, parte D):
 * lê o texto extraído de UM documento -- o "depois ler" da decisão "localizar,
 * depois ler". Existe para o modelo CONFIRMAR (ou descartar) um candidato que
 * `buscar_em_documentos` encontrou: um trecho batido por palavra-chave não é
 * prova de que a cláusula/informação existe, então a resposta final precisa
 * ter vindo de uma leitura, não só da busca.
 *
 * ## Isolamento por empresa e sigilo de pasta
 *
 * O `documento_id` vem do MODELO (normalmente o `documento_id` de um
 * candidato que `buscar_em_documentos` devolveu antes) -- por isso a
 * consulta abaixo passa por `Documento::where(...)`, nunca direto por
 * `DocumentoTexto`: `Documento` carrega o global scope de sigilo
 * (`PastaSigilosaScope`, via `RespeitaPastaSigilosa`), e `empresa_id` entra
 * de novo direto no `where()` (defesa em profundidade, mesmo padrão das
 * outras ferramentas). Pedir o id de um documento de outra empresa OU de uma
 * pasta sigilosa sem acesso liberado simplesmente não encontra nada -- a
 * ferramenta devolve "não encontrado", nunca o texto.
 */
class LerDocumentoFerramenta implements IaFerramentaContrato
{
    /**
     * Teto de caracteres do texto devolvido por chamada. ~200.000 caracteres
     * ~= 50.000 tokens (mesma estimativa grosseira de `tokens_estimados`,
     * `ceil(mb_strlen/4)`) -- generoso o bastante para cobrir um contrato de
     * centenas de páginas quase inteiro (a spec conta com os 1.050.000
     * tokens de contexto do Luna para isso), mas ainda finito: sem teto, uma
     * única chamada poderia consumir sozinha boa parte do contexto
     * disponível numa troca que também carrega o histórico da conversa e
     * pode incluir várias chamadas de ferramenta (busca + leitura de mais de
     * um candidato) antes do modelo responder.
     */
    private const LIMITE_CARACTERES = 200_000;

    public function nome(): string
    {
        return 'ler_documento';
    }

    public function habilidade(): string
    {
        return 'arquivos.visualizar';
    }

    public function definicao(): array
    {
        return [
            'name' => $this->nome(),
            'description' => 'Lê o texto extraído de UM documento específico, pelo documento_id (normalmente o de um '
                . 'candidato retornado por buscar_em_documentos). Use SEMPRE antes de afirmar que uma cláusula ou '
                . 'informação existe (ou não existe) num documento -- o trecho da busca é só um indício, esta '
                . 'ferramenta confirma. Se o documento for muito grande, o texto pode vir CORTADO (campo "truncado"); '
                . 'nesse caso não afirme ausência com base só na parte lida.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'documento_id' => [
                        'type' => 'integer',
                        'description' => 'Id do documento a ler (ver documento_id nos candidatos de buscar_em_documentos, '
                            . 'ou nos resultados de consultar_documentos).',
                    ],
                ],
                'required' => ['documento_id'],
            ],
        ];
    }

    public function executar(int $empresaId, User $usuario, array $argumentos): array
    {
        $documentoId = $argumentos['documento_id'] ?? null;

        if (!is_numeric($documentoId)) {
            return ['erro' => 'documento_id_invalido', 'mensagem' => 'Informe o documento_id de um documento válido.'];
        }

        // empresa_id direto no where -- nunca só o global scope (mesma
        // defesa em profundidade das outras ferramentas). O crivo de
        // sigilo (PastaSigilosaScope) roda por baixo do `Documento::where`
        // aqui: documento de pasta sigilosa sem acesso liberado para este
        // usuário não é encontrado, como se não existisse.
        $documento = Documento::where('id', (int) $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return [
                'encontrado' => false,
                'mensagem' => 'Documento não encontrado, ou você não tem acesso a ele.',
            ];
        }

        $registroDeTexto = DocumentoTexto::where('documento_id', $documento->id)
            ->where('status', DocumentoTexto::STATUS_PRONTO)
            ->first();

        if (!$registroDeTexto || !$registroDeTexto->texto) {
            return [
                'encontrado' => true,
                'documento_id' => $documento->id,
                'titulo' => $documento->titulo,
                'texto_disponivel' => false,
                'mensagem' => 'O texto deste documento ainda não está disponível para leitura (extração pendente, '
                    . 'sem texto extraível ou falhou).',
            ];
        }

        $texto = $registroDeTexto->texto;
        $truncado = mb_strlen($texto) > self::LIMITE_CARACTERES;
        $textoDevolvido = $truncado ? mb_substr($texto, 0, self::LIMITE_CARACTERES) : $texto;

        return [
            'encontrado' => true,
            'documento_id' => $documento->id,
            'titulo' => $documento->titulo,
            'status_documento' => $documento->status,
            'paginas' => $registroDeTexto->paginas,
            'texto_disponivel' => true,
            'texto' => $textoDevolvido,
            'truncado' => $truncado,
            // Metadado para o IaChatController linkar o documento no
            // frontend (ver docblock equivalente em BuscarEmDocumentosFerramenta).
            'documentos_referenciados' => [['id' => $documento->id, 'titulo' => $documento->titulo]],
            'observacao' => $truncado
                ? 'O documento é maior que o limite de leitura desta ferramenta; o texto abaixo foi CORTADO no '
                    . 'limite -- não afirme que uma cláusula ou informação está ausente com base só nesta parte.'
                : 'Texto completo extraído do arquivo atual deste documento.',
        ];
    }
}
