<?php

namespace App\Http\Controllers\Empresa;

use App\Exceptions\CreditosIaEsgotadosException;
use App\Http\Controllers\Controller;
use App\Models\IaConsumo;
use App\Models\IaConversa;
use App\Services\AiService;
use App\Services\Ia\Ferramentas\IaFerramentaRegistro;
use App\Services\Ia\IaCreditoService;
use App\Services\Ia\IaExecutor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Chat nativo com a IA: uma conversa por vez, com historico visivel so para
 * quem conversou. Nunca filtra por empresa_id sozinho — sempre por
 * `user_id` do usuario autenticado (ver IaConversa).
 */
class IaChatController extends Controller
{
    private const SYSTEM_PROMPT = 'Você é o assistente de IA da NoJurídico. Responda de forma clara, objetiva '
        . 'e em português do Brasil, sobre temas jurídicos e de gestão de contratos.';

    /**
     * Anexado a SYSTEM_PROMPT so quando ha pelo menos uma ferramenta de
     * consulta disponivel para esta empresa/usuario (ver
     * `IaFerramentaRegistro::disponiveisPara`).
     *
     * A regra de fidelidade e o ponto central deste texto: a auditoria deste
     * pedido constatou que o chat hoje NAO consulta dado nenhum da
     * plataforma (nem contagem de documento, nem prazo, nem societario) --
     * so responde de "memoria" do modelo. Dar a ele ferramentas sem esta
     * instrucao trocaria "nao sabe" por "inventa um numero plausivel", que e
     * pior. Por isso a regra (2) abaixo e explicita: so pode citar o que
     * veio LITERALMENTE do retorno da ferramenta.
     */
    private const INSTRUCAO_FERRAMENTAS = "\n\nVocê também pode consultar dados reais desta empresa na plataforma "
        . '(contagem e status de documentos/contratos, prazos e obrigações vencendo, dados societários como '
        . 'capital social/quadro de sócios/administradores, e o CONTEÚDO de documentos) usando as ferramentas '
        . 'disponíveis. Regras obrigatórias: (1) sempre que a pergunta puder ser respondida com uma consulta à '
        . 'plataforma, USE a ferramenta em vez de responder de memória; (2) na resposta final, '
        . 'cite apenas números, nomes e datas que vieram literalmente do resultado da ferramenta — nunca estime '
        . 'nem invente um valor plausível; (3) se a ferramenta não encontrar nada, devolver uma lista vazia ou um '
        . 'erro, diga claramente ao usuário que não encontrou essa informação — não tente adivinhar.'
        . "\n\nPara perguntas sobre o CONTEÚDO de documentos (ex.: \"quais contratos têm cláusula de não "
        . 'concorrência\", \"em qual documento aparece o CNPJ X\", \"procure nos contratos da empresa Y alguma '
        . 'multa por rescisão\"), use SEMPRE as duas ferramentas em sequência, nunca só uma: primeiro '
        . 'buscar_em_documentos, para achar candidatos por palavra-chave; depois ler_documento, no documento_id de '
        . 'cada candidato relevante, para CONFIRMAR o que está escrito antes de responder. Um trecho encontrado na '
        . 'busca NÃO é prova de que a cláusula/informação existe — é só um indício; e nenhum trecho encontrado NÃO '
        . 'é prova de que ela não existe — a busca é por palavra, não por sentido. Na resposta final: (a) cite o '
        . 'TÍTULO do documento, a PÁGINA (quando informada) e um TRECHO LITERAL confirmado pela leitura, nunca só o '
        . 'trecho da busca; (b) quando não encontrar nada (ou a leitura não confirmar o que a busca sugeriu), diga '
        . 'explicitamente que NÃO ENCONTROU essa cláusula/informação nos documentos pesquisados, informando quantos '
        . 'documentos foram pesquisados — nunca afirme que ela "não existe" de forma absoluta, pois a busca por '
        . 'palavra pode não ter encontrado um trecho que usa outras palavras para dizer a mesma coisa.';

    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    /**
     * GET /empresa/ia/conversas — conversas do usuario autenticado, nunca da
     * empresa inteira.
     */
    public function index(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $conversas = IaConversa::where('user_id', $request->user()->id)
            ->where('empresa_id', $empresaId)
            ->orderByDesc('updated_at')
            ->get();

        return response()->json(['conversas' => $conversas]);
    }

