<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Habilidade;
use Illuminate\Http\Request;

class HabilidadeController extends Controller
{
    public function index(Request $request)
    {
        $query = Habilidade::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nome', 'like', "%{$search}%")
                    ->orWhere('descricao', 'like', "%{$search}%");
            });
        }

        // Agrupar por módulo
        if ($request->boolean('agrupar')) {
            $habilidades = $query->orderBy('nome')->get()->groupBy(function ($hab) {
                return explode('.', $hab->nome)[0] ?? 'outros';
            });
            return response()->json($habilidades);
        }

        $habilidades = $query->orderBy('nome')->get();

        return response()->json($habilidades);
    }
}
