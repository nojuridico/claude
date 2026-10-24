<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Notificacao;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\NotificacaoSigiloService;
use App\Services\PermissaoService;
use Illuminate\Http\Request;

class NotificacaoController extends Controller
{
    /**
     * Obter empresa_id do header ou session
     */
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }


    /**
     * Precisa da habilidade notificacoes.receber (temHabilidade ja resolve owner
     * internamente) E nao ter desativado o recebimento de alertas no proprio perfil.
     */
    private function podeReceberNotificacoes(User $user, int $empresaId): bool
    {
        if (!PermissaoService::temHabilidade($user, $empresaId, 'notificacoes.receber')) {
            return false;
        }

        $userEmpresa = UserEmpresa::where('user_id', $user->id)
            ->where('empresa_id', $empresaId)
            ->first();

        return $userEmpresa?->notificacoes_ativas ?? true;
    }

    /**
     * Notificação de obrigação carrega o título do documento. Quem não alcança
     * a pasta do documento não pode ver, marcar nem excluir a notificação dele.
     */
    private function podeVer(Notificacao $notificacao, User $user, int $empresaId): bool
    {
        return NotificacaoSigiloService::filtrarPara(collect([$notificacao]), $user, $empresaId)->isNotEmpty();
    }

    /**
     * Escopo do sino: notificação desta empresa endereçada a este usuário
     * (`user_id` dele) OU sem destinatário (`user_id` null — aviso de empresa,
     * que todo mundo vê).
     *
     * Antes o sino listava tudo da empresa. Notificação endereçada — resposta
     * de chamado, aviso de obrigação societária — aparecia para todos, e as
     * ações de marcar/excluir mexiam na notificação alheia.
     */
    private function doUsuario(int $empresaId, User $user): \Illuminate\Database\Eloquent\Builder
    {
        return Notificacao::where('admin', false)
            ->where('empresa_id', $empresaId)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)->orWhereNull('user_id');
            });
    }

    /**
     * Ids que este usuário enxerga, para as operações em massa não atingirem
     * notificação de pasta sigilosa alheia.
     */
    private function idsVisiveis(\Illuminate\Database\Eloquent\Builder $query, User $user, int $empresaId): array
    {
        $notificacoes = (clone $query)->get(['id', 'obrigacao_id']);

        return NotificacaoSigiloService::filtrarPara($notificacoes, $user, $empresaId)
            ->pluck('id')->all();
    }

    public function index(Request $request)
    {
        $user = auth()->user();
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        if (!$this->podeReceberNotificacoes($user, $empresaId)) {
            return response()->json([]);
        }

        $query = $this->doUsuario($empresaId, $user)
            ->with('obrigacao:id,documento_id')
            ->orderBy('created_at', 'desc');

        // Busca mais que o teto porque o filtro de sigilo derruba linhas depois
        // da query — senão uma pasta sigilosa encurtaria a lista de quem não a vê.
        $notificacoes = NotificacaoSigiloService::filtrarPara($query->limit(60)->get(), $user, $empresaId)
            ->take(20)
            ->values();

        return response()->json($notificacoes);
    }

    public function marcarLida(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        if (!$this->podeReceberNotificacoes(auth()->user(), $empresaId)) {
            return response()->json(['message' => 'Sem permissão para acessar notificações'], 403);
        }

        // Notificação de outra pessoa cai no findOrFail: 404, não 403 — confirmar
        // a existência já seria vazar.
        $notificacao = $this->doUsuario($empresaId, auth()->user())->findOrFail($id);

        if (!$this->podeVer($notificacao, auth()->user(), $empresaId)) {
            abort(404);
        }

        $notificacao->update(['lida' => true]);

        return response()->json(['message' => 'Notificação marcada como lida']);
    }

    public function marcarTodasLidas(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        if (!$this->podeReceberNotificacoes(auth()->user(), $empresaId)) {
            return response()->json(['message' => 'Sem permissão para acessar notificações'], 403);
        }

        $query = $this->doUsuario($empresaId, auth()->user())->where('lida', false);

        Notificacao::whereIn('id', $this->idsVisiveis($query, auth()->user(), $empresaId))
            ->update(['lida' => true]);

        return response()->json(['message' => 'Todas as notificações foram marcadas como lidas']);
    }

    public function excluir(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        if (!$this->podeReceberNotificacoes(auth()->user(), $empresaId)) {
            return response()->json(['message' => 'Sem permissão para acessar notificações'], 403);
        }

        // Idem marcarLida: notificação de outra pessoa não existe para este usuário.
        $notificacao = $this->doUsuario($empresaId, auth()->user())->findOrFail($id);

        if (!$this->podeVer($notificacao, auth()->user(), $empresaId)) {
            abort(404);
        }

        $notificacao->delete();

        return response()->json(['message' => 'Notificação excluída']);
    }

    public function excluirTodas(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        if (!$this->podeReceberNotificacoes(auth()->user(), $empresaId)) {
            return response()->json(['message' => 'Sem permissão para acessar notificações'], 403);
        }

        $apenasLidas = filter_var($request->query('apenas_lidas', false), FILTER_VALIDATE_BOOLEAN);

        $query = $this->doUsuario($empresaId, auth()->user());
        if ($apenasLidas) {
            $query->where('lida', true);
        }
        $count = Notificacao::whereIn('id', $this->idsVisiveis($query, auth()->user(), $empresaId))->delete();

        return response()->json([
            'message' => $apenasLidas ? "{$count} notificações lidas excluídas" : "{$count} notificações excluídas",
            'excluidas' => $count,
        ]);
    }
}
