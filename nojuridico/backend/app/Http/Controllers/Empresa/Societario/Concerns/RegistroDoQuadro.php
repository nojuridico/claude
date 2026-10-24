<?php

namespace App\Http\Controllers\Empresa\Societario\Concerns;

use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Services\Societario\QuadroService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * O que participacoes e administracoes fazem igual: escopo por empresa, as
 * barreiras dos registros temporais e o formato das respostas.
 *
 * Os dois controllers sao o mesmo fluxo sobre tabelas diferentes; sem isto a
 * segunda copia envelheceria diferente da primeira.
 */
trait RegistroDoQuadro
{
    protected function getEmpresaId(Request $request): int
    {
        return (int) $request->attributes->get('empresa_id');
    }

    /** A sociedade da empresa do contexto, ou null (o chamador responde 404). */
    protected function acharSociedade(Request $request, int $id): ?Sociedade
    {
        return Sociedade::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();
    }

    /** A Parte tem de ser da MESMA empresa; id alheio e 404, nunca 403. */
    protected function acharParteDaEmpresa(Request $request, int $parteId): ?Parte
    {
        return Parte::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $parteId)
            ->first();
    }

    protected function naoEncontrado(string $mensagem): JsonResponse
    {
        return response()->json(['message' => $mensagem], 404);
    }

    protected function erro(string $codigo, string $mensagem): JsonResponse
    {
        return response()->json(['message' => $mensagem, 'codigo' => $codigo], 422);
    }

    // --------------------------------------------------------- barreiras

    /**
     * Registro nascido de um ato so muda pelo ato.
     *
     * O ato e a fonte: sua validacao criou esta linha e um dia vai encerra-la.
     * Deixar a tela editar por fora faria o registro divergir do documento que
     * o originou -- e o documento e o que vale na Junta.
     */
    protected function barrarRegistroDeAto(?int $atoId): ?JsonResponse
    {
        if (!$atoId) {
            return null;
        }

        return $this->erro(
            'registro_de_ato',
            'Este registro veio de um ato societário e só pode ser alterado pelo ato.'
        );
    }

    /** Registro encerrado e historia: nao se edita nem se apaga (criterio 8). */
    protected function barrarEncerrado(ParticipacaoSocietaria|AdministracaoSocietaria $registro): ?JsonResponse
    {
        if ($registro->estaVigente()) {
            return null;
        }

        return $this->erro(
            'registro_encerrado',
            'Este registro está encerrado e não pode mais ser alterado.'
        );
    }

    /**
     * Campos que nenhuma edicao toca, nem em registro vigente.
     *
     * `has()` pega tambem o campo enviado como null: mandar `data_inicio: null`
     * e uma tentativa de edicao como qualquer outra.
     *
     * @param string[] $campos
     */
    protected function barrarImutaveis(Request $request, array $campos): ?JsonResponse
    {
        foreach ($campos as $campo) {
            if ($request->has($campo)) {
                return $this->erro(
                    'campo_imutavel',
                    "O campo \"{$campo}\" não pode ser alterado depois do cadastro.",
                );
            }
        }

        return null;
    }

    /** Traduz os codigos do QuadroService em 422 com mensagem. */
    protected function erroDoServico(RuntimeException $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'registro_encerrado' => $this->erro(
                'registro_encerrado',
                'Este registro já está encerrado.'
            ),
            'data_fim_anterior' => $this->erro(
                'data_fim_anterior',
                'A data de encerramento não pode ser anterior à data de início.'
            ),
            default => throw $e,
        };
    }

    // ---------------------------------------------------------- respostas

    /**
     * O cabecalho do quadro, que toda resposta destas rotas carrega para a tela
     * atualizar o "soma 100%?" sem uma segunda chamada.
     *
     * A soma e sempre a dos VIGENTES -- mesmo na listagem com historico, onde a
     * lista mostra linhas antigas mas o quadro em vigor continua sendo um so.
     *
     * @return array{soma_percentual: string, quadro_fecha: bool}
     */
    protected function resumoDoQuadro(Sociedade $sociedade): array
    {
        $soma = QuadroService::somaVigente($sociedade);

        return [
            'soma_percentual' => QuadroService::formatarSoma($soma),
            'quadro_fecha' => QuadroService::fechaEm100($soma),
        ];
    }

    protected function resumoDaPessoa(?Parte $parte): ?array
    {
        if (!$parte) {
            return null;
        }

        return [
            'id' => $parte->id,
            'tipo' => $parte->tipo,
            'documento' => $parte->documento,
            // A ordem do fallback depende do tipo (PF guarda o nome completo em
            // `nome_fantasia`); quem decide e o model, num lugar so.
            'nome' => $parte->nomeExibicao(),
            'razao_social' => $parte->razao_social,
            'nome_fantasia' => $parte->nome_fantasia,
        ];
    }

    protected function resumoDaParticipacao(ParticipacaoSocietaria $p): array
    {
        return [
            'id' => $p->id,
            'sociedade_id' => $p->sociedade_id,
            'parte' => $this->resumoDaPessoa($p->socio),
            'percentual' => $p->percentual,
            'quantidade_quotas' => $p->quantidade_quotas,
            'valor_participacao' => $p->valor_participacao,
            'data_inicio' => $p->data_inicio?->toDateString(),
            'data_fim' => $p->data_fim?->toDateString(),
            'status' => $p->status,
            'ato_origem_id' => $p->ato_origem_id,
            'ato_encerramento_id' => $p->ato_encerramento_id,
            'observacoes' => $p->observacoes,
        ];
    }

    protected function resumoDaAdministracao(AdministracaoSocietaria $a): array
    {
        return [
            'id' => $a->id,
            'sociedade_id' => $a->sociedade_id,
            'parte' => $this->resumoDaPessoa($a->pessoa),
            'cargo' => $a->cargo,
            'cargo_rotulo' => $a->cargo_rotulo,
            'cargo_descricao' => $a->cargo_descricao,
            'data_nomeacao' => $a->data_nomeacao?->toDateString(),
            'data_inicio' => $a->data_inicio?->toDateString(),
            'data_fim' => $a->data_fim?->toDateString(),
            'mandato_indeterminado' => (bool) $a->mandato_indeterminado,
            'forma_representacao' => $a->forma_representacao,
            'poderes' => $a->poderes,
            'restricoes' => $a->restricoes,
            'status' => $a->status,
            'ato_nomeacao_id' => $a->ato_nomeacao_id,
            'ato_destituicao_id' => $a->ato_destituicao_id,
        ];
    }
}
