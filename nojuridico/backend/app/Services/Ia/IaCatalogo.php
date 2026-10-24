<?php

namespace App\Services\Ia;

use App\Models\ConfiguracaoSaas;
use App\Models\IaConsumo;

/**
 * Leitura central do catalogo de creditos de IA (custo por acao + pacotes
 * avulsos): aplica, por cima dos defaults de config/ia.php, o override que o
 * Admin grava em `configuracoes_saas.ia_catalogo` (ver R6). Todo consumidor
 * real do preco (IaCreditoService, PacoteCreditoService, o controller de
 * compra da empresa) le por aqui — nunca direto de `config('ia.*')` — senao
 * o Admin edita o preco e metade do sistema continua cobrando o antigo.
 *
 * O override e sempre recalculado do zero a cada `salvar()`: guarda so o que
 * DIFERE do default (ausente aqui = usa o default de config/ia.php). Uma
 * acao nova adicionada em config/ia.php aparece sozinha, sem precisar de
 * migracao nem de tocar no override existente. Pacotes sao a excecao: o
 * Admin pode adicionar/remover pacote, entao um pacote default removido
 * precisa de uma marca explicita (`pacotes_removidos`) — senao "ausente no
 * override" seria indistinguivel de "nunca editado".
 */
class IaCatalogo
{
    /** Chave do binding no container que memoiza o override por request. */
    private const CACHE_KEY = 'ia_catalogo.override.cache';

    public static function credito(string $acao): int
    {
        $override = self::override()['creditos_por_acao'] ?? [];

        if (array_key_exists($acao, $override)) {
            return (int) $override[$acao];
        }

        $default = config("ia.creditos_por_acao.{$acao}");

        return $default !== null ? (int) $default : self::creditoPadrao();
    }

    public static function creditoPadrao(): int
    {
        $override = self::override();

        $valor = array_key_exists('credito_padrao', $override)
            ? (int) $override['credito_padrao']
            : (int) config('ia.credito_padrao', 1);

        // Piso de seguranca: este e o custo cobrado de QUALQUER acao sem
        // entrada em creditos_por_acao (nome errado, acao nova ainda sem
        // entrada em config/ia.php — ver credito() acima). Zero ou negativo
        // aqui significa uso ilimitado e gratuito dessa acao. O controller ja
        // valida min:1 no PUT; este clamp e defesa em profundidade pro
        // dinheiro nao depender so da validacao de um unico ponto de entrada.
        return max(1, $valor);
    }

    /** @return array<string,int> acao => creditos, na ordem de config/ia.php. */
    public static function acoes(): array
    {
        $override = self::override()['creditos_por_acao'] ?? [];

        $resultado = [];
        foreach (config('ia.creditos_por_acao', []) as $acao => $default) {
            $resultado[$acao] = array_key_exists($acao, $override) ? (int) $override[$acao] : (int) $default;
        }

        return $resultado;
    }

    /** @return array<string,array{nome:string,creditos:int,preco_centavos:int}> */
    public static function pacotes(): array
    {
        $override = self::override();
        $removidos = $override['pacotes_removidos'] ?? [];
        $overridePacotes = $override['pacotes'] ?? [];

        $resultado = [];
        foreach (config('ia.pacotes', []) as $chave => $pacote) {
            if (in_array($chave, $removidos, true)) {
                continue;
            }
            $resultado[$chave] = $overridePacotes[$chave] ?? $pacote;
        }

        foreach ($overridePacotes as $chave => $pacote) {
            if (!array_key_exists($chave, $resultado)) {
                $resultado[$chave] = $pacote;
            }
        }

        return $resultado;
    }

    public static function pacote(string $chave): ?array
    {
        return self::pacotes()[$chave] ?? null;
    }

    /**
     * Interruptor da venda de pacote avulso -- so config/env (ver
     * comentario em config/ia.php), nao passa pelo override do Admin em
     * `configuracoes_saas`: e um kill switch operacional de deploy, nao uma
     * decisao de preco.
     */
    public static function vendaDePacoteAtiva(): bool
    {
        return (bool) config('ia.venda_pacote_ativa', false);
    }

    /**
     * Estado para a tela Admin: defaults + override mesclados, com uma flag
     * `personalizado` por linha indicando se aquele valor foi alterado do
     * default de config/ia.php (o front usa isso pra marcar visualmente e
     * oferecer "restaurar padrao").
     */
    public static function estadoAdmin(): array
    {
        $override = self::override();
        $overrideAcoes = $override['creditos_por_acao'] ?? [];
        $overridePacotes = $override['pacotes'] ?? [];
        $defaultsPacotes = config('ia.pacotes', []);

        $acoes = [];
        foreach (config('ia.creditos_por_acao', []) as $acao => $default) {
            $acoes[] = [
                'acao' => $acao,
                'creditos' => self::credito($acao),
                'padrao' => (int) $default,
                'personalizado' => array_key_exists($acao, $overrideAcoes),
            ];
        }

        $pacotes = [];
        foreach (self::pacotes() as $chave => $pacote) {
            $pacotes[] = array_merge($pacote, [
                'chave' => $chave,
                'personalizado' => array_key_exists($chave, $overridePacotes) || !array_key_exists($chave, $defaultsPacotes),
            ]);
        }

        return [
            'credito_padrao' => self::creditoPadrao(),
            'credito_padrao_default' => (int) config('ia.credito_padrao', 1),
            'credito_padrao_personalizado' => array_key_exists('credito_padrao', $override),
            'acoes' => $acoes,
            'pacotes' => $pacotes,
        ];
    }

