<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\User;

/**
 * Uma ferramenta do catalogo FECHADO de function calling do chat de IA.
 *
 * "Fechado" e a palavra que importa: cada ferramenta e um metodo PHP
 * deterministico, com schema JSON declarado, que roda uma consulta Eloquent
 * pre-escrita. O modelo nunca gera SQL nem escolhe livremente o que ler --
 * ele so pode pedir para RODAR uma destas ferramentas, com os argumentos que
 * o schema permite. Isso e o que torna o `empresa_id` inegociavel (ver
 * `executar()` abaixo): ele vem do contexto autenticado do controller, nunca
 * de um argumento que o modelo preencheria.
 *
 * Cada ferramenta e responsavel por aplicar, DENTRO da propria consulta, o
 * mesmo crivo de permissao e sigilo que o resto do sistema usa -- nunca
 * "pedir para o modelo nao mostrar". Ver `habilidade()` e os comentarios em
 * cada implementacao.
 */
interface IaFerramentaContrato
{
    /**
     * O nome pelo qual o modelo chama esta ferramenta (`tools[].function.name`
     * na API da OpenAI). Estavel: mudar quebra qualquer conversa em andamento
     * que a IA tenha decidido chamar por este nome no meio de uma resposta.
     */
    public function nome(): string;

    /**
     * A definicao no formato que a API de function calling da OpenAI espera:
     * `['name' => ..., 'description' => ..., 'parameters' => <JSON Schema>]`.
     *
     * A descricao e o unico lugar onde "ensinamos" o modelo a usar a
     * ferramenta -- por isso e verbosa e em portugues, do jeito que o
     * usuario final pergunta.
     *
     * @return array{name: string, description: string, parameters: array<string, mixed>}
     */
    public function definicao(): array;

    /**
     * A habilidade (ver PermissaoService) que autoriza o uso desta
     * ferramenta. O registro (IaFerramentaRegistro) usa isto para: (1) nao
     * nem oferecer a ferramenta ao modelo quando o usuario/empresa nao tem a
     * habilidade, e (2) checar de novo na hora de executar, em profundidade
     * -- o modelo nunca e a unica barreira.
     */
    public function habilidade(): string;

    /**
     * Executa a ferramenta e devolve um array PRONTO para virar
     * `json_encode` no `content` da mensagem `tool` mandada de volta ao
     * modelo. Nunca lanca para fora por erro de negocio esperado (ex.: nada
     * encontrado) -- isso vira um campo no array de resposta, para o modelo
     * poder dizer "nao encontrei" em vez de inventar.
     *
     * `$empresaId` e `$usuario` SEMPRE vem do contexto autenticado de quem
     * chamou (ver IaChatController::getEmpresaId / $request->user()) --
     * jamais de `$argumentos`, que e o que o modelo preencheu a partir do
     * schema de `definicao()`. Nenhum argumento desta interface aceita
     * "empresa_id" ou equivalente: e assim que a ferramenta torna
     * estruturalmente impossivel o modelo pedir dado de outra empresa.
     *
     * @param  array<string, mixed>  $argumentos  ja decodificados do JSON que o modelo mandou; forma livre, cada ferramenta valida os proprios campos.
     * @return array<string, mixed>
     */
    public function executar(int $empresaId, User $usuario, array $argumentos): array;
}
