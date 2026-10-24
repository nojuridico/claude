<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\AtoDaEmpresa;
use App\Http\Requests\Empresa\Societario\AtoDocumentoRequest;
use App\Models\Documento;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Os documentos do ato, por papel.
 *
 * Minuta, assinado, registrado e anexo sao objetos DISTINTOS -- e o principio
 * central do modulo: a minuta e o que se pretende, o assinado e o que as partes
 * acordaram, o registrado e o que vale na Junta. Reenviar um papel NUNCA
 * substitui: cria uma versao nova e a anterior fica como historico.
 *
 * A minuta tem DOIS caminhos de origem, de proposito. O cliente apontou que a
 * minuta muitas vezes NAO nasce dentro da plataforma -- vem do contador, do
 * cartorio, de outro escritorio, so um Word simples:
 *
 * - `minuta()` (`POST .../minuta`): VINCULA um `Documento` do modulo
 *   Documentos -- ganha editor OnlyOffice, PDF e assinatura de graca.
 * - `store()` (`POST .../documentos`, papel `minuta`): recebe o arquivo
 *   EXTERNO direto, igual a `assinado`/`registrado`/`anexo` -- sem editor,
 *   sem assinatura eletronica pela casa, porque nao existe um `Documento` por
 *   tras. Quem so tem a minuta pronta de fora nao precisa mais criar um
 *   Documento interno so para anexa-la ao ato.
 */
class AtoDocumentoController extends Controller
{
    use AtoDaEmpresa;
    use AutorizaAcaoDaEmpresa;

    /** Todos os arquivos da empresa vivem no disco `public` (padrao da casa). */
    private const DISCO = 'public';

    // -------------------------------------------------------------- upload

    /**
     * Sobe um arquivo como `minuta` (externa), `assinado`, `registrado` ou
     * `anexo`.
     *
     * A ordem importa: grava o arquivo, confere o retorno do `put` e SO ENTAO
     * cria a linha -- a mesma ordem segura do OnlyOffice. Linha gravada com
     * arquivo que falhou produz documento que nao abre.
     *
     * Quando `papel` e `minuta`, esta linha fica SEM `documento_id` -- nao ha
     * `Documento` do modulo Documentos por tras, entao nao ha OnlyOffice nem
     * assinatura eletronica para esta versao. Quem precisa dessas duas coisas
     * usa `minuta()` (vinculo) em vez desta rota.
     */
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

        $dados = $request->validate(AtoDocumentoRequest::regrasUpload(), AtoDocumentoRequest::mensagens());

        $arquivo = $request->file('arquivo');

        // O mesmo porteiro do upload de documento (DocumentoController::
        // uploadArquivo): 69e6a69 fez estes arquivos CONTAREM na quota da
        // empresa, mas a rota que os grava nunca os pesava -- o documento de
        // ato subia o medidor sem nunca passar pela porta. Como o modulo
        // guarda versao por versao e nunca apaga, o buraco so aumentava.
        $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($ato->empresa_id, $arquivo->getSize());
        if (!$espaco['permitido']) {
            return response()->json(['message' => $espaco['mensagem']], 422);
        }

        $papel = $dados['papel'];
        $versao = $this->proximaVersao($ato, $papel);

        // A extensao vem do MIME real (o que a regra `mimes` aprovou), nunca do
        // nome enviado pelo cliente -- ver AtoDocumentoRequest::extensaoDe().
        $extensao = AtoDocumentoRequest::extensaoDe($arquivo);
        $destino = sprintf(
            'societario/%d/%d/%s_v%d_%s.%s',
            $ato->sociedade_id,
            $ato->id,
            $papel,
            $versao,
            uniqid(),
            $extensao
        );

        $hash = hash_file('sha256', $arquivo->getRealPath());

        if (!Storage::disk(self::DISCO)->put($destino, file_get_contents($arquivo->getRealPath()))) {
            Log::error('Societário: falha ao gravar documento do ato', [
                'ato_id' => $ato->id,
                'papel' => $papel,
                'destino' => $destino,
            ]);

            return response()->json([
                'message' => 'Não foi possível gravar o arquivo. Tente novamente.',
                'codigo' => 'falha_no_upload',
            ], 500);
        }

