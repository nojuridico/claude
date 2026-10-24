<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\AtoDaEmpresa;
use App\Http\Requests\Empresa\Societario\AlteracaoRequest;
use App\Models\Parte;
use App\Models\Societario\AlteracaoSocietaria;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * As alteracoes estruturadas de um ato -- o que ele MUDA, em forma de dados.
 *
 * Enquanto a minuta e o texto do que foi combinado, a alteracao e a versao
 * legivel por maquina do mesmo fato: e ela que a validacao (secao 15) le para
 * mexer no quadro societario. Por isso o conteudo de `dados_depois` e validado
 * campo a campo AQUI, no cadastro, e nao la na frente no meio da transacao que
 * altera o livro societario.
 *
 * Duas travas de integridade:
 * - **um tipo por ato**, exceto `outro` (que e texto livre e pode se repetir):
 *   duas alteracoes de quadro no mesmo ato descreveriam dois quadros finais
 *   diferentes, e a ordem de aplicacao decidiria qual vale;
 * - **nada muda depois de aplicada**: a alteracao passa a ser a explicacao de
 *   linhas que ja existem no banco.
 *
 * Escopo por `empresa_id` em tudo; id de outra empresa devolve 404.
 */
class AlteracaoController extends Controller
{
    use AtoDaEmpresa;
    use AutorizaAcaoDaEmpresa;

    // ------------------------------------------------------------- leitura

