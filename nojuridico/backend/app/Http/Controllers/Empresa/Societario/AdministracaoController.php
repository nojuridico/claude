<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\RegistroDoQuadro;
use App\Http\Requests\Empresa\Societario\AdministracaoRequest;
use App\Models\Societario\AdministracaoSocietaria;
use App\Services\Societario\QuadroService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A administracao da sociedade: quem responde por ela, com que cargo e desde
 * quando.
 *
 * Mesmo registro temporal do quadro societario, com UMA diferenca que vale
 * repetir: aqui `data_fim` pode ser a data PREVISTA do fim do mandato e
 * conviver com `status = vigente`. O administrador segue em exercicio ate
 * alguem encerrar -- e a fatia B que vai transformar esse prazo vencido em
 * alerta de "renovacao de mandato". Logo: para saber quem administra hoje,
 * olhe `status`; para saber quem administrava numa data, olhe as datas
 * (`GET sociedades/{id}/posicao`).
 *
 * Uma mesma pessoa pode ter dois cargos vigentes (diretor e conselheiro, por
 * exemplo) -- ao contrario do quadro societario, onde duas participacoes
 * vigentes do mesmo socio seriam a mesma fatia contada duas vezes.
 */
class AdministracaoController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    use RegistroDoQuadro;

    private function acharAdministracao(Request $request, int $id): ?AdministracaoSocietaria
    {
        return AdministracaoSocietaria::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->with('pessoa:id,tipo,documento,razao_social,nome_fantasia')
            ->first();
    }

    private function naoEncontrada(): JsonResponse
    {
        return $this->naoEncontrado('Registro de administração não encontrado.');
    }

    // ------------------------------------------------------------ listagem

    /** Administradores vigentes; com `?historico=1`, tambem os encerrados. */
    public function index(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $query = $sociedade->administracoes()
            ->with('pessoa:id,tipo,documento,razao_social,nome_fantasia');

        if (!$request->boolean('historico')) {
            $query->vigentes();
        }

        $administracoes = $query
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [AdministracaoSocietaria::STATUS_VIGENTE])
            ->orderBy('cargo')
            ->orderBy('id')
            ->get();

        return response()->json([
            'administracoes' => $administracoes
                ->map(fn (AdministracaoSocietaria $a) => $this->resumoDaAdministracao($a))
                ->values(),
            // O cabecalho do quadro acompanha as duas abas da ficha: quem esta
            // na aba de administracao tambem precisa ver se o quadro fecha.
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

        $dados = $request->validate(AdministracaoRequest::regrasCriacao(), AdministracaoRequest::mensagens());
        AdministracaoRequest::conferirCoerencia($dados);

        if (!$this->acharParteDaEmpresa($request, (int) $dados['pessoa_parte_id'])) {
            return $this->naoEncontrado('Pessoa não encontrada.');
        }

        $administracao = AdministracaoSocietaria::create([
            ...array_intersect_key($dados, array_flip(AdministracaoRequest::CAMPOS_EDITAVEIS)),
            'data_inicio' => $dados['data_inicio'],
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            // Nasce vigente mesmo com prazo: a data de fim aqui e previsao.
            'status' => AdministracaoSocietaria::STATUS_VIGENTE,
        ]);

        return response()->json([
            'message' => 'Administrador cadastrado com sucesso!',
            'administracao' => $this->resumoDaAdministracao($administracao->load('pessoa')),
            ...$this->resumoDoQuadro($sociedade),
        ], 201);
    }

    // ---------------------------------------------------------------- edicao

    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $administracao = $this->acharAdministracao($request, $id);
        if (!$administracao) {
            return $this->naoEncontrada();
        }

        if ($erro = $this->barrarRegistroDeAto($administracao->ato_nomeacao_id)) {
            return $erro;
        }

        if ($erro = $this->barrarEncerrado($administracao)) {
            return $erro;
        }

        if ($erro = $this->barrarImutaveis($request, AdministracaoRequest::CAMPOS_IMUTAVEIS)) {
            return $erro;
        }

        $dados = $request->validate(AdministracaoRequest::regrasEdicao(), AdministracaoRequest::mensagens());
        AdministracaoRequest::conferirCoerencia($dados, $administracao);

        if (array_key_exists('pessoa_parte_id', $dados)
            && !$this->acharParteDaEmpresa($request, (int) $dados['pessoa_parte_id'])) {
            return $this->naoEncontrado('Pessoa não encontrada.');
        }

        $administracao->fill(array_intersect_key($dados, array_flip(AdministracaoRequest::CAMPOS_EDITAVEIS)));
        $administracao->save();

        return response()->json([
            'message' => 'Administração atualizada com sucesso!',
            'administracao' => $this->resumoDaAdministracao($administracao->load('pessoa')),
            ...$this->resumoDoQuadro($administracao->sociedade),
        ]);
    }

    // ------------------------------------------------------------- encerrar

    /**
     * O fim do mandato de fato -- unico caminho para `encerrada`.
     *
     * Sem esta rota um mandato a prazo pareceria encerrado no dia previsto sem
     * que ninguem tivesse destituido ou substituido o administrador, e a
     * sociedade apareceria sem quem a represente.
     */
    public function encerrar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $administracao = $this->acharAdministracao($request, $id);
        if (!$administracao) {
            return $this->naoEncontrada();
        }

        $dados = $request->validate(AdministracaoRequest::regrasEncerramento(), AdministracaoRequest::mensagens());

        try {
            QuadroService::encerrar($administracao, Carbon::parse($dados['data_fim']));
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Mandato encerrado com sucesso!',
            'administracao' => $this->resumoDaAdministracao($administracao->load('pessoa')),
            ...$this->resumoDoQuadro($administracao->sociedade),
        ]);
    }

    // --------------------------------------------------------------- delete

    /** Como no quadro societario: so engano de cadastro (vigente e sem ato). */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $administracao = $this->acharAdministracao($request, $id);
        if (!$administracao) {
            return $this->naoEncontrada();
        }

        if ($erro = $this->barrarRegistroDeAto($administracao->ato_nomeacao_id)) {
            return $erro;
        }

        if ($erro = $this->barrarEncerrado($administracao)) {
            return $erro;
        }

        $sociedade = $administracao->sociedade;
        $administracao->delete();

        return response()->json([
            'message' => 'Registro de administração excluído com sucesso!',
            ...$this->resumoDoQuadro($sociedade),
        ]);
    }
}
