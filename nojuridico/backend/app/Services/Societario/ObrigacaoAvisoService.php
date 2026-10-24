<?php

namespace App\Services\Societario;

use App\Models\Notificacao;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\User;
use App\Services\AvisoService;
use Illuminate\Support\Collection;

/**
 * Quem e avisado sobre uma obrigacao societaria, e como o aviso vira linha em
 * `notificacoes` (o sino; o e-mail sai depois, no digest diario).
 *
 * Diferente dos alertas de certidao/procuracao/obrigacao contratual, que criam
 * UMA notificacao por empresa, aqui o aviso e ENDERECADO: a obrigacao tem
 * responsavel, e "a assembleia da Alfa vence em 5 dias" e recado dele, nao
 * mural da empresa. Por isso cada destinatario ganha a sua linha, com
 * `user_id` preenchido, e o dedupe e por
 * `(obrigacao_societaria_id, user_id, dias_antes_vencimento)`.
 */
class ObrigacaoAvisoService
{
    /** O tipo que o sino e o digest usam para reconhecer estes avisos. */
    public const TIPO = 'societario_obrigacao';

    /**
     * O limiar da obrigacao JA VENCIDA. Um so, e nao "-3, -7, -15": passado o
     * vencimento a informacao nova acabou -- repetir todo dia so treinaria o
     * usuario a ignorar o sino.
     */
    public const DIAS_VENCIDA = -1;

    /**
     * O responsavel, se houver; senao quem pode mexer no societario da empresa
     * (`societario.editar`, com o owner entrando por cima da habilidade).
     *
     * A lista sai ja filtrada por quem de fato recebe avisos: vinculo ativo,
     * `notificacoes_ativas` ligado, habilidade `notificacoes.receber` e conta
     * nao anonimizada -- o mesmo crivo do digest diario.
     *
     * Responsavel que perdeu o vinculo (ou desligou os avisos) NAO cai de volta
     * na lista dos editores: a obrigacao tem dono, e "ninguem foi avisado" e um
     * problema visivel na tela; "todo mundo foi avisado" e ruido silencioso.
     *
     * @return Collection<int, User>
     */
    public static function destinatarios(ObrigacaoSocietaria $obrigacao): Collection
    {
        $empresaId = (int) $obrigacao->empresa_id;

        $candidatos = $obrigacao->responsavel_id
            ? collect(array_filter([$obrigacao->responsavel]))
            : self::podemEditarOSocietario($empresaId);

        return $candidatos
            ->filter(fn (User $user) => self::recebeAvisos($user, $empresaId))
            ->unique('id')
            ->values();
    }

    /**
     * Cria o aviso para cada destinatario que ainda nao o tem e devolve
     * quantos foram criados.
     *
     * Idempotente por construcao: rodar o comando duas vezes no mesmo dia (cron
     * duplicado, reprocessamento) nao gera a segunda notificacao. O par
     * `(obrigacao, usuario, dias)` e a chave.
     */
    public static function avisar(
        ObrigacaoSocietaria $obrigacao,
        int $diasAntes,
        string $titulo,
        string $mensagem
    ): int {
        $criados = 0;

        foreach (self::destinatarios($obrigacao) as $usuario) {
            if (self::jaAvisado($obrigacao, (int) $usuario->id, $diasAntes)) {
                continue;
            }

            Notificacao::create([
                'empresa_id' => $obrigacao->empresa_id,
                'user_id' => $usuario->id,
                'obrigacao_societaria_id' => $obrigacao->id,
                'dias_antes_vencimento' => $diasAntes,
                'admin' => false,
                'tipo' => self::TIPO,
                'titulo' => mb_substr($titulo, 0, 255),
                'mensagem' => $mensagem,
                'lida' => false,
            ]);

            $criados++;
        }

        return $criados;
    }

    /** O dedupe, exposto para o comando poder pular a obrigacao mais cedo. */
    public static function jaAvisado(ObrigacaoSocietaria $obrigacao, int $userId, int $diasAntes): bool
    {
        return Notificacao::where('obrigacao_societaria_id', $obrigacao->id)
            ->where('user_id', $userId)
            ->where('dias_antes_vencimento', $diasAntes)
            ->exists();
    }

    // ------------------------------------------------------------- internos

    /**
     * Usuarios com vinculo ativo na empresa que podem editar o societario.
     *
     * `PermissaoService::pode()` ja resolve o owner por cima da habilidade --
     * e por isso que "editores + owners" e uma chamada so e nao duas listas
     * costuradas.
     *
     * Publico porque e a MESMA pergunta que a tela faz ao montar o seletor de
     * responsavel (`GET societario/responsaveis`): quem pode ser dono de uma
     * obrigacao e exatamente quem seria avisado se ela nao tivesse dono. Duas
     * listas costuradas separadamente envelheceriam diferente.
     *
     * Conta anonimizada (LGPD) e conta desativada ficam de fora: nenhuma das
     * duas representa alguem a quem cobrar um prazo.
     *
     * @return Collection<int, User>
     */
    public static function podemEditarOSocietario(int $empresaId): Collection
    {
        return AvisoService::equipeQuePode($empresaId, 'societario.editar');
    }

    /**
     * O mesmo crivo do digest diario, agora morando num lugar so:
     * `AvisoService::recebeAvisos`.
     */
    private static function recebeAvisos(User $usuario, int $empresaId): bool
    {
        return AvisoService::recebeAvisos($usuario, $empresaId);
    }
}
