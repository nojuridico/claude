<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\ObrigacaoDaEmpresa;
use App\Http\Requests\Empresa\Societario\ObrigacaoRequest;
use App\Models\Documento;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\ObrigacaoDocumento;
use App\Models\Societario\ObrigacaoEvento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Documentos VINCULADOS a obrigacao -- nao anexados.
 *
 * O arquivo continua morando onde nasceu: no ato (`ato_documentos`) ou no
 * modulo Documentos (`documentos`). Aqui so se registra "este papel comprova
 * esta obrigacao", e desvincular apaga o vinculo, nunca o arquivo -- a mesma
 * ata pode comprovar a aprovacao de contas e continuar sendo o documento
 * registrado do ato.
 *
 * Por isso o vinculo exige EXATAMENTE UMA das duas FKs: com as duas ele
 * apontaria para dois papeis diferentes ao mesmo tempo; com nenhuma, para
 * nada.
 */
class ObrigacaoDocumentoController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    use ObrigacaoDaEmpresa;

    /**
     * Vincula um documento existente.
     *
     * O alvo tem de estar ao alcance de quem vincula: `documento_id` da MESMA
     * empresa, `ato_documento_id` de um ato da MESMA sociedade -- id fora
     * disso e 404, como qualquer id que o usuario nao deveria enxergar.
     *
     * Vincular continua permitido depois de a obrigacao ser encerrada: a via
     * registrada costuma voltar da Junta dias depois da conclusao, e recusa-la
     * empurraria a comprovacao para fora do sistema.
     */
    public function store(Request $request, int $obrigacaoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $obrigacaoId);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $dados = $request->validate(ObrigacaoRequest::regrasDocumento(), ObrigacaoRequest::mensagens());

        $documentoId = $dados['documento_id'] ?? null;
        $atoDocumentoId = $dados['ato_documento_id'] ?? null;

        if (($documentoId === null) === ($atoDocumentoId === null)) {
            return $this->erro(
                'vinculo_invalido',
                'Informe exatamente um documento: do módulo Documentos ou de um ato societário.'
            );
        }

        $empresaId = $this->getEmpresaId($request);
        $documento = null;
        $atoDocumento = null;

        if ($documentoId !== null) {
            $documento = Documento::where('empresa_id', $empresaId)
                ->where('id', (int) $documentoId)
                ->first();

            if (! $documento) {
                return $this->naoEncontrado('Documento não encontrado.');
            }
        } else {
            $atoDocumento = AtoDocumento::where('empresa_id', $empresaId)
                ->where('id', (int) $atoDocumentoId)
                ->with('ato:id,sociedade_id')
                ->first();

            if (! $atoDocumento || (int) $atoDocumento->ato?->sociedade_id !== (int) $obrigacao->sociedade_id) {
                return $this->naoEncontrado('Documento do ato não encontrado.');
            }
        }

        $jaVinculado = $obrigacao->documentos()
            ->when($documento, fn ($q) => $q->where('documento_id', $documento->id))
            ->when($atoDocumento, fn ($q) => $q->where('ato_documento_id', $atoDocumento->id))
            ->exists();

        if ($jaVinculado) {
            return $this->erro('documento_ja_vinculado', 'Este documento já está vinculado à obrigação.');
        }

        $vinculo = ObrigacaoDocumento::create([
            'empresa_id' => $obrigacao->empresa_id,
            'obrigacao_id' => $obrigacao->id,
            'documento_id' => $documento?->id,
            'ato_documento_id' => $atoDocumento?->id,
            'titulo' => $dados['titulo'] ?? null,
        ]);

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_DOCUMENTO_VINCULADO,
            $request->user(),
            'Documento vinculado à obrigação.',
            [
                'vinculo_id' => $vinculo->id,
                'documento_id' => $vinculo->documento_id,
                'ato_documento_id' => $vinculo->ato_documento_id,
                'titulo' => $vinculo->titulo,
            ],
        );

        return response()->json([
            'message' => 'Documento vinculado à obrigação.',
            'documentos' => $this->documentosDaObrigacao($obrigacao),
        ], 201);
    }

    /** Desfaz o vinculo. O arquivo continua onde estava. */
    public function destroy(Request $request, int $obrigacaoId, int $vinculoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $obrigacaoId);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $vinculo = $obrigacao->documentos()->where('id', $vinculoId)->first();
        if (! $vinculo) {
            return $this->naoEncontrado('Vínculo de documento não encontrado.');
        }

        $dados = [
            'vinculo_id' => $vinculo->id,
            'documento_id' => $vinculo->documento_id,
            'ato_documento_id' => $vinculo->ato_documento_id,
            'titulo' => $vinculo->titulo,
        ];

        $vinculo->delete();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_DOCUMENTO_REMOVIDO,
            $request->user(),
            'Documento desvinculado da obrigação.',
            $dados,
        );

        return response()->json([
            'message' => 'Documento desvinculado da obrigação.',
            'documentos' => $this->documentosDaObrigacao($obrigacao),
        ]);
    }
}
