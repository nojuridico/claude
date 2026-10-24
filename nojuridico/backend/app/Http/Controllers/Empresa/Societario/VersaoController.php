<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\AtoDaEmpresa;
use App\Http\Controllers\Empresa\Societario\Concerns\RegistroDoQuadro;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\VersaoSocietaria;
use App\Services\Societario\QuadroService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * As versoes societarias -- V1, V2... a foto da sociedade depois de cada ato
 * validado. Leitura apenas: quem CRIA versao e o `AtoValidacaoService`.
 *
 * O detalhe de uma versao nao guarda um snapshot congelado: ele e reconstruido
 * a partir dos registros temporais (`QuadroService::posicaoNaData`) na data em
 * que a versao passou a vigorar. Assim a foto nunca diverge do livro -- corrigir
 * uma data de inicio conserta a versao junto, em vez de deixar duas verdades.
 *
 * Escopo por `empresa_id` em tudo; id de outra empresa devolve 404.
 */
class VersaoController extends Controller
{
    // Os dois traits do modulo compartilham as quatro helpers de escopo/erro
    // (identicas nos dois); `insteadof` escolhe uma copia e evita duplicar
    // aqui o formato do documento OU o do quadro, que este controller usa.
    use AtoDaEmpresa, RegistroDoQuadro {
        AtoDaEmpresa::getEmpresaId insteadof RegistroDoQuadro;
        AtoDaEmpresa::acharSociedade insteadof RegistroDoQuadro;
        AtoDaEmpresa::naoEncontrado insteadof RegistroDoQuadro;
        AtoDaEmpresa::erro insteadof RegistroDoQuadro;
    }
    use AutorizaAcaoDaEmpresa;

    /**
     * A linha do tempo da sociedade: V1..Vn com o ato que produziu cada uma.
     *
     * Ordem crescente de proposito -- e uma historia, e historia se le do
     * comeco. A ultima linha e a versao vigente.
     */
    public function index(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $versoes = $sociedade->versoes()
            ->with(['ato:id,numero,tipo_ato,titulo,data_registro,status', 'validadaPor:id,name'])
            ->orderBy('numero')
            ->get();

        return response()->json([
            'versoes' => $versoes->map(fn (VersaoSocietaria $v) => $this->resumoDaVersao($v))->all(),
            'versao_vigente_id' => $versoes->firstWhere('situacao', VersaoSocietaria::SITUACAO_VIGENTE)?->id,
        ]);
    }

    /**
     * Uma versao: o ato que a criou, os documentos dele e a sociedade como ela
     * ficou quando a versao passou a valer.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $versao = VersaoSocietaria::with(['ato', 'validadaPor:id,name'])
            ->where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();

        if (!$versao || !$versao->sociedade) {
            return $this->naoEncontrado('Versão societária não encontrada.');
        }

        // A posicao e reconstruida na data em que a versao comecou a valer --
        // e o que "como a empresa ficou depois deste ato" significa.
        $posicao = QuadroService::posicaoNaData($versao->sociedade, $versao->vigente_desde->copy());
        $soma = QuadroService::somaDosPercentuais($posicao['participacoes']);

        return response()->json([
            'versao' => $this->resumoDaVersao($versao),
            'ato' => $this->resumoDoAto($versao->ato),
            'documentos' => $this->documentosDoAto($versao->ato),
            'participacoes' => $posicao['participacoes']
                ->map(fn (ParticipacaoSocietaria $p) => $this->resumoDaParticipacao($p))->values()->all(),
            'administracoes' => $posicao['administracoes']
                ->map(fn (AdministracaoSocietaria $a) => $this->resumoDaAdministracao($a))->values()->all(),
            'soma_percentual' => QuadroService::formatarSoma($soma),
            'quadro_fecha' => QuadroService::fechaEm100($soma),
        ]);
    }

    // ------------------------------------------------------------ formatos

    private function resumoDaVersao(VersaoSocietaria $versao): array
    {
        return [
            'id' => $versao->id,
            'sociedade_id' => $versao->sociedade_id,
            'numero' => (int) $versao->numero,
            'rotulo' => $versao->rotulo,
            'situacao' => $versao->situacao,
            'vigente_desde' => $versao->vigente_desde?->toDateString(),
            'vigente_ate' => $versao->vigente_ate?->toDateString(),
            'validada_por' => $versao->validada_por,
            'validada_por_nome' => $versao->validadaPor?->name,
            'validada_em' => $versao->validada_em?->toISOString(),
            'ato' => $this->resumoDoAto($versao->ato),
        ];
    }

    private function resumoDoAto(?AtoSocietario $ato): ?array
    {
        if (!$ato) {
            return null;
        }

        return [
            'id' => $ato->id,
            'numero' => $ato->numero,
            'tipo_ato' => $ato->tipo_ato,
            'titulo' => $ato->titulo,
            'data_registro' => $ato->data_registro?->toDateString(),
            'status' => $ato->status,
        ];
    }

    /**
     * Os documentos do ato por papel, no mesmo formato do `GET atos/{id}` --
     * sempre as 4 chaves, mesmo vazias.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function documentosDoAto(?AtoSocietario $ato): array
    {
        $porPapel = array_fill_keys(AtoDocumento::PAPEIS, []);

        if (!$ato) {
            return $porPapel;
        }

        $documentos = $ato->documentos()
            ->with('uploader:id,name')
            ->orderByDesc('versao')
            ->orderByDesc('id')
            ->get();

        foreach (AtoDocumento::PAPEIS as $papel) {
            $doPapel = $documentos->where('papel', $papel)->values();
            $versaoAtiva = $doPapel->max('versao');
            $porPapel[$papel] = $doPapel
                ->map(fn (AtoDocumento $d) => $this->resumoDoDocumento($d, $versaoAtiva ? (int) $versaoAtiva : null))
                ->all();
        }

        return $porPapel;
    }
}
