<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\RegistroDoQuadro;
use App\Http\Requests\Empresa\Societario\ParticipacaoRequest;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Services\Societario\QuadroService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * O quadro societario: quem e socio, de quanto e desde quando.
 *
 * Registro TEMPORAL -- sair do quadro e ganhar `data_fim`, nunca sumir. Por
 * isso o DELETE aqui e so para engano de digitacao (linha vigente, criada a
 * mao): quem de fato saiu da sociedade se encerra.
 *
 * O cadastro manual nao exige quadro fechado em 100%: cadastrar o historico de
 * uma empresa passa por posicoes intermediarias. Quem cobra os 100% e a
 * validacao do ato (T5), que e onde o quadro vira fato juridico.
 */
class ParticipacaoController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    use RegistroDoQuadro;

    /** A participacao da empresa do contexto, ou null (o chamador da 404). */
    private function acharParticipacao(Request $request, int $id): ?ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->with('socio:id,tipo,documento,razao_social,nome_fantasia')
            ->first();
    }

    private function naoEncontrada(): JsonResponse
    {
        return $this->naoEncontrado('Participação não encontrada.');
    }

    // ------------------------------------------------------------ listagem

    /** Socios vigentes; com `?historico=1`, tambem os encerrados. */
    public function index(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $query = $sociedade->participacoes()
            ->with('socio:id,tipo,documento,razao_social,nome_fantasia');

        if (!$request->boolean('historico')) {
            $query->vigentes();
        }

        $participacoes = $query
            // Vigentes primeiro; dentro de cada grupo, a maior fatia no topo.
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [ParticipacaoSocietaria::STATUS_VIGENTE])
            ->orderByDesc('percentual')
            ->orderBy('id')
            ->get();

        return response()->json([
            'participacoes' => $participacoes
                ->map(fn (ParticipacaoSocietaria $p) => $this->resumoDaParticipacao($p))
                ->values(),
            ...$this->resumoDoQuadro($sociedade),
        ]);
    }

    // ------------------------------------------------------------- cadastro

    public function store(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $dados = $request->validate(ParticipacaoRequest::regrasCriacao(), ParticipacaoRequest::mensagens());

        if ($erro = $this->conferirSocio($request, $sociedade, (int) $dados['socio_parte_id'])) {
            return $erro;
        }

        $participacao = ParticipacaoSocietaria::create([
            ...array_intersect_key($dados, array_flip(ParticipacaoRequest::CAMPOS_EDITAVEIS)),
            'data_inicio' => $dados['data_inicio'],
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            // A invariante do registro temporal, garantida aqui e nao pelo
            // cliente: vigente <=> sem data de fim.
            'data_fim' => null,
            'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
        ]);

        return response()->json([
            'message' => 'Participação cadastrada com sucesso!',
            'participacao' => $this->resumoDaParticipacao($participacao->load('socio')),
            ...$this->resumoDoQuadro($sociedade),
        ], 201);
    }

    /**
     * O socio: Parte da mesma empresa, que nao seja a propria sociedade e que
     * ainda nao tenha participacao vigente aqui.
     *
     * A Parte PJ de OUTRA sociedade e bem-vinda -- e assim que uma holding
     * aparece no quadro (criterio 4). A propria, nao: uma sociedade socia de si
     * mesma inflaria o capital com quotas em tesouraria disfarcadas.
     */
    private function conferirSocio(Request $request, Sociedade $sociedade, int $socioParteId, ?int $ignorarId = null): ?JsonResponse
    {
        if (!$this->acharParteDaEmpresa($request, $socioParteId)) {
            return $this->naoEncontrado('Sócio não encontrado.');
        }

        if ($socioParteId === (int) $sociedade->parte_id) {
            return $this->erro(
                'autoparticipacao',
                'A sociedade não pode ser sócia de si mesma.'
            );
        }

        $jaVigente = $sociedade->participacoes()
            ->vigentes()
            ->where('socio_parte_id', $socioParteId)
            ->when($ignorarId, fn ($q) => $q->where('id', '!=', $ignorarId))
            ->exists();

        if ($jaVigente) {
            return $this->erro(
                'socio_ja_vigente',
                'Este sócio já tem participação vigente nesta sociedade. Encerre a anterior antes de cadastrar outra.'
            );
        }

        return null;
    }

    // ---------------------------------------------------------------- edicao

    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $participacao = $this->acharParticipacao($request, $id);
        if (!$participacao) {
            return $this->naoEncontrada();
        }

        if ($erro = $this->barrarRegistroDeAto($participacao->ato_origem_id)) {
            return $erro;
        }

        if ($erro = $this->barrarEncerrado($participacao)) {
            return $erro;
        }

        if ($erro = $this->barrarImutaveis($request, ParticipacaoRequest::CAMPOS_IMUTAVEIS)) {
            return $erro;
        }

        $dados = $request->validate(ParticipacaoRequest::regrasEdicao(), ParticipacaoRequest::mensagens());
        $sociedade = $participacao->sociedade;

        if (array_key_exists('socio_parte_id', $dados)) {
            if ($erro = $this->conferirSocio($request, $sociedade, (int) $dados['socio_parte_id'], $participacao->id)) {
                return $erro;
            }
        }

        // Só o que veio no corpo: PUT parcial não apaga campo que o formulário
        // da vez nem mostrou.
        $participacao->fill(array_intersect_key($dados, array_flip(ParticipacaoRequest::CAMPOS_EDITAVEIS)));
        $participacao->save();

        return response()->json([
            'message' => 'Participação atualizada com sucesso!',
            'participacao' => $this->resumoDaParticipacao($participacao->load('socio')),
            ...$this->resumoDoQuadro($sociedade),
        ]);
    }

    // ------------------------------------------------------------- encerrar

    /** A saida do socio: data de fim + status, com a linha preservada. */
    public function encerrar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $participacao = $this->acharParticipacao($request, $id);
        if (!$participacao) {
            return $this->naoEncontrada();
        }

        $dados = $request->validate(ParticipacaoRequest::regrasEncerramento(), ParticipacaoRequest::mensagens());

        try {
            QuadroService::encerrar($participacao, Carbon::parse($dados['data_fim']));
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Participação encerrada com sucesso!',
            'participacao' => $this->resumoDaParticipacao($participacao->load('socio')),
            ...$this->resumoDoQuadro($participacao->sociedade),
        ]);
    }

    // --------------------------------------------------------------- delete

    /**
     * Apagar e so para engano de cadastro: linha vigente e sem ato.
     *
     * Socio que de fato saiu se encerra -- apagar a linha apagaria o periodo em
     * que ele foi socio, que e o que a reconstrucao historica precisa.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $participacao = $this->acharParticipacao($request, $id);
        if (!$participacao) {
            return $this->naoEncontrada();
        }

        if ($erro = $this->barrarRegistroDeAto($participacao->ato_origem_id)) {
            return $erro;
        }

        if ($erro = $this->barrarEncerrado($participacao)) {
            return $erro;
        }

        $sociedade = $participacao->sociedade;
        $participacao->delete();

        return response()->json([
            'message' => 'Participação excluída com sucesso!',
            ...$this->resumoDoQuadro($sociedade),
        ]);
    }

    // ---------------------------------------------------- posicao na data

    /**
     * A sociedade como ela estava numa data (criterio 9).
     *
     * Mora aqui por ser a leitura do mesmo registro temporal que este
     * controller escreve; devolve quadro E administracao porque a pergunta do
     * usuario ("como estava a empresa em 2021?") nao separa os dois.
     */
    public function posicao(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $validado = $request->validate(
            ['data' => ['nullable', 'date_format:Y-m-d']],
            ['data.date_format' => 'A data deve estar no formato AAAA-MM-DD.']
        );

        $data = Carbon::parse($validado['data'] ?? now()->toDateString())->startOfDay();
        $posicao = QuadroService::posicaoNaData($sociedade, $data);

        // A soma e a DAQUELA data, nao a do quadro de hoje.
        $soma = QuadroService::somaDosPercentuais($posicao['participacoes']);

        return response()->json([
            'data' => $data->toDateString(),
            'participacoes' => $posicao['participacoes']
                ->map(fn (ParticipacaoSocietaria $p) => $this->resumoDaParticipacao($p))
                ->values(),
            'administracoes' => $posicao['administracoes']
                ->map(fn ($a) => $this->resumoDaAdministracao($a))
                ->values(),
            'soma_percentual' => QuadroService::formatarSoma($soma),
            'quadro_fecha' => QuadroService::fechaEm100($soma),
        ]);
    }
}
