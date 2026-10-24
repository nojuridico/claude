<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\User;
use App\Services\PermissaoService;
use Illuminate\Support\Facades\Log;

/**
 * O catalogo FECHADO de ferramentas de consulta do chat de IA, e o unico
 * ponto que sabe quais existem.
 *
 * Duas responsabilidades, as duas em nome de seguranca:
 *
 * 1) `disponiveisPara()` decide quais ferramentas OFERECER ao modelo para
 *    esta empresa/usuario -- quem nao tem a habilidade nem fica sabendo que
 *    a ferramenta existe (o modelo so pode chamar por nome uma ferramenta
 *    que apareceu em `tools` na requisicao).
 *
 * 2) `executar()` confere a habilidade de NOVO, na hora de rodar -- em
 *    profundidade, nao so confiando na lista que foi oferecida. `$argumentos`
 *    aqui e sempre o que o MODELO mandou; `$empresaId`/`$usuario` sao sempre
 *    o contexto autenticado de quem chamou o chat, nunca dado do modelo.
 */
class IaFerramentaRegistro
{
    /** @var array<class-string<IaFerramentaContrato>> */
    private const CLASSES = [
        ConsultaDocumentosFerramenta::class,
        ConsultaPrazosFerramenta::class,
        ConsultaSocietarioFerramenta::class,
        // Camada 2 (spec 2026-09-22-ia-busca-em-documentos.md, parte D):
        // busca por palavra em varios documentos, depois leitura de um so
        // para confirmar -- sempre as duas juntas, ver INSTRUCAO_FERRAMENTAS
        // em IaChatController.
        BuscarEmDocumentosFerramenta::class,
        LerDocumentoFerramenta::class,
    ];

    /** @return array<int, IaFerramentaContrato> */
    public static function disponiveisPara(int $empresaId, User $usuario): array
    {
        return array_values(array_filter(
            array_map(static fn (string $classe) => new $classe(), self::CLASSES),
            static fn (IaFerramentaContrato $f) => PermissaoService::pode($usuario, $empresaId, $f->habilidade())
        ));
    }

    /**
     * @param  array<int, IaFerramentaContrato>  $ferramentas
     * @return array<int, array{name: string, description: string, parameters: array<string, mixed>}>
     */
    public static function schemas(array $ferramentas): array
    {
        return array_map(static fn (IaFerramentaContrato $f) => $f->definicao(), $ferramentas);
    }

    /**
     * Executa, pelo nome, a ferramenta que o modelo pediu. Nunca lanca para
     * fora: uma ferramenta desconhecida, sem permissao ou que falhou vira um
     * array de erro, que e o que volta ao modelo na mensagem `tool` -- ele
     * responde "nao encontrei"/"nao consigo consultar isso" em vez de a
     * conversa quebrar com 500.
     *
     * @param  array<int, IaFerramentaContrato>  $ferramentas  as mesmas OFERECIDAS nesta chamada (ver disponiveisPara)
     * @param  array<string, mixed>  $argumentos  decodificado do JSON que o MODELO mandou -- nunca contem empresa_id
     * @return array<string, mixed>
     */
    public static function executar(array $ferramentas, int $empresaId, User $usuario, string $nome, array $argumentos): array
    {
        foreach ($ferramentas as $ferramenta) {
            if ($ferramenta->nome() !== $nome) {
                continue;
            }

            // Checagem em profundidade: mesmo que `disponiveisPara()` ja
            // tenha filtrado antes, confere de novo aqui -- o modelo nao e a
            // unica barreira entre o pedido e o dado.
            if (!PermissaoService::pode($usuario, $empresaId, $ferramenta->habilidade())) {
                return ['erro' => 'sem_permissao', 'mensagem' => 'Você não tem permissão para consultar este dado.'];
            }

            try {
                return $ferramenta->executar($empresaId, $usuario, $argumentos);
            } catch (\Throwable $e) {
                Log::warning('IA: falha ao executar ferramenta de chat', [
                    'ferramenta' => $nome,
                    'empresa_id' => $empresaId,
                    'erro' => $e->getMessage(),
                ]);

                return ['erro' => 'falha_ao_consultar', 'mensagem' => 'Não foi possível consultar esse dado agora.'];
            }
        }

        return ['erro' => 'ferramenta_desconhecida', 'mensagem' => "A ferramenta \"{$nome}\" não existe."];
    }
}
