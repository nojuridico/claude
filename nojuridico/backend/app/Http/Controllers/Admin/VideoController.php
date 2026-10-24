<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Video;
use Illuminate\Http\Request;

class VideoController extends Controller
{
    public function index()
    {
        $videos = Video::orderBy('ordem')->orderByDesc('id')->get();
        return response()->json(['videos' => $videos]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string|max:500',
            'youtube_url' => 'required|string|max:500',
            'local' => 'nullable|string|max:50',
            'ordem' => 'nullable|integer|min:0',
            'ativo' => 'nullable|boolean',
        ]);

        $youtubeId = Video::extrairYoutubeId($validated['youtube_url']);
        if (!$youtubeId) {
            return response()->json([
                'message' => 'URL do YouTube invalida. Use formato youtube.com/watch?v=XXX, youtu.be/XXX, ou apenas o ID.',
            ], 422);
        }

        $video = Video::create([
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'youtube_url' => $validated['youtube_url'],
            'youtube_id' => $youtubeId,
            'local' => $validated['local'] ?? 'landing',
            'ordem' => $validated['ordem'] ?? 0,
            'ativo' => $validated['ativo'] ?? true,
        ]);

        return response()->json(['video' => $video, 'message' => 'Video criado.'], 201);
    }

    public function update(Request $request, int $id)
    {
        $video = Video::findOrFail($id);

        $validated = $request->validate([
            'titulo' => 'sometimes|required|string|max:255',
            'descricao' => 'nullable|string|max:500',
            'youtube_url' => 'sometimes|required|string|max:500',
            'local' => 'nullable|string|max:50',
            'ordem' => 'nullable|integer|min:0',
            'ativo' => 'nullable|boolean',
        ]);

        if (isset($validated['youtube_url'])) {
            $youtubeId = Video::extrairYoutubeId($validated['youtube_url']);
            if (!$youtubeId) {
                return response()->json(['message' => 'URL do YouTube invalida.'], 422);
            }
            $validated['youtube_id'] = $youtubeId;
        }

        $video->update($validated);
        return response()->json(['video' => $video->fresh(), 'message' => 'Video atualizado.']);
    }

    public function destroy(int $id)
    {
        $video = Video::findOrFail($id);
        $video->delete();
        return response()->json(['message' => 'Video removido.']);
    }
}
