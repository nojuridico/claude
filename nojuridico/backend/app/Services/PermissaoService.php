<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserEmpresa;
use App\Models\Assinatura;

class PermissaoService
{
    /**
     * Modulos que fazem parte do produto base e nao sao vendidos a parte. Nao
     * passam pela checagem de plano — se passassem, seriam negados a todo mundo,
     * porque nenhum plano os lista (nem podem: `Plano::MODULOS_DISPONIVEIS` nao
     * os inclui).
     */
    private const MODULOS_BASICOS = ['grupos', 'usuarios', 'notificacoes', 'configuracoes'];

    /**
     * Habilidades cujo prefixo nao e o nome do modulo vendido.
     *
     * Faltar aqui e silencioso e caro: a habilidade e negada para todo nao-owner,
     * sem erro nenhum. Foi o que aconteceu com `obrigacoes.*` e `ai_config.*` —
     * o teste em CatalogoDeModulosTest existe para isso nao repetir.
     */
    private const MAPA_MODULO_PLANO = [
        'arquivos' => 'contratos',
        'modelos' => 'contratos',
        // Obrigacoes vivem dentro de documentos; o alerta diario ja decidia por
        // 'contratos' em EnviarDigestDiarioNotificacoes::notificacaoEstaNoPlano.
        'obrigacoes' => 'contratos',
        'ai_config' => 'ia',
        // Redundante por si so (prefixo = modulo), mas explicito de proposito:
        // o Societario e vendido a parte e a ausencia aqui e exatamente o tipo
        // de esquecimento que nega o modulo inteiro em silencio.
        'societario' => 'societario',
        // A notificacao extrajudicial e vendida dentro do GreenSign: o AR
        // digital e o canal e o laudo dele e a prova. Prefixo diferente do
        // modulo — exatamente o caso que esta constante existe para cobrir.
        'notificacoes_extrajudiciais' => 'greensign',
    ];

    /**
     * Vinculo ATIVO do usuario com a empresa, ou null.
     *
     * Trata `ativo` nulo como ativo: a coluna foi acrescentada depois da
     * tabela existir e linhas antigas podem nao ter valor. Producao hoje nao
     * tem nenhuma nula, mas fechar aqui trancaria usuario legitimo caso
     * apareca.
     */
    public static function vinculoAtivo(User $user, int $empresaId): ?UserEmpresa
    {
        return UserEmpresa::where('user_id', $user->id)
            ->where('empresa_id', $empresaId)
            ->where(function ($q) {
                $q->where('ativo', true)->orWhereNull('ativo');
            })
            ->first();
    }

    /**
     * O usuario pertence de fato a esta empresa?
     *
     * Usado pelo middleware de contexto. Ate aqui o `empresa_id` vinha do
     * cliente (header X-Empresa-Id) e varios controllers consultavam direto,
     * sem conferir vinculo — o que servia dado de uma empresa para usuario de
     * outra.
     */
    public static function pertenceAEmpresa(User $user, int $empresaId): bool
    {
        return self::vinculoAtivo($user, $empresaId) !== null;
    }

    /**
     * Checagem unica de autorizacao: pertence a empresa E (e owner OU tem a
     * habilidade). Substitui os 13 metodos privados `verificarPermissao`, que
     * tinham 5 corpos diferentes entre si.
     *
     * O owner curto-circuita antes de `temHabilidade`, preservando o
     * comportamento atual dos controllers — inclusive o fato de o owner nao
     * passar pela checagem de modulo do plano. Mudar isso e decisao de
     * negocio, nao de refatoracao, e esta fora do escopo desta fase.
     */
    public static function pode(User $user, int $empresaId, string $habilidade): bool
    {
        $vinculo = self::vinculoAtivo($user, $empresaId);

        if (!$vinculo) {
            return false;
        }

        if ($vinculo->is_owner) {
            return true;
        }

        return self::temHabilidade($user, $empresaId, $habilidade);
    }