        $documento = AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => $papel,
            'arquivo' => $destino,
            'nome_original' => $arquivo->getClientOriginalName(),
            'mime' => $arquivo->getClientMimeType(),
            'tamanho' => $arquivo->getSize(),
            'hash_sha256' => $hash,
            'versao' => $versao,
            'origem' => AtoDocumento::ORIGEM_UPLOAD,
            'uploaded_by' => $request->user()?->id,
        ]);

        // A minuta enviada por aqui e SEMPRE externa (sem `documento_id`) --
        // a trilha diz isso de cara, para quem le o historico do ato nao
        // confundir com uma minuta vinculada (essa vem de `minuta()`, com o
        // evento `EVENTO_MINUTA_VINCULADA`).
        $mensagem = $papel === AtoDocumento::PAPEL_MINUTA
            ? "Minuta externa (v{$versao}) anexada como arquivo -- sem editor OnlyOffice nem assinatura eletrônica."
            : "Documento \"{$papel}\" (v{$versao}) anexado.";

        $ato->registrarEvento(
            AtoEvento::EVENTO_DOCUMENTO_ANEXADO,
            $request->user(),
            null,
            null,
            $mensagem,
            [
                'papel' => $papel,
                'versao' => $versao,
                'ato_documento_id' => $documento->id,
                'nome_original' => $documento->nome_original,
            ],
        );

        return response()->json([
            'message' => 'Documento anexado com sucesso!',
            'documento' => $this->resumoDoDocumento($documento->load('uploader:id,name'), $versao),
        ], 201);
    }

    // -------------------------------------------------------------- minuta

    /**
     * Vincula um `Documento` da empresa como minuta do ato.
     *
     * O documento e da MESMA empresa -- id de outra devolve 404. Um ato pode
     * ter varias minutas: cada revisao entra como versao nova e a "ativa" e a
     * de maior versao; as anteriores ficam para quem precisar comparar o que
     * mudou entre as rodadas de negociacao.
     */
    public function minuta(Request $request, int $atoId): JsonResponse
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

        $dados = $request->validate(AtoDocumentoRequest::regrasMinuta(), AtoDocumentoRequest::mensagens());

        $documento = Documento::where('empresa_id', $ato->empresa_id)
            ->where('id', (int) $dados['documento_id'])
            ->first();

        if (!$documento) {
            return $this->naoEncontrado('Documento não encontrado.');
        }

        $versao = $this->proximaVersao($ato, AtoDocumento::PAPEL_MINUTA);

        $minuta = AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'documento_id' => $documento->id,
            'nome_original' => $documento->titulo,
            'tamanho' => $documento->tamanho_arquivo,
            'versao' => $versao,
            // A minuta nasce de um modelo do modulo Documentos, nunca de upload.
            'origem' => AtoDocumento::ORIGEM_GERADO,
            'uploaded_by' => $request->user()?->id,
        ]);

        $ato->registrarEvento(
            AtoEvento::EVENTO_MINUTA_VINCULADA,
            $request->user(),
            null,
            null,
            "Minuta \"{$documento->titulo}\" (v{$versao}) vinculada ao ato.",
            [
                'papel' => AtoDocumento::PAPEL_MINUTA,
                'versao' => $versao,
                'ato_documento_id' => $minuta->id,
                'documento_id' => $documento->id,
            ],
        );

        return response()->json([
            'message' => 'Minuta vinculada com sucesso!',
            'documento' => $this->resumoDoDocumento($minuta->load('uploader:id,name'), $versao),
        ], 201);
    }

    // ------------------------------------------------------------ download

    /**
     * Baixa o documento do ato.
     *
     * Para a minuta VINCULADA (`documento_id` preenchido), o arquivo e o do
     * `Documento` do modulo Documentos -- essa linha nao tem copia propria,
     * para nao existirem duas verdades do mesmo Word. Para a minuta EXTERNA
     * (upload direto, sem vinculo), o arquivo e o proprio `arquivo` da linha,
     * igual aos demais papeis. O gate e `societario.visualizar`: quem enxerga
     * o ato enxerga a minuta dele, sem depender das habilidades do modulo
     * Documentos.
     */
    public function download(Request $request, int $atoId, int $documentoId): BinaryFileResponse|JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $atoId);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        $documento = $this->acharDocumentoDoAto($ato, $documentoId);
        if (!$documento) {
            return $this->naoEncontrado('Documento do ato não encontrado.');
        }

        [$caminho, $nome] = $this->arquivoDe($documento);

        if (!$caminho || !Storage::disk(self::DISCO)->exists($caminho)) {
            return $this->naoEncontrado('Arquivo não encontrado no servidor.');
        }

        return response()->download(Storage::disk(self::DISCO)->path($caminho), $nome);
    }

    /**
     * Onde mora o arquivo do documento e com que nome ele desce.
     *
     * @return array{0: ?string, 1: string}
     */
    private function arquivoDe(AtoDocumento $documento): array
    {
        // So a minuta VINCULADA (documento_id preenchido) busca o arquivo do
        // Documento do modulo Documentos. A minuta EXTERNA (upload direto,
        // sem vinculo) cai no mesmo caminho dos demais papeis, la embaixo --
        // ela tem `arquivo` proprio, como qualquer upload.
        if ($documento->papel === AtoDocumento::PAPEL_MINUTA && $documento->documento_id) {
            $vinculado = $documento->documento;

            if (!$vinculado) {
                return [null, 'minuta'];
            }

            $titulo = $this->nomeSeguro($vinculado->titulo ?: 'minuta');
            $extensao = $vinculado->tipo_arquivo ?: 'docx';

            return [$vinculado->arquivo_path, "{$titulo}.{$extensao}"];
        }

        return [$documento->arquivo, $this->nomeSeguro($documento->nome_original ?: 'documento')];
    }

    /** Nome de arquivo sem os caracteres que quebram o header de download. */
    private function nomeSeguro(string $nome): string
    {
        return str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $nome);
    }

    // -------------------------------------------------------------- remocao

    /**
     * Remove um documento -- so `anexo`.
     *
     * Minuta, assinado e registrado sao a prova documental do que aconteceu com
     * o ato; some com o registrado e a validacao perde o lastro. Anexo e
     * material de apoio (procuracao, comprovante), e engano de upload se
     * conserta apagando -- enquanto o ato ainda estiver aberto.
     */
    public function destroy(Request $request, int $atoId, int $documentoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $atoId);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        // Ato concluido ou cancelado nao perde documento: o concluido virou
        // versao societaria e o cancelado e a decisao registrada de parar --
        // apagar anexo de qualquer um dos dois reescreve o passado.
        if ($erro = $this->barrarAtoEncerrado($ato)) {
            return $erro;
        }

        $documento = $this->acharDocumentoDoAto($ato, $documentoId);
        if (!$documento) {
            return $this->naoEncontrado('Documento do ato não encontrado.');
        }

        if ($documento->papel !== AtoDocumento::PAPEL_ANEXO) {
            return $this->erro(
                'papel_nao_removivel',
                'Só anexos podem ser removidos. Minuta, documento assinado e registrado são o histórico do ato.'
            );
        }

        $caminho = $documento->arquivo;
        $versao = (int) $documento->versao;
        $nome = $documento->nome_original;

        $documento->delete();

        if ($caminho && Storage::disk(self::DISCO)->exists($caminho)) {
            Storage::disk(self::DISCO)->delete($caminho);
        }

        $ato->registrarEvento(
            AtoEvento::EVENTO_DOCUMENTO_REMOVIDO,
            $request->user(),
            null,
            null,
            "Anexo \"{$nome}\" (v{$versao}) removido.",
            [
                'papel' => AtoDocumento::PAPEL_ANEXO,
                'versao' => $versao,
                'nome_original' => $nome,
            ],
        );

        return response()->json(['message' => 'Documento removido com sucesso!']);
    }

    // ------------------------------------------------------------ apoio

    /** O documento tem de ser DESTE ato: id de outro ato e 404. */
    private function acharDocumentoDoAto(AtoSocietario $ato, int $documentoId): ?AtoDocumento
    {
        return $ato->documentos()
            ->with(['documento', 'uploader:id,name'])
            ->where('id', $documentoId)
            ->first();
    }

    /** Reenvio nunca substitui: a proxima versao do papel e max + 1. */
    private function proximaVersao(AtoSocietario $ato, string $papel): int
    {
        return ((int) $ato->documentos()->doPapel($papel)->max('versao')) + 1;
    }
}
