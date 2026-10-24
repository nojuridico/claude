<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketMensagem;
use App\Models\TicketAnexo;
use App\Models\TicketMensagemAnexo;
use App\Models\Setor;
use App\Models\Notificacao;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TicketController extends Controller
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


    public function index(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        $query = Ticket::with(['setor', 'user', 'ultimaMensagem'])
            ->where('empresa_id', $empresaId)
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        if ($request->filled('search')) {
            $query->where('titulo', 'like', "%{$request->search}%");
        }

        $tickets = $query->paginate(15);

        return response()->json($tickets);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        $validated = $request->validate([
            'setor_id' => 'required|exists:setores,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'required|string',
            'tipo' => 'in:suporte_tecnico,suporte_juridico',
            'prioridade' => 'in:baixa,media,alta,urgente',
            'anexos' => 'nullable|array',
            'anexos.*' => 'file|max:409600', // max 10MB por arquivo
        ]);

        $ticket = Ticket::create([
            'empresa_id' => $empresaId,
            'user_id' => $user->id,
            'setor_id' => $validated['setor_id'],
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'],
            'prioridade' => $validated['prioridade'] ?? 'media',
            'tipo' => $validated['tipo'] ?? 'suporte_tecnico',
            'status' => 'aberto',
        ]);

        // Criar mensagem inicial
        $mensagemInicial = TicketMensagem::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'mensagem' => $validated['descricao'],
            'is_admin' => false,
        ]);

        // Salvar anexos (no ticket e na mensagem inicial)
        if ($request->hasFile('anexos')) {
            foreach ($request->file('anexos') as $arquivo) {
                $caminho = $arquivo->store("tickets/{$ticket->id}", 'public');

                TicketAnexo::create([
                    'ticket_id' => $ticket->id,
                    'nome_original' => $arquivo->getClientOriginalName(),
                    'caminho' => $caminho,
                    'tipo_mime' => $arquivo->getMimeType(),
                    'tamanho' => $arquivo->getSize(),
                ]);

                // Vincular também à mensagem inicial para aparecer no chat
                TicketMensagemAnexo::create([
                    'ticket_mensagem_id' => $mensagemInicial->id,
                    'nome_original' => $arquivo->getClientOriginalName(),
                    'caminho' => $caminho,
                    'tipo_mime' => $arquivo->getMimeType(),
                    'tamanho' => $arquivo->getSize(),
                ]);
            }
        }

        // Notificar admins sobre novo ticket
        Notificacao::notificarAdmin(
            $ticket->id,
            'Novo ticket aberto',
            'Ticket: ' . $ticket->titulo . ' - Setor: ' . $ticket->setor->nome
        );

        return response()->json($ticket->load(['setor', 'user', 'mensagens.anexos', 'anexos']), 201);
    }

    public function show(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        $ticket = Ticket::with(['setor', 'user', 'mensagens.user', 'mensagens.anexos', 'anexos'])
            ->where('empresa_id', $empresaId)
            ->findOrFail($id);

        return response()->json($ticket);
    }

    public function responder(Request $request, $id)
    {
        $user = auth()->user();
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        $ticket = Ticket::where('empresa_id', $empresaId)->findOrFail($id);

        $validated = $request->validate([
            'mensagem' => 'required|string',
            'anexos' => 'nullable|array',
            'anexos.*' => 'file|max:409600',
        ]);

        $mensagem = TicketMensagem::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'mensagem' => $validated['mensagem'],
            'is_admin' => false,
        ]);

        // Salvar anexos da mensagem
        if ($request->hasFile('anexos')) {
            foreach ($request->file('anexos') as $arquivo) {
                $caminho = $arquivo->store("tickets/{$ticket->id}/mensagens", 'public');

                TicketMensagemAnexo::create([
                    'ticket_mensagem_id' => $mensagem->id,
                    'nome_original' => $arquivo->getClientOriginalName(),
                    'caminho' => $caminho,
                    'tipo_mime' => $arquivo->getMimeType(),
                    'tamanho' => $arquivo->getSize(),
                ]);
            }
        }

        // Atualizar status para aguardando resposta do admin
        if ($ticket->status === 'aguardando_resposta') {
            $ticket->update(['status' => 'em_andamento']);
        }

        // Notificar admins sobre nova mensagem
        Notificacao::notificarAdmin(
            $ticket->id,
            'Nova mensagem no ticket',
            'Ticket: ' . $ticket->titulo
        );

        return response()->json($mensagem->load(['user', 'anexos']));
    }

    public function setores()
    {
        $setores = Setor::where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
        return response()->json($setores);
    }

    public function downloadAnexo(Request $request, $id, $anexoId)
    {
        // Validar token via query string
        $token = $request->query('token');
        if (!$token) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $accessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $user = $accessToken->tokenable;
        if (!$user) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        // `users` nao tem coluna `empresa_id` — o vinculo e N:N via
        // `user_empresas`. Ler $user->empresa_id devolvia sempre null, entao
        // este download respondia 400 para todo mundo, desde sempre.
        // Esta rota fica fora do grupo `empresa` (autentica por token na query
        // string, para link direto), logo resolve e valida o vinculo aqui.
        $empresaId = $request->query('empresa_id')
            ?? \App\Models\UserEmpresa::where('user_id', $user->id)
                ->where(function ($q) {
                    $q->where('ativo', true)->orWhereNull('ativo');
                })
                ->orderBy('id')
                ->value('empresa_id');

        if (!$empresaId || !\App\Services\PermissaoService::pertenceAEmpresa($user, (int) $empresaId)) {
            return response()->json(['message' => 'Empresa não identificada'], 403);
        }
        $empresaId = (int) $empresaId;

        // Verificar se o ticket pertence à empresa
        $ticket = Ticket::where('empresa_id', $empresaId)->find($id);
        if (!$ticket) {
            return response()->json(['message' => 'Ticket não encontrado'], 404);
        }

        // Procurar anexo do ticket ou da mensagem
        $anexo = TicketAnexo::where('id', $anexoId)->where('ticket_id', $ticket->id)->first();

        if (!$anexo) {
            $anexo = TicketMensagemAnexo::where('id', $anexoId)
                ->whereHas('mensagem', function ($q) use ($ticket) {
                    $q->where('ticket_id', $ticket->id);
                })
                ->first();
        }

        if (!$anexo) {
            return response()->json(['message' => 'Anexo não encontrado'], 404);
        }

        $path = Storage::disk('public')->path($anexo->caminho);

        if (!file_exists($path)) {
            return response()->json(['message' => 'Arquivo não encontrado'], 404);
        }

        return response()->download($path, $anexo->nome_original);
    }

    public function destroy(Request $request, $id)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não selecionada'], 400);
        }

        $ticket = Ticket::where('empresa_id', $empresaId)->find($id);

        if (!$ticket) {
            return response()->json(['message' => 'Ticket não encontrado'], 404);
        }

        try {
            // Deletar anexos de mensagens do disco
            foreach ($ticket->mensagens as $mensagem) {
                foreach ($mensagem->anexos as $anexo) {
                    Storage::disk('public')->delete($anexo->caminho);
                }
                $mensagem->anexos()->delete();
            }

            // Deletar mensagens
            $ticket->mensagens()->delete();

            // Deletar anexos do ticket do disco
            foreach ($ticket->anexos as $anexo) {
                Storage::disk('public')->delete($anexo->caminho);
            }
            $ticket->anexos()->delete();

            // Deletar pasta de arquivos do ticket
            Storage::disk('public')->deleteDirectory("tickets/{$ticket->id}");

            $ticket->delete();

            return response()->json(['message' => 'Ticket excluído com sucesso!']);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Erro ao excluir ticket: ' . $e->getMessage()], 500);
        }
    }

    public function editarMensagem(Request $request, $mensagemId)
    {
        $user = auth()->user();

        $mensagem = TicketMensagem::findOrFail($mensagemId);

        // Só pode editar mensagens próprias (não admin)
        if ($mensagem->user_id !== $user->id || $mensagem->is_admin) {
            return response()->json(['message' => 'Sem permissão para editar esta mensagem'], 403);
        }

        $validated = $request->validate([
            'mensagem' => 'required|string',
        ]);

        $mensagem->update([
            'mensagem' => $validated['mensagem'],
        ]);

        return response()->json($mensagem->load(['user', 'anexos']));
    }

    public function excluirMensagem(Request $request, $mensagemId)
    {
        $user = auth()->user();

        $mensagem = TicketMensagem::findOrFail($mensagemId);

        // Só pode excluir mensagens próprias (não admin)
        if ($mensagem->user_id !== $user->id || $mensagem->is_admin) {
            return response()->json(['message' => 'Sem permissão para excluir esta mensagem'], 403);
        }

        // Só pode excluir até 3 horas após envio
        $horasDesdeEnvio = now()->diffInHours($mensagem->created_at);
        if ($horasDesdeEnvio > 3) {
            return response()->json(['message' => 'Só é possível excluir mensagens enviadas há menos de 3 horas'], 403);
        }

        // Deletar anexos da mensagem
        foreach ($mensagem->anexos as $anexo) {
            Storage::disk('public')->delete($anexo->caminho);
        }
        $mensagem->anexos()->delete();

        $mensagem->delete();

        return response()->json(['message' => 'Mensagem excluída com sucesso']);
    }
}
