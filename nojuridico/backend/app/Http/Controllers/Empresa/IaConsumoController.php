<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Services\Ia\IaCreditoService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Painel de consumo de IA da empresa: quanto sobrou, quanto foi gasto e em
 * que. Fala a lingua de credito, nunca de token — token e dado de margem,
 * so aparece no painel Admin (ver Admin\IaConsumoController).
 */
class IaConsumoController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * Traduz a acao para o que ela representa pra empresa (spec, secao h).
     * Acao sem entrada aqui cai no proprio nome — melhor um rotulo cru do
     * que a tela quebrar por uma acao nova sem tradutor ainda.
     */
    private const ROTULOS = [
        'gerar_modelo' => 'documentos gerados',
        'analisar_arquivo' => 'arquivos analisados',
        'avaliar' => 'avaliações',
        'sugerir_obrigacoes' => 'sugestões de obrigações',
        'analisar_metadados' => 'análises de metadados',
        'sugerir_clausula' => 'sugestões de cláusula',
        'melhorar' => 'melhorias de texto',
        'sugerir_funcao_partes' => 'sugestões de função das partes',
        'chat' => 'perguntas ao assistente',
        'chat_com_ferramentas' => 'perguntas ao assistente com consulta a dados',
    ];

    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    private function rotulo(string $acao): string
    {
        return self::ROTULOS[$acao] ?? $acao;
    }

    /**
     * GET /empresa/ia/consumo — visao da empresa no ciclo corrente.
     *
     * `por_usuario` so entra pra quem tem `usuarios.visualizar` (ou e owner):
     * ver quem gastou o que e dado de gestao, nao de uso pessoal — sem a
     * habilidade a chave vem ausente do payload, nao vazia.
     *
     * Compras de pacote (`acao = 'compra_pacote'`) nunca entram em `por_acao`
     * nem em `gasto` — tem bloco proprio (`pacotes_comprados`), porque sao
     * credito entrando, nao uso saindo.
     */
    public function index(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $ciclo = IaCreditoService::cicloAtual($empresaId);
        $origem = Empresa::iaOrigemDe($empresaId);
        $cota = IaCreditoService::cotaDoPlano($empresaId) ?? 0;
        $detalhado = IaCreditoService::saldoDetalhado($empresaId);

        $consumoDoCiclo = IaConsumo::where('empresa_id', $empresaId)
            ->where('ciclo_inicio', $ciclo->toDateString())
            ->where('acao', '!=', 'compra_pacote');

        // `custo_centavos` entra porque com chave propria o credito e sempre
        // zero: sem ele o painel dessa empresa mostraria uso sem custo nenhum,
        // que e justamente o que ela precisa acompanhar (ela paga a OpenAI).
        $porAcao = (clone $consumoDoCiclo)
            ->selectRaw('acao, COUNT(*) as chamadas, SUM(creditos) as creditos, SUM(custo_centavos) as custo_centavos')
            ->groupBy('acao')
            ->orderByDesc('chamadas')
            ->get()
            ->map(fn ($linha) => [
                'acao' => $linha->acao,
                'chamadas' => (int) $linha->chamadas,
                'creditos' => (int) $linha->creditos,
                'custo_centavos' => (int) $linha->custo_centavos,
                'rotulo' => $this->rotulo($linha->acao),
            ])
            ->values();

        $gasto = (int) $porAcao->sum('creditos');

        // `origem_credito = 'compra'` sozinho nao basta: todo consumo debitado
        // da conta comprada (apos a cota acabar) tambem grava essa origem —
        // so `acao = 'compra_pacote'` distingue a compra em si do gasto dela.
        $pacotesComprados = IaConsumo::where('empresa_id', $empresaId)
            ->where('origem_credito', 'compra')
            ->where('acao', 'compra_pacote')
            ->orderByDesc('created_at')
            ->get(['creditos', 'custo_centavos', 'created_at'])
            ->map(fn ($linha) => [
                // Compra grava `creditos` negativo (ver IaCreditoService::lancarCredito);
                // aqui e exibicao, entao mostra o valor positivo que a empresa recebeu.
                'creditos' => abs((int) $linha->creditos),
                'custo_centavos' => (int) $linha->custo_centavos,
                'comprado_em' => optional($linha->created_at)->toIso8601String(),
            ])
            ->values();

        // Uso e custo aparecem nos dois modelos. Saldo, cota e pacotes so
        // existem para quem esta no plano de creditos: mostrar "saldo 0" para
        // quem paga a propria OpenAI seria mentira com cara de alerta. As
        // chaves ficam AUSENTES do payload, nao zeradas — o front distingue.
        $payload = [
            'ciclo_inicio' => $ciclo->toDateString(),
            'ia_origem' => $origem,
            'chamadas' => (int) $porAcao->sum('chamadas'),
            'custo_centavos' => (int) $porAcao->sum('custo_centavos'),
            'por_acao' => $porAcao,
        ];

        if ($origem === Empresa::IA_PLATAFORMA) {
            $payload += [
                'renova_em' => $ciclo->copy()->addMonth()->toDateString(),
                'cota' => $cota,
                'saldo' => $detalhado['cota'] + $detalhado['comprado'],
                'saldo_cota' => $detalhado['cota'],
                'saldo_comprado' => $detalhado['comprado'],
                'gasto' => $gasto,
                'pacotes_comprados' => $pacotesComprados,
            ];
        }

        if (PermissaoService::pode($request->user(), $empresaId, 'usuarios.visualizar')) {
            $payload['por_usuario'] = (clone $consumoDoCiclo)
                ->join('users', 'users.id', '=', 'ia_consumos.user_id')
                ->selectRaw('ia_consumos.user_id as user_id, users.name as nome, COUNT(*) as chamadas, SUM(ia_consumos.creditos) as creditos')
                ->groupBy('ia_consumos.user_id', 'users.name')
                ->orderByDesc('creditos')
                ->get()
                ->map(fn ($linha) => [
                    'user_id' => (int) $linha->user_id,
                    'nome' => $linha->nome,
                    'chamadas' => (int) $linha->chamadas,
                    'creditos' => (int) $linha->creditos,
                ])
                ->values();
        }

        return response()->json($payload);
    }

    /**
     * GET /empresa/ia/consumo/meu — consumo do proprio usuario autenticado no
     * ciclo corrente, sempre disponivel (e o dado da propria pessoa, nao
     * depende de nenhuma habilidade de gestao). Nunca inclui `user_id` de
     * outra pessoa: o filtro por `user_id` do usuario autenticado e o unico
     * criterio de selecao das linhas.
     */
    public function meu(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $ciclo = IaCreditoService::cicloAtual($empresaId);

        $porAcao = IaConsumo::where('empresa_id', $empresaId)
            ->where('user_id', $request->user()->id)
            ->where('ciclo_inicio', $ciclo->toDateString())
            ->where('acao', '!=', 'compra_pacote')
            ->selectRaw('acao, COUNT(*) as chamadas, SUM(creditos) as creditos, SUM(custo_centavos) as custo_centavos')
            ->groupBy('acao')
            ->orderByDesc('chamadas')
            ->get()
            ->map(fn ($linha) => [
                'acao' => $linha->acao,
                'chamadas' => (int) $linha->chamadas,
                'creditos' => (int) $linha->creditos,
                'custo_centavos' => (int) $linha->custo_centavos,
                'rotulo' => $this->rotulo($linha->acao),
            ])
            ->values();

        return response()->json([
            'ciclo_inicio' => $ciclo->toDateString(),
            'ia_origem' => Empresa::iaOrigemDe($empresaId),
            'gasto' => (int) $porAcao->sum('creditos'),
            'chamadas' => (int) $porAcao->sum('chamadas'),
            'custo_centavos' => (int) $porAcao->sum('custo_centavos'),
            'por_acao' => $porAcao,
        ]);
    }
}
