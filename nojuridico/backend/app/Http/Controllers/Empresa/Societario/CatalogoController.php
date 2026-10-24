<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O catálogo de documentos societários por API (§16.2, C5).
 *
 * `config/societario_documentos.php` nasceu para ser a fonte única -- editável
 * sem deploy -- que C1 e C4 consomem no backend. Sem rota, o front duplicou
 * as entradas à mão (ver `CATALOGO_ALTERACAO_IA` em `societarioApi.ts`), e um
 * catálogo em dois lugares diverge em silêncio: uma mudança aditiva no config
 * (campo novo, rótulo, tipo novo) não quebra nada e não avisa nada -- a tela
 * só fica incompleta sem ninguém perceber.
 *
 * Devolve só o que a tela precisa para montar o seletor e os campos de
 * deliberação: chave, rótulo, tipo de ato e `campos_deliberacao`. O
 * `prompt_base` fica de fora de propósito -- é a instrução interna que vai
 * para o modelo na geração, não conteúdo de tela.
 */
class CatalogoController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /** GET societario/catalogo-documentos */
    public function documentos(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $catalogo = collect(config('societario_documentos', []))
            ->map(fn (array $entrada, string $chave) => [
                'chave' => $chave,
                'rotulo' => $entrada['rotulo'] ?? $chave,
                'tipo_ato' => $entrada['tipo_ato'] ?? null,
                'campos_deliberacao' => $entrada['campos_deliberacao'] ?? [],
            ])
            ->values();

        return response()->json(['catalogo' => $catalogo]);
    }
}
