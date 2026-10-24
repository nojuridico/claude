<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Services\Societario\ContextoSocietarioService;

/**
 * Ferramenta 3: dados societarios pontuais -- capital social, quadro de
 * socios (com percentuais) e administradores.
 *
 * Responde a pergunta literal do print da proposta ("Qual o capital social
 * da Casa8?"). Nao escreve nenhuma query nova: delega inteiramente a
 * `ContextoSocietarioService::paraSociedade()`, o MESMO service que ja
 * alimenta a geracao de documento societario e a conferencia de registro (ver
 * auditoria do pedido) -- e ja aplica a regra "so o vigente" (participacao
 * encerrada e administrador destituido nunca aparecem). Reusar em vez de
 * duplicar significa que uma correcao futura na regra de "vigente" vale para
 * os dois caminhos automaticamente.
 *
 * ## Isolamento por empresa
 *
 * `empresa_id` entra direto no `where()` de `Sociedade`, nunca em
 * `$argumentos`. Sociedade nao tem conceito de pasta/sigilo -- o crivo aqui e
 * so a habilidade do modulo Societario (`societario.visualizar`), a mesma que
 * `SociedadeController` exige para a ficha da sociedade na tela.
 */
class ConsultaSocietarioFerramenta implements IaFerramentaContrato
{
    private const LIMITE_OPCOES = 10;

    public function nome(): string
    {
        return 'consultar_dados_societarios';
    }

    public function habilidade(): string
    {
        return 'societario.visualizar';
    }

    public function definicao(): array
    {
        return [
            'name' => $this->nome(),
            'description' => 'Consulta dados societarios VIGENTES de uma sociedade cadastrada no modulo Societario da '
                . 'empresa: capital social, quadro de socios com percentual de participacao e administradores em '
                . 'exercicio. Use para perguntas como "qual o capital social da [nome]", "quem sao os socios", '
                . '"qual o percentual de cada socio" ou "quem administra a empresa". So traz o que esta VIGENTE hoje '
                . '-- nunca socio ou administrador ja encerrado.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'sociedade' => [
                        'type' => 'string',
                        'description' => 'Nome, razao social, nome fantasia, CNPJ ou NIRE da sociedade a consultar. '
                            . 'Pode ser omitido quando a empresa tiver apenas UMA sociedade cadastrada no modulo Societario.',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function executar(int $empresaId, User $usuario, array $argumentos): array
    {
        $filtro = is_string($argumentos['sociedade'] ?? null) ? trim($argumentos['sociedade']) : '';

        $query = Sociedade::where('empresa_id', $empresaId)->with('parte');

        if ($filtro !== '') {
            // TUDO dentro de um unico grupo: um `orWhere` solto aqui fora
            // "vazaria" por baixo do `where('empresa_id', ...)` de cima --
            // o SQL sairia "empresa_id = ? AND EXISTS(...) OR nire LIKE ?",
            // que devolveria sociedade de OUTRA empresa so por bater o NIRE.
            // Agrupado, o resultado fica sempre "empresa_id = ? AND (EXISTS(...)
            // OR nire LIKE ?)".
            $query->where(function ($q) use ($filtro) {
                $q->whereHas('parte', function ($qp) use ($filtro) {
                    $qp->where('razao_social', 'like', "%{$filtro}%")
                        ->orWhere('nome_fantasia', 'like', "%{$filtro}%")
                        ->orWhere('documento', 'like', "%{$filtro}%");
                })->orWhere('nire', 'like', "%{$filtro}%");
            });
        }

        $sociedades = $query->get();

        if ($sociedades->isEmpty()) {
            return [
                'encontrado' => false,
                'mensagem' => $filtro !== ''
                    ? "Nenhuma sociedade encontrada para \"{$filtro}\" no módulo Societário desta empresa."
                    : 'Nenhuma sociedade cadastrada no módulo Societário desta empresa.',
            ];
        }

        if ($sociedades->count() > 1) {
            return [
                'encontrado' => false,
                'ambiguo' => true,
                'mensagem' => 'Mais de uma sociedade corresponde à busca; peça ao usuário para especificar qual.',
                'opcoes' => $sociedades->take(self::LIMITE_OPCOES)
                    ->map(fn (Sociedade $s) => $s->parte?->razao_social ?? "Sociedade #{$s->id}")
                    ->all(),
            ];
        }

        $sociedade = $sociedades->first();
        $contexto = app(ContextoSocietarioService::class)->paraSociedade($sociedade);

        return [
            'encontrado' => true,
            'sociedade' => $contexto['sociedade'],
            'quadro_societario' => $contexto['quadro'],
            'administradores' => $contexto['administracao'],
            'observacao' => 'Quadro e administradores mostram só quem está VIGENTE hoje.',
        ];
    }
}
