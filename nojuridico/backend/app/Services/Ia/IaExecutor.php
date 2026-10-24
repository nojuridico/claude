<?php

namespace App\Services\Ia;

use App\Exceptions\CreditosIaEsgotadosException;
use App\Models\Empresa;
use App\Models\User;
use App\Services\AiService;
use App\Services\PermissaoService;
use Illuminate\Support\Facades\Log;

/**
 * Ponto unico por onde toda chamada de IA passa.
 *
 * Existe para que a medicao nao dependa de cada controller lembrar de
 * registrar. Uso de IA fora daqui nao entra no ledger, e a NoJuridico paga o
 * provedor sem debitar ninguem — por isso ha um teste que varre os controllers.
 *
 * A verificacao de saldo acontece aqui, antes de instanciar o AiService: uma
 * acao recusada por falta de credito nao pode gastar com o provedor. Admin
 * (empresaId null) nao e verificado nem bloqueado — uso interno, nao vendido.
 *
 * Modelo hibrido (Fatia C, T0): a empresa que usa a PROPRIA chave paga a
 * OpenAI direto, entao nao ha cota a checar nem credito a debitar — mas a
 * medicao continua, com `creditos = 0` e origem `propria`. O cliente precisa
 * ver uso e custo mesmo pagando por fora, e sem a linha no extrato nao ha
 * como responder "quanto minha equipe usou de IA no mes".
 *
 * O que a chave propria NAO dispensa e o direito ao modulo: plano SEM `ia` em
 * `planos.modulos` barra as duas origens. Pagar a propria OpenAI muda quem
 * paga a conta do provedor, nao o que foi contratado. Direito ao modulo e cota
 * sao colunas diferentes e perguntas diferentes — ver `executar()`.
 */
