<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketMensagem;
use App\Models\TicketAnexo;
use App\Models\TicketMensagemAnexo;
use App\Models\Notificacao;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TicketController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();

        $query = Ticket::with(['setor', 'user', 'empresa', 'ultimaMensagem'])
            ->orderBy('created_at', 'desc');

        // Filtrar por permissões do admin
        if (!$user->ver_todos_tickets) {
            $setoresIds = $user->setores_ids ?? [];
            if (empty($setoresIds)) {
                // Se não tem setores vinculados e não pode ver todos, retorna vazio
                return response()->json(['data' => [], 'total' => 0]);
            }
            $query->whereIn('setor_id', $setoresIds);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('setor_id')) {
            $query->where('setor_id', $request->setor_id);
        }

        if ($request->filled('prioridade')) {
            $query->where('prioridade', $request->prioridade);
        }

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('titulo', 'like', "%{$search}%")
                    ->orWhereHas('empresa', fn($q) => $q->where('razao_social', 'like', "%{$search}%"));
            });
        }

        $tickets = $query->paginate(15);

        return response()->json($tickets);
    }

    public function show($id)
    {
        $user = auth()->user();

        $query = Ticket::with(['setor', 'user', 'empresa', 'mensagens.user', 'mensagens.anexos', 'anexos']);

        // Verificar permissão
        if (!$user->ver_todos_tickets) {
            $setoresIds = $user->setores_ids ?? [];
            $query->whereIn('setor_id', $setoresIds);
        }

        $ticket = $query->findOrFail($id);

        return response()->json($ticket);
    }

    public function responder(Request $request, $id)
    {
        $user = auth()->user();

        $query = Ticket::query();

        // Verificar permissão
        if (!$user->ver_todos_tickets) {
            $setoresIds = $user->setores_ids ?? [];
            $query->whereIn('setor_id', $setoresIds);
        }

        $ticket = $query->findOrFail($id);

        $validated = $request->validate([
            'mensagem' => 'required|string',
            'anexos' => 'nullable|array',
            'anexos.*' => 'file|max:409600',
        ]);

        $mensagem = TicketMensagem::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'mensagem' => $validated['mensagem'],
            'is_admin' => true,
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

        // Atualizar status para aguardando resposta do cliente
        $ticket->update(['status' => 'aguardando_resposta']);

        // Notificar o usuário que criou o ticket
        Notificacao::notificarEmpresa(
            $ticket->user_id,
            $ticket->empresa_id,
            $ticket->id,
            'Nova resposta no ticket',
            'O suporte respondeu ao ticket: ' . $ticket->titulo
        );

        return response()->json($mensagem->load(['user', 'anexos']));
    }

    public function atualizarStatus(Request $request, $id)
    {
        $user = auth()->user();

        $query = Ticket::query();

        if (!$user->ver_todos_tickets) {
            $setoresIds = $user->setores_ids ?? [];
            $query->whereIn('setor_id', $setoresIds);
        }

        $ticket = $query->findOrFail($id);

        $validated = $request->validate([
            'status' => 'sometimes|in:aberto,pendente,em_andamento,aguardando_resposta,resolvido,fechado',
            'setor_id' => 'sometimes|exists:setores,id',
            'prioridade' => 'sometimes|in:baixa,media,alta,urgente',
        ]);

        $ticket->update($validated);

        return response()->json($ticket->load(['setor', 'empresa']));
    }

    public function estatisticas()
    {
        $user = auth()->user();

        $query = Ticket::query();

        if (!$user->ver_todos_tickets) {
            $setoresIds = $user->setores_ids ?? [];
            $query->whereIn('setor_id', $setoresIds);
        }

        $total = (clone $query)->count();
        $abertos = (clone $query)->where('status', 'aberto')->count();
        $emAndamento = (clone $query)->where('status', 'em_andamento')->count();
        $aguardando = (clone $query)->where('status', 'aguardando_resposta')->count();
        $resolvidos = (clone $query)->where('status', 'resolvido')->count();

        return response()->json([
            'total' => $total,
            'abertos' => $abertos,
            'em_andamento' => $emAndamento,
            'aguardando_resposta' => $aguardando,
            'resolvidos' => $resolvidos,
        ]);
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
        if (!$user || !$user->is_admin) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $query = Ticket::query();

        if (!$user->ver_todos_tickets) {
            $setoresIds = $user->setores_ids ?? [];
            $query->whereIn('setor_id', $setoresIds);
        }

        $ticket = $query->find($id);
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

    public function editarMensagem(Request $request, $mensagemId)
    {
        $user = auth()->user();

        $mensagem = TicketMensagem::findOrFail($mensagemId);

        // Admin só pode editar suas próprias mensagens (is_admin)
        if ($mensagem->user_id !== $user->id || !$mensagem->is_admin) {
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

        // Admin só pode excluir suas próprias mensagens (is_admin)
        if ($mensagem->user_id !== $user->id || !$mensagem->is_admin) {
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