    /**
     * Retorna as habilidades do usuário para uma empresa específica
     */
    public static function getHabilidades(User $user, int $empresaId): array
    {
        $userEmpresa = UserEmpresa::with('grupo.habilidades')
            ->where('user_id', $user->id)
            ->where('empresa_id', $empresaId)
            ->first();

        // Buscar módulos do plano ativo da empresa
        $modulosPlano = self::getModulosPlano($empresaId);

        if (!$userEmpresa) {
            return [
                'is_owner' => false,
                'grupo' => null,
                'habilidades' => [],
                'todas_permissoes' => false,
                'modulos_plano' => $modulosPlano,
            ];
        }

        // Owner tem todas as permissões
        if ($userEmpresa->is_owner) {
            return [
                'is_owner' => true,
                'grupo' => null,
                'habilidades' => ['*'],
                'todas_permissoes' => true,
                'modulos_plano' => $modulosPlano,
            ];
        }

        // Retorna habilidades do grupo
        if ($userEmpresa->grupo) {
            return [
                'is_owner' => false,
                'grupo' => [
                    'id' => $userEmpresa->grupo->id,
                    'nome' => $userEmpresa->grupo->nome,
                ],
                'habilidades' => $userEmpresa->grupo->habilidades->pluck('nome')->toArray(),
                'todas_permissoes' => false,
                'modulos_plano' => $modulosPlano,
            ];
        }

        return [
            'is_owner' => false,
            'grupo' => null,
            'habilidades' => [],
            'todas_permissoes' => false,
            'modulos_plano' => $modulosPlano,
        ];
    }

    /**
     * Busca os módulos do plano ativo da empresa
     */
    public static function getModulosPlano(int $empresaId): array
    {
        $assinatura = Assinatura::with('plano')
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderBy('data_fim', 'desc')
            ->first();

        if (!$assinatura || !$assinatura->plano) {
            return [];
        }

        return $assinatura->plano->modulos ?? [];
    }

    /**
     * Verifica se o plano ativo da empresa inclui um módulo opcional.
     * Lista vazia mantém retrocompatibilidade (libera tudo).
     */
    public static function planoTemModulo(int $empresaId, string $modulo): bool
    {
        $modulos = self::getModulosPlano($empresaId);

        if (empty($modulos)) {
            return true;
        }

        return in_array($modulo, $modulos, true);
    }

    /**
     * Converte o prefixo da habilidade para o nome usado no plano.
     */
    public static function getModuloPlanoDaHabilidade(string $habilidade): string
    {
        $modulo = explode('.', $habilidade)[0] ?? $habilidade;

        return self::MAPA_MODULO_PLANO[$modulo] ?? $modulo;
    }

    /**
     * Verifica se o plano ativo da empresa contempla o módulo da habilidade.
     * Lista vazia mantém retrocompatibilidade com empresas/planos antigos.
     */
    public static function planoPermiteHabilidade(int $empresaId, string $habilidade): bool
    {
        $modulo = explode('.', $habilidade)[0] ?? $habilidade;

        if (in_array($modulo, self::MODULOS_BASICOS, true)) {
            return true;
        }

        $modulosPlano = self::getModulosPlano($empresaId);

        if (empty($modulosPlano)) {
            return true;
        }

        return in_array(self::getModuloPlanoDaHabilidade($habilidade), $modulosPlano, true);
    }

    /**
     * Verifica se o usuário tem uma habilidade específica para uma empresa
     */
    public static function temHabilidade(User $user, int $empresaId, string $habilidade): bool
    {
        if (!self::planoPermiteHabilidade($empresaId, $habilidade)) {
            return false;
        }

        $dados = self::getHabilidades($user, $empresaId);

        // Owner tem todas as permissões
        if ($dados['is_owner'] || $dados['todas_permissoes']) {
            return true;
        }

        return in_array($habilidade, $dados['habilidades']);
    }

    /**
     * Verifica se o usuário tem QUALQUER uma das habilidades
     */
    public static function temAlgumaHabilidade(User $user, int $empresaId, array $habilidades): bool
    {
        $habilidades = array_values(array_filter(
            $habilidades,
            fn ($habilidade) => self::planoPermiteHabilidade($empresaId, $habilidade)
        ));

        if (empty($habilidades)) {
            return false;
        }

        $dados = self::getHabilidades($user, $empresaId);

        if ($dados['is_owner'] || $dados['todas_permissoes']) {
            return true;
        }

        return !empty(array_intersect($habilidades, $dados['habilidades']));
    }

    /**
     * Verifica se o usuário tem TODAS as habilidades
     */
    public static function temTodasHabilidades(User $user, int $empresaId, array $habilidades): bool
    {
        foreach ($habilidades as $habilidade) {
            if (!self::planoPermiteHabilidade($empresaId, $habilidade)) {
                return false;
            }
        }

        $dados = self::getHabilidades($user, $empresaId);

        if ($dados['is_owner'] || $dados['todas_permissoes']) {
            return true;
        }

        return empty(array_diff($habilidades, $dados['habilidades']));
    }
}
