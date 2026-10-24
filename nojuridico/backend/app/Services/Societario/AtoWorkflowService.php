<?php

namespace App\Services\Societario;

use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use App\Models\User;
use RuntimeException;

/**
 * O workflow do ato societario -- quem decide se o ato pode mudar de estado.
 *
 * Duas regras dao forma a tudo:
 *
 * 1. **So o vizinho.** A transicao anda UM passo na ordem de
 *    `AtoSocietario::STATUS_FLUXO` (para frente) ou volta UM passo (para
 *    tras). Pular estados esconderia trabalho que nao foi feito -- um ato
 *    "registrado" que nunca passou por assinatura e uma mentira no historico.
 * 2. **`concluido` nao se alcanca por aqui.** Concluir e o efeito de VALIDAR o
 *    registro (secao 15 da spec, tarefa 5): e a validacao que aplica as
 *    alteracoes, cria a versao e so entao conclui. Deixar a transicao concluir
 *    produziria ato concluido sem versao resultante.
 *
 * Toda mudanca de estado grava um `AtoEvento` -- a trilha e append-only e e o
 * unico lugar onde "quem fez o que, e quando" fica registrado.
 *
 * Os erros saem como `RuntimeException` cuja MENSAGEM e o codigo, no padrao do
 * `QuadroService`; o controller traduz para 422. Codigos:
 *
 * | codigo | quando |
 * |---|---|
 * | `transicao_invalida` | destino nao e o vizinho na ordem |
 * | `transicao_concluido` | destino e `concluido` (so a validacao conclui) |
 * | `transicao_cancelado` | destino e `cancelado` (use `cancelar`) |
 * | `ato_encerrado` | o ato ja esta `concluido` ou `cancelado` |
 * | `data_registro_ausente` | `registrado` sem `data_registro` |
 * | `documento_registrado_ausente` | `registrado` sem documento de papel `registrado` |
 * | `ato_concluido` | cancelar um ato ja concluido |
 * | `ato_cancelado` | cancelar um ato ja cancelado |
 * | `motivo_obrigatorio` | cancelar sem motivo util |
 */
class AtoWorkflowService
{
    /** Motivo de cancelamento util: "erro" nao explica nada a quem ler daqui a um ano. */
    public const MOTIVO_MINIMO = 5;

    /**
     * Move o ato para o estado `$para`, se ele for o vizinho imediato.
     *
     * @throws RuntimeException com o codigo na mensagem (ver a tabela na classe)
     */
    public static function transicionar(
        AtoSocietario $ato,
        string $para,
        ?User $usuario = null,
        ?string $motivo = null
    ): AtoSocietario {
        $de = (string) $ato->status;

        // Ato concluido ou cancelado e ponto final: a historia dele acabou.
        if ($ato->estaConcluido() || $ato->estaCancelado()) {
            throw new RuntimeException('ato_encerrado');
        }

        if ($para === AtoSocietario::STATUS_CONCLUIDO) {
            throw new RuntimeException('transicao_concluido');
        }

        if ($para === AtoSocietario::STATUS_CANCELADO) {
            throw new RuntimeException('transicao_cancelado');
        }

        if (!self::ehVizinho($de, $para)) {
            throw new RuntimeException('transicao_invalida');
        }

        self::conferirGuardas($ato, $para);

        $ato->status = $para;
        $ato->save();

        $ato->registrarEvento(
            AtoEvento::EVENTO_TRANSICAO,
            $usuario,
            $de,
            $para,
            "Status alterado de \"{$de}\" para \"{$para}\".",
            $motivo ? ['motivo' => $motivo] : null,
        );

        return $ato;
    }

    /**
     * Cancela o ato com motivo obrigatorio.
     *
     * Cancelar e alcancavel de QUALQUER estado do fluxo -- menos de
     * `concluido`: ato concluido ja produziu versao e mexeu no quadro
     * societario; desfazer isso e um ato novo, nao um cancelamento.
     *
     * @throws RuntimeException com o codigo na mensagem
     */
    public static function cancelar(AtoSocietario $ato, ?User $usuario, string $motivo): AtoSocietario
    {
        if ($ato->estaConcluido()) {
            throw new RuntimeException('ato_concluido');
        }

        if ($ato->estaCancelado()) {
            throw new RuntimeException('ato_cancelado');
        }

        $motivo = trim($motivo);
        if (mb_strlen($motivo) < self::MOTIVO_MINIMO) {
            throw new RuntimeException('motivo_obrigatorio');
        }

        $de = (string) $ato->status;

        $ato->forceFill([
            'status' => AtoSocietario::STATUS_CANCELADO,
            'cancelado_em' => now(),
            'cancelado_por' => $usuario?->id,
            'motivo_cancelamento' => $motivo,
        ])->save();

        $ato->registrarEvento(
            AtoEvento::EVENTO_CANCELADO,
            $usuario,
            $de,
            AtoSocietario::STATUS_CANCELADO,
            'Ato cancelado.',
            ['motivo' => $motivo],
        );

        return $ato;
    }

    /**
     * O proximo estado da linha, ou null no fim dela.
     *
     * `concluido` nunca aparece como proximo: quem o alcanca e a validacao, e a
     * tela precisa oferecer "Validar registro", nao "Avancar".
     */
    public static function proximoStatus(AtoSocietario $ato): ?string
    {
        if ($ato->estaConcluido() || $ato->estaCancelado()) {
            return null;
        }

        $indice = array_search($ato->status, AtoSocietario::STATUS_FLUXO, true);
        if ($indice === false) {
            return null;
        }

        $proximo = AtoSocietario::STATUS_FLUXO[$indice + 1] ?? null;

        return $proximo === AtoSocietario::STATUS_CONCLUIDO ? null : $proximo;
    }

    /** O estado anterior da linha, ou null no comeco dela. */
    public static function statusAnterior(AtoSocietario $ato): ?string
    {
        if ($ato->estaConcluido() || $ato->estaCancelado()) {
            return null;
        }

        $indice = array_search($ato->status, AtoSocietario::STATUS_FLUXO, true);
        if ($indice === false || $indice === 0) {
            return null;
        }

        return AtoSocietario::STATUS_FLUXO[$indice - 1];
    }

    /** `$para` e o passo imediatamente seguinte ou o imediatamente anterior a `$de`? */
    private static function ehVizinho(string $de, string $para): bool
    {
        $atual = array_search($de, AtoSocietario::STATUS_FLUXO, true);
        $destino = array_search($para, AtoSocietario::STATUS_FLUXO, true);

        if ($atual === false || $destino === false) {
            return false;
        }

        return abs($destino - $atual) === 1;
    }

    /**
     * Guardas de entrada de cada estado.
     *
     * `registrado` e o unico com guarda nesta fatia, e ela e dura: o ato so se
     * diz registrado com a DATA do registro e o DOCUMENTO que o prova. E esse
     * par que a validacao (T5) usa para datar as mudancas no quadro.
     */
    private static function conferirGuardas(AtoSocietario $ato, string $para): void
    {
        if ($para !== AtoSocietario::STATUS_REGISTRADO) {
            return;
        }

        if (!$ato->data_registro) {
            throw new RuntimeException('data_registro_ausente');
        }

        $temDocumento = $ato->documentos()
            ->doPapel(AtoDocumento::PAPEL_REGISTRADO)
            ->exists();

        if (!$temDocumento) {
            throw new RuntimeException('documento_registrado_ausente');
        }
    }
}