class IaExecutor
{
    /**
     * @param  callable(AiService): RespostaIA  $chamada
     */
    public static function executar(?int $empresaId, ?User $usuario, string $acao, callable $chamada): RespostaIA
    {
        $detalhado = null;
        $custo = null;

        // So quem esta no plano de creditos da NoJuridico e barrado e debitado.
        $cobraCredito = $empresaId !== null
            && Empresa::iaOrigemDe($empresaId) === Empresa::IA_PLATAFORMA;

        if ($empresaId !== null) {
            $custo = IaCreditoService::custoDaAcao($acao);

            // TRES coisas diferentes, de proposito separadas.
            //
            // 1) DIREITO AO MODULO — `planos.modulos` contem `ia`. E o mesmo
            //    mecanismo que o resto do sistema usa para dizer se a empresa
            //    contratou um modulo (`PermissaoService::getModulosPlano`,
            //    `MAPA_MODULO_PLANO` com `'ai_config' => 'ia'`), e vale para
            //    TODA empresa: pagar a propria OpenAI muda quem paga a conta do
            //    provedor, nao o que foi contratado.
            //
            //    NAO confundir com `creditos_ia_mensais IS NULL`, que e "cota
            //    nao configurada" e nao "plano sem IA". As seis empresas de
            //    chave propria em producao tem o modulo `ia` no plano E a
            //    coluna de creditos nula — barrar por ela desligaria a IA
            //    justamente de quem esta fatia veio proteger.
            if (!PermissaoService::planoTemModulo($empresaId, 'ia')) {
                throw new CreditosIaEsgotadosException(0, $custo, null, planoSemIa: true);
            }

            // 2) e 3) COTA e SALDO: so para a origem `plataforma`. Com chave
            //    propria nao ha credito nosso a consumir, entao nao ha o que
            //    barrar — e so isso e o que a spec do modelo hibrido autoriza
            //    ("sem bloqueio por cota").
            //
            //    Acao de CUSTO ZERO (ex.: `ocr_documento` -- custo da
            //    plataforma, nao do cliente, ver config/ia.php) tambem pula
            //    as duas checagens: nao ha saldo a proteger nem cota a
            //    exigir quando nada vai ser debitado. Sem este desvio, uma
            //    empresa com `creditos_ia_mensais` nulo (plano sem cota
            //    configurada) ou com saldo zerado ficaria sem OCR de
            //    ingestao por falta de credito que a acao nem cobra --
            //    exatamente o bloqueio que a acao de 0 credito existe para
            //    evitar.
            if ($cobraCredito && $custo > 0) {
                // Cota nula na plataforma continua sendo recusa, com a mesma
                // mensagem de sempre: e o comportamento anterior a esta fatia,
                // preservado tal e qual — sem cota configurada nao ha de onde
                // debitar o que a NoJuridico vai pagar ao provedor.
                if (IaCreditoService::cotaDoPlano($empresaId) === null) {
                    throw new CreditosIaEsgotadosException(0, $custo, null, planoSemIa: true);
                }

                $detalhado = IaCreditoService::saldoDetalhado($empresaId);
                $saldo = $detalhado['cota'] + $detalhado['comprado'];

                if ($saldo < $custo) {
                    throw new CreditosIaEsgotadosException(
                        $saldo,
                        $custo,
                        IaCreditoService::cicloAtual($empresaId)->copy()->addMonth()->toDateString(),
                    );
                }
            } elseif ($cobraCredito) {
                // `$custo === 0`: nenhum saldo real é consultado, mas o
                // `match` de origem mais abaixo precisa de `$detalhado`
                // preenchido para decidir 'cota' (0 >= 0) sem esbarrar em
                // índice inexistente — o débito de fato é sempre zero para
                // `creditos = 0` (ver `IaCreditoService::registrar`), então
                // qual das duas contas "recebe" o zero não importa.
                $detalhado = ['cota' => 0, 'comprado' => 0];
            }
        }

        // `paraAcao` so informa QUAL acao e esta -- e o que deixa o teto de
        // tokens da resposta ser o da acao (`config/ia.php`,
        // `max_tokens_por_acao`) em vez do valor unico da config, que e curto
        // demais para redigir um contrato e alto demais para classificar.
        // Aqui, no funil unico, porque nenhum chamador precisa lembrar disso.
        $servico = AiService::paraEmpresa($empresaId)->paraAcao($acao);

        // O registro vem depois da resposta: chamada que falhou lanca excecao
        // aqui e nao chega a debitar nada.
        $resposta = $chamada($servico);

        if ($empresaId !== null) {
            // O registro e telemetria de cobranca, nao faz parte do contrato
            // com o usuario: se o INSERT falhar (banco fora, deadlock, disco),
            // a resposta que a NoJuridico ja pagou ao provedor nao pode ser
            // descartada por causa disso. Fica logado para reconciliar a mao;
            // sem retry aqui — o usuario esta esperando a resposta.
            try {
                // Debita primeiro da cota, depois do comprado: com saldo de
                // cota suficiente para o custo, a origem e 'cota'; senao, o
                // custo inteiro sai do comprado (nao fraciona entre as duas).
                // Com chave propria nao ha debito: origem 'propria', que
                // `registrar` grava com creditos zero.
                $origem = match (true) {
                    !$cobraCredito => 'propria',
                    $detalhado['cota'] >= $custo => 'cota',
                    default => 'compra',
                };
                // `registrar()` devolve a linha criada; guardamos o id na
                // propria resposta (o unico campo mutavel de `RespostaIA`) em
                // vez de descarta-lo -- e o que deixa quem chamou amarrar
                // outra linha a este consumo exato sem reconsultar
                // `ia_consumos` por empresa+acao+"o mais novo", que quebra sob
                // duas chamadas concorrentes da mesma empresa e acao.
                $resposta->consumoId = IaCreditoService::registrar(
                    $empresaId, $usuario?->id, $acao, $resposta, $origem
                )->id;
            } catch (\Throwable $e) {
                Log::error('IA: consumo nao registrado', [
                    'empresa_id' => $empresaId,
                    'user_id' => $usuario?->id,
                    'acao' => $acao,
                    'tokens_entrada' => $resposta->tokensEntrada,
                    'tokens_saida' => $resposta->tokensSaida,
                    'modelo' => $resposta->modelo,
                    'erro' => $e->getMessage(),
                ]);
            }
        }

        return $resposta;
    }
}
