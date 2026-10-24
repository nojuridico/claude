<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\UserEmpresa;
use App\Services\PermissaoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class BrandingController extends Controller
{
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


    public function show(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $empresa = Empresa::findOrFail($empresaId);

        $logoUrl = null;
        if ($empresa->logo) {
            $logoUrl = str_starts_with($empresa->logo, 'http')
                ? $empresa->logo
                : Storage::disk('public')->url($empresa->logo);
        }

        return response()->json([
            'logo' => $empresa->logo,
            'logo_url' => $logoUrl,
            'cor_primaria' => $empresa->cor_primaria,
            'cor_secundaria' => $empresa->cor_secundaria,
        ]);
    }

    public function update(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'configuracoes.editar')) {
            return response()->json(['message' => 'Sem permissão para editar configurações da empresa'], 403);
        }

        $validated = $request->validate([
            'cor_primaria' => 'nullable|string|regex:/^#[0-9a-fA-F]{6}$/',
            'cor_secundaria' => 'nullable|string|regex:/^#[0-9a-fA-F]{6}$/',
            'logo' => 'nullable|file|mimes:jpg,jpeg,png,svg,webp|max:5120',
        ], [
            'cor_primaria.regex' => 'A cor primária deve estar no formato HEX (ex: #18130f).',
            'cor_secundaria.regex' => 'A cor secundária deve estar no formato HEX (ex: #fe8330).',
            'logo.mimes' => 'O logo deve ser uma imagem JPG, PNG, SVG ou WEBP.',
            'logo.max' => 'O logo não pode ultrapassar 5MB.',
        ]);

        try {
            $empresa = Empresa::findOrFail($empresaId);

            if ($request->hasFile('logo')) {
                $arquivo = $request->file('logo');

                if ($empresa->logo && Storage::disk('public')->exists($empresa->logo)) {
                    Storage::disk('public')->delete($empresa->logo);
                }

                $extensao = $arquivo->getClientOriginalExtension();
                $nome = 'empresa_' . $empresa->id . '_logo_' . time() . '.' . $extensao;
                $path = $arquivo->storeAs('empresas/' . $empresa->id, $nome, 'public');

                $empresa->logo = $path;
            }

            if (array_key_exists('cor_primaria', $validated)) {
                $empresa->cor_primaria = $validated['cor_primaria'] ?: null;
            }
            if (array_key_exists('cor_secundaria', $validated)) {
                $empresa->cor_secundaria = $validated['cor_secundaria'] ?: null;
            }

            $empresa->save();

            $logoUrl = null;
            if ($empresa->logo) {
                $logoUrl = str_starts_with($empresa->logo, 'http')
                    ? $empresa->logo
                    : Storage::disk('public')->url($empresa->logo);
            }

            return response()->json([
                'message' => 'Configurações de marca salvas com sucesso!',
                'logo' => $empresa->logo,
                'logo_url' => $logoUrl,
                'cor_primaria' => $empresa->cor_primaria,
                'cor_secundaria' => $empresa->cor_secundaria,
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao salvar branding empresa: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao salvar configurações.'], 500);
        }
    }

    public function removeLogo(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'configuracoes.editar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $empresa = Empresa::findOrFail($empresaId);
        if ($empresa->logo) {
            if (Storage::disk('public')->exists($empresa->logo)) {
                Storage::disk('public')->delete($empresa->logo);
            }
            $empresa->logo = null;
            $empresa->save();
        }

        return response()->json(['message' => 'Logo removido']);
    }
}
