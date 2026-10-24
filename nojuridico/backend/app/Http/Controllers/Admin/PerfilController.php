<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PerfilController extends Controller
{
    /**
     * Retorna dados do admin logado
     */
    public function show(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'subtipo' => $user->subtipo,
            'created_at' => $user->created_at,
        ]);
    }

    /**
     * Atualiza perfil do admin
     */
    public function update(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'subtipo' => 'nullable|string|in:admin,advogado',
            'senha_atual' => 'nullable|string|required_with:nova_senha',
            'nova_senha' => [
                'nullable',
                'string',
                'confirmed',
                Password::min(6),
            ],
        ]);

        // Verifica senha atual se for alterar senha
        if (!empty($validated['nova_senha'])) {
            if (!Hash::check($validated['senha_atual'], $user->password)) {
                return response()->json([
                    'message' => 'Senha atual incorreta',
                    'errors' => ['senha_atual' => ['A senha atual está incorreta']],
                ], 422);
            }

            $user->password = Hash::make($validated['nova_senha']);
        }

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->subtipo = $validated['subtipo'] ?? $user->subtipo;
        $user->save();

        return response()->json([
            'message' => 'Perfil atualizado com sucesso',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'subtipo' => $user->subtipo,
            ],
        ]);
    }
}
