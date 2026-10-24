<?php

namespace App\Services;

use App\Models\Pasta;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Regra de acesso a pasta sigilosa.
 *
 * Sigilo vale para baixo, sem excecao para cima: subpasta de sigilosa e
 * sigilosa, e uma subpasta pode ACRESCENTAR pessoas, nunca liberar quem o
 * ancestral bloqueou. Regra que cabe na cabeca e nao cria buraco por
 * configuracao distraida.
 *
 * Quem criou a pasta nao ganha acesso automatico — se ganhasse, bastaria criar
 * a pasta para furar o sigilo. O owner da empresa e o unico curinga.
 */
class PastaAcessoService
{
    /** Cache por requisicao: a arvore de pastas e lida uma vez por empresa. */
    private static array $arvoreCache = [];
    private static array $acessoCache = [];

    public static function limparCache(): void
    {
        self::$arvoreCache = [];
        self::$acessoCache = [];
    }

    public static function podeAcessar(User $user, Pasta $pasta): bool
    {
        return !in_array(
            $pasta->id,
            self::pastasBloqueadasPara($user, (int) $pasta->empresa_id),
            true
        );
    }

    /**
     * Ids de pasta da empresa que este usuario NAO pode ver. E a lista que o
     * global scope usa para filtrar documentos e pastas.
     *
     * @return array<int>
     */
    /**
     * Mesma decisão de `podeAcessar`, a partir do id da pasta.
     *
     * Existe para quem só tem o id em mãos — tipicamente `documentos.pasta_id`
     * — e não pode carregar o model sem esbarrar no próprio scope de sigilo.
     * Documento fora de pasta é acessível.
     */
    public static function podeAcessarPastaId(User $user, int $empresaId, ?int $pastaId): bool
    {
        if ($pastaId === null) {
            return true;
        }

        return !in_array($pastaId, self::pastasBloqueadasPara($user, $empresaId), true);
    }

    public static function pastasBloqueadasPara(User $user, int $empresaId): array
    {
        $chave = $user->id . ':' . $empresaId;

        if (array_key_exists($chave, self::$acessoCache)) {
            return self::$acessoCache[$chave];
        }

        $vinculo = PermissaoService::vinculoAtivo($user, $empresaId);

        // Sem vinculo, o middleware de contexto ja barrou antes; aqui devolver
        // lista vazia seria abrir tudo, entao bloqueia toda pasta sigilosa.
        if ($vinculo && $vinculo->is_owner) {
            return self::$acessoCache[$chave] = [];
        }

        $arvore = self::arvore($empresaId);

        if ($arvore === []) {
            return self::$acessoCache[$chave] = [];
        }

        $liberadas = self::pastasLiberadasPara($user, $vinculo?->grupo_id, array_keys($arvore));

        $bloqueadas = [];
        foreach ($arvore as $id => $dados) {
            if (!self::acessivel($id, $arvore, $liberadas, $vinculo !== null)) {
                $bloqueadas[] = $id;
            }
        }

        return self::$acessoCache[$chave] = $bloqueadas;
    }

    /**
     * Sobe pelos ancestrais. Uma pasta e acessivel quando NENHUM ancestral
     * sigiloso (nem ela propria) esta fora da lista de liberacoes.
     */
    private static function acessivel(int $pastaId, array $arvore, array $liberadas, bool $temVinculo): bool
    {
        if (!$temVinculo) {
            return false;
        }

        $atual = $pastaId;
        $visitados = [];

        while ($atual !== null && isset($arvore[$atual])) {
            if (isset($visitados[$atual])) {
                break; // ciclo em pasta_pai_id: para em vez de girar para sempre
            }
            $visitados[$atual] = true;

            if ($arvore[$atual]['sigilosa'] && !in_array($atual, $liberadas, true)) {
                return false;
            }

            $atual = $arvore[$atual]['pai'];
        }

        return true;
    }

    /** @return array<int, array{pai: ?int, sigilosa: bool}> */
    private static function arvore(int $empresaId): array
    {
        if (isset(self::$arvoreCache[$empresaId])) {
            return self::$arvoreCache[$empresaId];
        }

        $linhas = DB::table('pastas')
            ->where('empresa_id', $empresaId)
            ->get(['id', 'pasta_pai_id', 'sigilosa']);

        $arvore = [];
        foreach ($linhas as $linha) {
            $arvore[(int) $linha->id] = [
                'pai' => $linha->pasta_pai_id !== null ? (int) $linha->pasta_pai_id : null,
                'sigilosa' => (bool) $linha->sigilosa,
            ];
        }

        return self::$arvoreCache[$empresaId] = $arvore;
    }

    /** @return array<int> */
    private static function pastasLiberadasPara(User $user, ?int $grupoId, array $pastaIds): array
    {
        if ($pastaIds === []) {
            return [];
        }

        return DB::table('pasta_acessos')
            ->whereIn('pasta_id', $pastaIds)
            ->where(function ($q) use ($user, $grupoId) {
                $q->where('user_id', $user->id);
                if ($grupoId) {
                    $q->orWhere('grupo_id', $grupoId);
                }
            })
            ->pluck('pasta_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
