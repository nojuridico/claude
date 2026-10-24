<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notificacao;
use Illuminate\Http\Request;

class NotificacaoController extends Controller
{
    public function index(Request $request)
    {
        $query = Notificacao::where('admin', true)
            ->orderBy('created_at', 'desc');

        if ($request->filled('nao_lidas') && $request->nao_lidas) {
            $query->where('lida', false);
        }

        $notificacoes = $query->limit(20)->get();

        return response()->json($notificacoes);
    }

    public function marcarLida($id)
    {
        $notificacao = Notificacao::where('admin', true)
            ->findOrFail($id);

        $notificacao->update(['lida' => true]);

        return response()->json(['message' => 'Notificação marcada como lida']);
    }

    public function marcarTodasLidas()
    {
        Notificacao::where('admin', true)
            ->where('lida', false)
            ->update(['lida' => true]);

        return response()->json(['message' => 'Todas as notificações foram marcadas como lidas']);
    }
}
