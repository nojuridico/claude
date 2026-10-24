<?php

namespace App\Services\Certidoes;

/**
 * O prompt de analise de certidao por IA -- D3 da spec de certidoes v2.
 *
 * Existia DUPLICADO em `CertidaoController::analisarAnexoComIa` e
 * `analisarArquivoComIa` (o mesmo texto, colado duas vezes). Agora mora aqui
 * uma vez so, e o formato do JSON pedido mudou: em vez de um
 * `nome_envolvidos` de texto livre (que a IA preenchia concatenando titular
 * + socios + holding com " | ", e o cliente tinha que editar a mao para
 * "deixar só a primeira"), a IA devolve um `titular` estruturado (o único, a
 * quem a certidao se refere) e uma lista separada de `outros_envolvidos`.
 *
 * O que NAO muda: as regras de data/apontamento/gravidade que já
 * funcionavam -- só o campo de "a quem se refere" foi reformulado.
 */
class ExtracaoCertidaoIa
{
    /**
     * @param  array<int, string>  $categoriasExistentes  nomes das categorias ativas da empresa (legado -- ver D3 da v2)
     * @param  array<int, array{id: int, nome: string, descricao: string}>  $tiposCatalogo  o catalogo de tipos da empresa (C1 da v3)
     */
    public function montarSystemPrompt(array $categoriasExistentes, array $tiposCatalogo = []): string
    {
        $listaCategorias = count($categoriasExistentes) > 0
            ? implode(', ', $categoriasExistentes)
            : '(nenhuma categoria cadastrada ainda)';

        $listaTipos = count($tiposCatalogo) > 0
            ? implode("\n", array_map(
                fn (array $t) => "- id {$t['id']}: {$t['nome']}" . ($t['descricao'] !== '' ? " ({$t['descricao']})" : ''),
                $tiposCatalogo
            ))
            : '(nenhum tipo cadastrado ainda)';

        return <<<SYSTEM
Você é um assistente jurídico especializado em análise de certidões brasileiras.
Analise o documento fornecido e extraia as informações relevantes.

Responda APENAS em formato JSON válido, sem markdown, sem blocos de código, apenas o JSON puro.
Use o seguinte formato:
{
    "nome": "nome canônico da certidão (ex: Certidão Negativa de Débitos Trabalhistas)",
    "orgao_emissor": "órgão que emitiu (ex: Receita Federal do Brasil)",
    "titular": {
        "nome": "nome da pessoa/empresa a quem a certidão se refere, ou null",
        "tipo": "pj ou pf, ou null se não identificado",
        "documento": "só os dígitos que APARECEM no documento (CNPJ ou CPF) -- NUNCA complete o que não estiver escrito. Se só a raiz (8 dígitos) do CNPJ aparecer, mande só ela. Use null se nenhum documento aparecer."
    },
    "outros_envolvidos": ["nomes de outras pessoas/empresas citadas, que NÃO são o titular (sócios, procuradores, etc.) -- array vazio se não houver"],
    "categoria_sugerida": "uma categoria da lista abaixo que combine, ou um nome curto novo se nenhuma combinar",
    "tipo_id": "o ID (numero) do tipo da lista TIPOS DO CATALOGO que combine com esta certidão, ou null se nenhum combinar",
    "data_emissao": "YYYY-MM-DD ou null se não encontrado",
    "data_vencimento": "YYYY-MM-DD ou null -- só preencha se a certidão DECLARAR uma validade/vencimento no próprio texto",
    "possui_apontamentos": true ou false,
    "resultado": "negativa (sem nenhum apontamento/débito), positiva (com apontamento/débito), positiva_efeito_negativa (tem apontamento mas a própria certidão diz que tem efeito de negativa), ou indeterminado (não deu para saber)",
    "apontamentos": [
        {
            "nome": "Descrição curta do apontamento/pendência",
            "descricao_apontamento": "Detalhes do apontamento",
            "gravidade": "leve" ou "medio" ou "grave"
        }
    ]
}

CATEGORIAS JÁ CADASTRADAS NESTA EMPRESA (prefira uma destas em categoria_sugerida quando fizer sentido): {$listaCategorias}

TIPOS DO CATALOGO (escolha o "tipo_id" que combina com o nome/conteúdo desta certidão; null se nenhum combinar):
{$listaTipos}

REGRAS PARA O CAMPO titular:
1. O titular é a pessoa/empresa a quem a certidão SE REFERE -- o executado, requerido, contribuinte, pesquisado. NUNCA o órgão emissor, o advogado, nem um sócio apenas citado.
2. Se houver vários nomes no documento, o titular é o PRIMEIRO/PRINCIPAL -- os demais vão em "outros_envolvidos", nunca junto do titular.
3. O campo "documento" traz SÓ os dígitos que aparecem de verdade no papel. NUNCA invente ou complete um CNPJ -- uma certidão federal às vezes só traz a raiz (8 dígitos, sem filial); nesse caso mande só os 8 dígitos, e NUNCA complete com "0001" ou "0000". Sem nenhum dígito visível, use null.
4. Pessoa jurídica: "tipo": "pj". Pessoa física: "tipo": "pf".
5. Sem titular identificável, use "titular": {"nome": null, "tipo": null, "documento": null}.

Se a certidão for NEGATIVA (sem pendências), defina possui_apontamentos como false, resultado como "negativa" e apontamentos como array vazio.
Se for POSITIVA ou com ressalvas, extraia os apontamentos encontrados e defina resultado como "positiva" (ou "positiva_efeito_negativa" quando a própria certidão declarar esse efeito).
Se não conseguir identificar algum campo, use null.
SYSTEM;
    }

    public function montarPromptUsuario(): string
    {
        return 'Analise este documento de certidão e extraia todas as informações relevantes no formato JSON solicitado.';
    }

    /**
     * Limpa cercas de bloco de código (```json ... ```) que a IA às vezes
     * devolve mesmo pedindo "sem markdown" e decodifica o JSON.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException  quando a resposta não é um JSON válido
     */
    public function processarResposta(string $resultado): array
    {
        $resultado = preg_replace('/^```json?\s*/i', '', $resultado);
        $resultado = preg_replace('/\s*```\s*$/', '', (string) $resultado);
        $resultado = trim((string) $resultado);

        $dados = json_decode($resultado, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($dados)) {
            throw new \RuntimeException('A IA não conseguiu analisar o documento corretamente.');
        }

        return $dados;
    }
}