    public function index(Request $request, int $atoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $atoId);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        return response()->json([
            'alteracoes' => $ato->alteracoes()->orderBy('id')->get()
                ->map(fn (AlteracaoSocietaria $a) => $this->resumo($a))->all(),
        ]);
    }

    // ---------------------------------------------------------------- CRUD

    public function store(Request $request, int $atoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $atoId);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        if ($erro = $this->barrarAtoEncerrado($ato)) {
            return $erro;
        }

        $dados = $request->validate(
            [...AlteracaoRequest::regrasCriacao(), ...AlteracaoRequest::regrasDoConteudo((string) $request->input('tipo'))],
            AlteracaoRequest::mensagens(),
        );

        if ($erro = $this->barrarDuplicada($ato, $dados['tipo'])) {
            return $erro;
        }

        if ($erro = $this->conferirPessoas($request, $ato, $dados['tipo'], $dados['dados_depois'])) {
            return $erro;
        }

        if ($dados['tipo'] === AlteracaoSocietaria::TIPO_ADMINISTRACAO) {
            AlteracaoRequest::conferirCoerenciaDosMandatos(
                $dados['dados_depois'],
                $ato->data_registro?->toDateString(),
            );
        }

        $alteracao = AlteracaoSocietaria::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'tipo' => $dados['tipo'],
            'dados_depois' => $dados['dados_depois'],
            'origem' => AlteracaoSocietaria::ORIGEM_MANUAL,
        ]);

        $ato->registrarEvento(
            AtoEvento::EVENTO_ALTERACAO_REGISTRADA,
            $request->user(),
            null,
            null,
            "Alteração de \"{$alteracao->tipo}\" registrada no ato.",
            ['alteracao_id' => $alteracao->id, 'tipo' => $alteracao->tipo],
        );

        return response()->json([
            'message' => 'Alteração registrada com sucesso!',
            'alteracao' => $this->resumo($alteracao),
        ], 201);
    }

    /**
     * Corrige o conteudo da alteracao. O `tipo` nao muda: trocar o tipo e
     * trocar o contrato do `dados_depois` inteiro -- e a alteracao nova, com a
     * trava de duplicidade valendo de novo.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        [$alteracao, $erro] = $this->acharAlteracao($request, $id);
        if ($erro) {
            return $erro;
        }

        if ($erro = $this->barrarAtoEncerrado($alteracao->ato)) {
            return $erro;
        }

        if ($erro = $this->barrarAplicada($alteracao)) {
            return $erro;
        }

        if ($request->has('tipo') && $request->input('tipo') !== $alteracao->tipo) {
            return $this->erro(
                'tipo_imutavel',
                'O tipo da alteração não muda: exclua esta e cadastre a alteração certa.'
            );
        }

        $dados = $request->validate(
            [...AlteracaoRequest::regrasEdicao(), ...AlteracaoRequest::regrasDoConteudo($alteracao->tipo)],
            AlteracaoRequest::mensagens(),
        );

        if ($erro = $this->conferirPessoas($request, $alteracao->ato, $alteracao->tipo, $dados['dados_depois'])) {
            return $erro;
        }

        if ($alteracao->tipo === AlteracaoSocietaria::TIPO_ADMINISTRACAO) {
            AlteracaoRequest::conferirCoerenciaDosMandatos(
                $dados['dados_depois'],
                $alteracao->ato->data_registro?->toDateString(),
            );
        }

        $alteracao->dados_depois = $dados['dados_depois'];
        $alteracao->save();

        $alteracao->ato->registrarEvento(
            AtoEvento::EVENTO_ALTERACAO_REGISTRADA,
            $request->user(),
            null,
            null,
            "Alteração de \"{$alteracao->tipo}\" atualizada.",
            ['alteracao_id' => $alteracao->id, 'tipo' => $alteracao->tipo],
        );

        return response()->json([
            'message' => 'Alteração atualizada com sucesso!',
            'alteracao' => $this->resumo($alteracao),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        [$alteracao, $erro] = $this->acharAlteracao($request, $id);
        if ($erro) {
            return $erro;
        }

        if ($erro = $this->barrarAtoEncerrado($alteracao->ato)) {
            return $erro;
        }

        if ($erro = $this->barrarAplicada($alteracao)) {
            return $erro;
        }

        $tipo = $alteracao->tipo;
        $alteracaoId = $alteracao->id;
        $ato = $alteracao->ato;

        $alteracao->delete();

        $ato->registrarEvento(
            AtoEvento::EVENTO_ALTERACAO_REMOVIDA,
            $request->user(),
            null,
            null,
            "Alteração de \"{$tipo}\" removida do ato.",
            ['alteracao_id' => $alteracaoId, 'tipo' => $tipo],
        );

        return response()->json(['message' => 'Alteração removida.']);
    }

    // ----------------------------------------------------------- barreiras

    /**
     * A alteracao da empresa do contexto, com o ato carregado.
     *
     * @return array{0: AlteracaoSocietaria|null, 1: JsonResponse|null}
     */
    private function acharAlteracao(Request $request, int $id): array
    {
        $alteracao = AlteracaoSocietaria::with('ato')
            ->where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();

        if (!$alteracao || !$alteracao->ato) {
            return [null, $this->naoEncontrado('Alteração não encontrada.')];
        }

        return [$alteracao, null];
    }

    /**
     * Um tipo por ato -- menos `outro`, que e descritivo.
     *
     * O aplicador percorre os tipos em ordem fixa e cada um substitui o estado
     * inteiro daquele aspecto; duas alteracoes do mesmo tipo fariam a segunda
     * apagar silenciosamente a primeira.
     */
    private function barrarDuplicada(AtoSocietario $ato, string $tipo): ?JsonResponse
    {
        if ($tipo === AlteracaoSocietaria::TIPO_OUTRO) {
            return null;
        }

        if (!$ato->alteracoes()->where('tipo', $tipo)->exists()) {
            return null;
        }

        return $this->erro(
            'alteracao_duplicada',
            'Este ato já tem uma alteração deste tipo. Edite a existente.'
        );
    }

    /** Alteracao aplicada e historia: ela explica linhas que ja existem. */
    private function barrarAplicada(AlteracaoSocietaria $alteracao): ?JsonResponse
    {
        if (!$alteracao->foiAplicada()) {
            return null;
        }

        return $this->erro(
            'alteracao_aplicada',
            'Esta alteração já foi aplicada na validação do ato e não pode mais ser alterada.'
        );
    }

    /**
     * As pessoas citadas em `dados_depois` sao da MESMA empresa, aparecem uma
     * vez so e nao sao a propria sociedade.
     *
     * As tres conferencias existem porque a validacao criaria, sem reclamar,
     * um quadro com o mesmo socio duas vezes (a mesma fatia contada em dobro),
     * com a sociedade como socia de si mesma ou com uma Parte de outro
     * inquilino. As mesmas regras do cadastro manual (T3), no mesmo lugar em
     * que o resto do `dados_depois` e conferido.
     *
     * @param array<string, mixed> $dados
     */
    private function conferirPessoas(Request $request, AtoSocietario $ato, string $tipo, array $dados): ?JsonResponse
    {
        [$chave, $campo] = match ($tipo) {
            AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO => ['participacoes', 'socio_parte_id'],
            AlteracaoSocietaria::TIPO_ADMINISTRACAO => ['administracoes', 'pessoa_parte_id'],
            default => [null, null],
        };

        if (!$chave) {
            return null;
        }

        $ids = array_map(fn ($linha) => (int) ($linha[$campo] ?? 0), $dados[$chave] ?? []);

        if ($tipo === AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO && count($ids) !== count(array_unique($ids))) {
            return $this->erro(
                'socio_duplicado',
                'O mesmo sócio aparece mais de uma vez no quadro societário.'
            );
        }

        $parteDaSociedade = $ato->sociedade?->parte_id;

        if ($tipo === AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO
            && $parteDaSociedade
            && in_array((int) $parteDaSociedade, $ids, true)) {
            return $this->erro(
                'autoparticipacao',
                'A sociedade não pode ser sócia dela mesma.'
            );
        }

        $daEmpresa = Parte::where('empresa_id', $this->getEmpresaId($request))
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($ids as $id) {
            if (!in_array($id, $daEmpresa, true)) {
                return $this->naoEncontrado('Pessoa não encontrada.');
            }
        }

        return null;
    }

    // ------------------------------------------------------------- formato

    /** O mesmo item que o `GET atos/{id}` devolve em `alteracoes`. */
    private function resumo(AlteracaoSocietaria $alteracao): array
    {
        return [
            'id' => $alteracao->id,
            'ato_id' => $alteracao->ato_id,
            'tipo' => $alteracao->tipo,
            'dados_antes' => $alteracao->dados_antes,
            'dados_depois' => $alteracao->dados_depois,
            'aplicada_em' => $alteracao->aplicada_em?->toISOString(),
            'origem' => $alteracao->origem,
        ];
    }
}