    /**
     * POST /empresa/ia/conversas — cria uma conversa vazia.
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $conversa = IaConversa::create([
            'empresa_id' => $empresaId,
            'user_id' => $request->user()->id,
            'titulo' => null,
        ]);

        return response()->json(['conversa' => $conversa], 201);
    }

    /**
     * GET /empresa/ia/conversas/{id}/mensagens — 404 se a conversa nao e do
     * usuario autenticado (o filtro por user_id acontece ANTES do findOrFail,
     * entao a conversa de outra pessoa nunca chega a ser encontrada aqui).
     */
    public function mensagens(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $conversa = IaConversa::where('user_id', $request->user()->id)
            ->where('empresa_id', $empresaId)
            ->findOrFail($id);

        $mensagens = $conversa->mensagens()->orderBy('created_at')->orderBy('id')->get();

        return response()->json(['mensagens' => $mensagens]);
    }

    /**
     * POST /empresa/ia/conversas/{id}/mensagens {conteudo}
     *
     * Grava a mensagem do usuario SO depois que o IaExecutor voltar com
     * sucesso: sem saldo, o executor lanca CreditosIaEsgotadosException antes
     * de chamar o provedor, e nada e gravado aqui (nem a mensagem do
     * usuario). Falha do provedor tambem nao grava nada — o try/catch abaixo
     * so grava dentro da transacao apos a resposta chegar.
     */
    public function enviarMensagem(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $request->validate([
            'conteudo' => 'required|string|max:8000',
        ]);

        $conversa = IaConversa::where('user_id', $request->user()->id)
            ->where('empresa_id', $empresaId)
            ->findOrFail($id);

        $conteudoUsuario = trim($request->input('conteudo'));

        $janela = (int) config('ia.chat.janela_mensagens', 20);

        // Historico ja gravado, em ordem cronologica, com a mensagem nova
        // (ainda NAO gravada) no fim. So depois disso a janela final e
        // recortada — se a conversa ja tem 25, so as ultimas 20 (contando a
        // nova) vao ao provedor.
        $existentes = $conversa->mensagens()->orderBy('created_at')->orderBy('id')->get();

        $mensagensParaIa = $existentes
            ->map(fn ($m) => ['role' => $m->papel === 'usuario' ? 'user' : 'assistant', 'content' => $m->conteudo])
            ->push(['role' => 'user', 'content' => $conteudoUsuario])
            ->slice(-$janela)
            ->values()
            ->all();

        // So oferece ferramenta ao modelo quando ha pelo menos uma que esta
        // empresa/usuario pode usar (habilidade + modulo do plano, ver
        // IaFerramentaRegistro::disponiveisPara) -- sem isso o preco mais
        // caro de `chat_com_ferramentas` nunca entraria em jogo, e o modelo
        // nunca seria oferecido uma ferramenta que ele nao tem autorizacao
        // pra usar.
        $ferramentas = IaFerramentaRegistro::disponiveisPara($empresaId, $request->user());
        $usaFerramentas = $ferramentas !== [];

        // Preco fixo por conversa quando ha ferramenta disponivel (nao varia
        // se o modelo consultou ou nao NESTA mensagem especifica): ver o
        // comentario de `chat_com_ferramentas` em config/ia.php sobre por que
        // nao cobra dinamicamente pelo resultado.
        $acao = $usaFerramentas ? 'chat_com_ferramentas' : 'chat';

        // Preenchido pelo closure abaixo com os documentos que
        // buscar_em_documentos/ler_documento (Camada 2) referenciaram nesta
        // troca -- so para o rodape do frontend poder linkar direto pro
        // documento (ver 'fontes_documentos' mais abaixo e AiAssistantPanel).
        // Nao filtra nada por si so: e so o metadado (id+titulo) dos MESMOS
        // documentos que cada ferramenta ja considerou visiveis.
        $documentosReferenciados = [];

        // Closure NOMEADA (nao inline dentro do `fn` abaixo) de proposito: um
        // `use (&$documentosReferenciados)` dentro de uma closure aninhada
        // DIRETO no corpo de uma arrow function (`fn`) se liga a captura POR
        // VALOR que a arrow function faz automaticamente do nome de fora
        // (uma copia local dela, criada no instante em que o `fn` e
        // construido) -- nao a variavel original desta funcao. Extraindo a
        // closure para uma variavel primeiro, o `fn` so captura por valor o
        // HANDLE do objeto Closure (que continua sendo o MESMO objeto,
        // fechado sobre o `&$documentosReferenciados` certo), entao a
        // referencia chega intacta ao array usado mais abaixo.
        $executarFerramenta = function (string $nome, array $argumentos) use ($ferramentas, $empresaId, $request, &$documentosReferenciados) {
            $resultado = IaFerramentaRegistro::executar($ferramentas, $empresaId, $request->user(), $nome, $argumentos);

            foreach ($resultado['documentos_referenciados'] ?? [] as $doc) {
                if (isset($doc['id'], $doc['titulo'])) {
                    $documentosReferenciados[(int) $doc['id']] = [
                        'id' => (int) $doc['id'],
                        'titulo' => (string) $doc['titulo'],
                    ];
                }
            }

            return $resultado;
        };

        try {
            $resposta = IaExecutor::executar(
                $empresaId,
                $request->user(),
                $acao,
                $usaFerramentas
                    ? fn (AiService $s) => $s->conversarComFerramentas(
                        $mensagensParaIa,
                        self::SYSTEM_PROMPT . self::INSTRUCAO_FERRAMENTAS,
                        IaFerramentaRegistro::schemas($ferramentas),
                        $executarFerramenta
                    )
                    : fn (AiService $s) => $s->conversar($mensagensParaIa, self::SYSTEM_PROMPT)
            );
        } catch (CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro no chat de IA', ['error' => $e->getMessage(), 'conversa_id' => $conversa->id]);

            return response()->json([
                'success' => false,
                'message' => 'Erro ao consultar o assistente de IA: ' . $e->getMessage(),
            ], 500);
        }

        $primeiraMensagem = $existentes->isEmpty();

        try {
            [$mensagemUsuario, $mensagemAssistente] = DB::transaction(function () use (
                $conversa, $conteudoUsuario, $resposta, $primeiraMensagem, $empresaId, $request, $acao, $documentosReferenciados
            ) {
                $mensagemUsuario = $conversa->mensagens()->create([
                    'papel' => 'usuario',
                    'conteudo' => $conteudoUsuario,
                ]);

                if ($primeiraMensagem && $conversa->titulo === null) {
                    $conversa->update(['titulo' => Str::limit($conteudoUsuario, 60)]);
                }

                // O IaExecutor ja registrou o consumo (se conseguiu) antes de
                // devolver a resposta; a mensagem da IA so pendura o vinculo com
                // a linha mais recente do ledger para este par empresa/usuario.
                // Filtra pela `$acao` REALMENTE usada nesta chamada ('chat' ou
                // 'chat_com_ferramentas') -- senao, numa empresa com as duas
                // acoes intercaladas, a busca por 'chat' pegaria uma linha
                // antiga e amarraria a mensagem errada ao consumo errado.
                $consumo = IaConsumo::where('empresa_id', $empresaId)
                    ->where('user_id', $request->user()->id)
                    ->where('acao', $acao)
                    ->latest('id')
                    ->first();

                $mensagemAssistente = $conversa->mensagens()->create([
                    'papel' => 'assistente',
                    'conteudo' => $resposta->texto,
                    'ia_consumo_id' => $consumo?->id,
                    // Rodape discreto no frontend ("consultei: documentos")
                    // quando a IA de fato usou alguma ferramenta -- null (nao
                    // []) para o caso comum de resposta sem consulta, ver
                    // IaMensagem::$casts.
                    'fontes' => $resposta->fontesConsultadas !== [] ? $resposta->fontesConsultadas : null,
                    // Documentos citados por buscar_em_documentos/ler_documento
                    // nesta troca (Camada 2) -- null (nao []) quando nenhuma
                    // das duas rodou ou nenhuma achou documento, mesmo padrao
                    // de 'fontes' acima (ver IaMensagem::$casts).
                    'fontes_documentos' => $documentosReferenciados !== [] ? array_values($documentosReferenciados) : null,
                ]);

                $conversa->touch();

                return [$mensagemUsuario, $mensagemAssistente];
            });
        } catch (\Throwable $e) {
            Log::error('IA: resposta paga não persistida', [
                'conversa_id' => $conversa->id,
                'empresa_id' => $empresaId,
                'user_id' => $request->user()->id,
                'acao' => $acao,
            ]);
            throw $e;
        }

        return response()->json([
            'mensagem_usuario' => $mensagemUsuario,
            'mensagem_assistente' => $mensagemAssistente,
            'saldo' => IaCreditoService::saldo($empresaId),
        ]);
    }
}