    /**
     * Grava o override a partir do estado final desejado (o mesmo formato de
     * `estadoAdmin()`, ja validado pelo controller): recusa remover um pacote
     * com compra nos ultimos 90 dias — a unica regra de negocio que este
     * metodo aplica, o resto e so diff contra o default.
     *
     * @param array<string,int> $acoesInput acao => creditos (chaves conhecidas de config/ia.php)
     * @param array<string,array{nome:string,creditos:int,preco_centavos:int}> $pacotesInput chave => pacote (estado final desejado)
     *
     * @throws PacoteEmUsoException
     */
    public static function salvar(array $acoesInput, int $creditoPadraoInput, array $pacotesInput): array
    {
        $ativosAntes = array_keys(self::pacotes());
        foreach (array_diff($ativosAntes, array_keys($pacotesInput)) as $chaveRemovida) {
            if (self::temCompraRecente($chaveRemovida)) {
                throw new PacoteEmUsoException($chaveRemovida);
            }
        }

        $override = [];

        $defaultsAcoes = config('ia.creditos_por_acao', []);
        $overrideAcoes = [];
        foreach ($defaultsAcoes as $acao => $default) {
            if (array_key_exists($acao, $acoesInput) && (int) $acoesInput[$acao] !== (int) $default) {
                $overrideAcoes[$acao] = (int) $acoesInput[$acao];
            }
        }
        if ($overrideAcoes) {
            $override['creditos_por_acao'] = $overrideAcoes;
        }

        $defaultCreditoPadrao = (int) config('ia.credito_padrao', 1);
        if ((int) $creditoPadraoInput !== $defaultCreditoPadrao) {
            $override['credito_padrao'] = (int) $creditoPadraoInput;
        }

        $defaultsPacotes = config('ia.pacotes', []);
        $overridePacotes = [];
        $removidos = [];

        foreach ($defaultsPacotes as $chave => $default) {
            if (!array_key_exists($chave, $pacotesInput)) {
                $removidos[] = $chave;
                continue;
            }
            if (self::pacoteDiferente($pacotesInput[$chave], $default)) {
                $overridePacotes[$chave] = self::normalizarPacote($pacotesInput[$chave]);
            }
        }
        foreach ($pacotesInput as $chave => $pacote) {
            if (!array_key_exists($chave, $defaultsPacotes)) {
                $overridePacotes[$chave] = self::normalizarPacote($pacote);
            }
        }

        if ($overridePacotes) {
            $override['pacotes'] = $overridePacotes;
        }
        if ($removidos) {
            $override['pacotes_removidos'] = $removidos;
        }

        $config = ConfiguracaoSaas::getConfig();
        $config->ia_catalogo = $override;
        $config->save();

        // Atualiza o cache do request com o valor recem-gravado, em vez de so
        // invalida-lo: uma releitura logo em seguida (estadoAdmin() abaixo, ou
        // um GET simulado no mesmo teste) tem que enxergar o override novo,
        // nao o que estava em cache antes deste save.
        app()->instance(self::CACHE_KEY, $override);

        return self::estadoAdmin();
    }

    private static function pacoteDiferente(array $a, array $b): bool
    {
        return (string) $a['nome'] !== (string) $b['nome']
            || (int) $a['creditos'] !== (int) $b['creditos']
            || (int) $a['preco_centavos'] !== (int) $b['preco_centavos'];
    }

    private static function normalizarPacote(array $pacote): array
    {
        return [
            'nome' => (string) $pacote['nome'],
            'creditos' => (int) $pacote['creditos'],
            'preco_centavos' => (int) $pacote['preco_centavos'],
        ];
    }

    private static function temCompraRecente(string $chave): bool
    {
        return IaConsumo::where('pacote_chave', $chave)
            ->where('origem_credito', 'compra')
            ->where('created_at', '>=', now()->subDays(90))
            ->exists();
    }

    /**
     * Memoizado por request (binding no container, nao propriedade estatica
     * "crua"): evita 1 query por chamada (`estadoAdmin()` sozinho fazia
     * 10+ para montar a tela Admin) e ainda assim comeca vazio a cada
     * request/teste de verdade, porque o container e recriado a cada um —
     * ao contrario de uma property `static` de classe, que vazaria entre
     * casos de teste no mesmo processo do PHPUnit.
     */
    private static function override(): array
    {
        if (!app()->bound(self::CACHE_KEY)) {
            $bruto = ConfiguracaoSaas::getConfig()->ia_catalogo;
            app()->instance(self::CACHE_KEY, is_array($bruto) ? $bruto : []);
        }

        return app(self::CACHE_KEY);
    }
}
