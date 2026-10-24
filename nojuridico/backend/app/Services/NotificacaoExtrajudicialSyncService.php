<?php

namespace App\Services;

use App\Models\DocumentoArDigitalEnvio;
use App\Models\NotificacaoExtrajudicial;
use App\Models\NotificacaoExtrajudicialEvento;
use Carbon\Carbon;

/**
 * Traz pro banco o que só existia no array `destinatarios` do envio GreenSign.
 *
 * Antes disto, `status_tecnico` da notificação nunca saía de `enviada`: as
 * telas cruzavam o array do envio ao vivo, então o filtro do Controle por
 * "Entregue"/"Aberta" nunca achava nada e o prazo contado da entrega/abertura
 * nunca começava. Este serviço é chamado nas TRÊS portas que atualizam um
 * envio (cron `ar-digital:sincronizar-status`, `GreenSignController::atualizarStatus`
 * e `::baixarLaudo`), sempre depois de o envio ser persistido.
 *
 * Invariantes:
 * - 1 envio -> N notificações (uma por destinatário), casadas por e-mail
 *   (case-insensitive, com trim).
 * - Status só anda pra frente (ver self::ORDEM). Um `erro` reportado pelo
 *   provedor não rebaixa quem já foi entregue/aberto.
 * - `data_limite` é gravada uma única vez (backfill), nunca recalculada.
 * - `laudo_disponibilizado` é registrado uma única vez -- a memória dele é a
 *   própria trilha, não uma coluna (o laudo só existe no array do envio).
 * - Notificação encerrada não é tocada.
 * - Idempotente: com o mesmo estado do envio, a segunda execução não grava
 *   nada nem gera evento -- a comparação acontece antes da escrita.
 */
class NotificacaoExtrajudicialSyncService
{
    /**
     * Ordem de avanço do status técnico. `com_erro` e `gerada` ficam no piso:
     * `com_erro` não é um estágio adiante, é o desfecho de quem não saiu de
     * `enviada`/`reenviada` (por isso tem regra própria, não comparação).
     */
    private const ORDEM = [
        NotificacaoExtrajudicial::STATUS_TECNICO_GERADA => 0,
        NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO => 0,
        NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA => 1,
        NotificacaoExtrajudicial::STATUS_TECNICO_REENVIADA => 1,
        NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE => 2,
        NotificacaoExtrajudicial::STATUS_TECNICO_ABERTA => 3,
    ];

    public const EVENTO_ENTREGA_CONFIRMADA = 'entrega_confirmada';
    public const EVENTO_ABERTURA_CONFIRMADA = 'abertura_confirmada';
    public const EVENTO_ERRO_ENVIO = 'erro_envio';
    public const EVENTO_PRAZO_INICIADO = 'prazo_iniciado';
    public const EVENTO_LAUDO_DISPONIBILIZADO = 'laudo_disponibilizado';

    /**
     * @param  callable|null  $aoTransicionar  recebe (NotificacaoExtrajudicial $n, string $evento)
     *                                         a cada transição real -- gancho usado pelos avisos
     *                                         internos (L3). $evento é uma das constantes
     *                                         EVENTO_* desta classe.
     */
    public static function sincronizar(DocumentoArDigitalEnvio $envio, ?callable $aoTransicionar = null): void
    {
        $porEmail = collect($envio->destinatarios ?? [])
            ->filter(fn ($d) => is_array($d) && trim((string) ($d['email'] ?? '')) !== '')
            ->keyBy(fn ($d) => mb_strtolower(trim((string) $d['email'])));

        if ($porEmail->isEmpty()) {
            return;
        }

        $notificacoes = NotificacaoExtrajudicial::where('ar_digital_envio_id', $envio->id)->get();

        // O laudo e o unico marco sem coluna propria na notificacao: ele so
        // existe como `laudo_url` dentro do array do envio, e uma URL que ja
        // estava la nao diz se ela e nova. A memoria dele e a propria trilha
        // -- append-only, entao "ja existe evento de laudo" e resposta
        // definitiva. Uma consulta por envio (nao uma por notificacao) para
        // nao pagar N queries no laco.
        $jaTemEventoDeLaudo = $notificacoes->isEmpty()
            ? collect()
            : NotificacaoExtrajudicialEvento::whereIn('notificacao_extrajudicial_id', $notificacoes->pluck('id'))
                ->where('tipo_evento', self::EVENTO_LAUDO_DISPONIBILIZADO)
                ->pluck('notificacao_extrajudicial_id')
                ->unique()
                ->flip();

        foreach ($notificacoes as $n) {
            if ($n->estaEncerrada()) {
                continue;
            }

            $dest = $porEmail->get(mb_strtolower(trim((string) ($n->destinatario_email ?? ''))));
            if (!$dest) {
                continue;
            }

            // [tipo_evento, descricao] acumulados e só gravados se houver mudança
            // real -- é daqui que vem a idempotência.
            $eventos = [];

            if ($evento = self::aplicarStatus($n, $dest)) {
                $eventos[] = $evento;
            }
            if ($evento = self::aplicarPrazo($n, $dest)) {
                $eventos[] = $evento;
            }
            if (! $jaTemEventoDeLaudo->has($n->id) && $evento = self::aplicarLaudo($n, $dest)) {
                $eventos[] = $evento;
            }

            if (empty($eventos)) {
                continue;
            }

            $n->save();

            foreach ($eventos as [$tipo, $descricao]) {
                $n->registrarEvento($tipo, null, $descricao);
                if ($aoTransicionar) {
                    $aoTransicionar($n, $tipo);
                }
            }
        }
    }

    /**
     * Avança `status_tecnico` conforme o destinatário do envio. Devolve
     * [tipo_evento, descricao] quando houve transição, null quando nada mudou.
     *
     * @param  array<string, mixed>  $dest
     * @return array{0: string, 1: string}|null
     */
    private static function aplicarStatus(NotificacaoExtrajudicial $n, array $dest): ?array
    {
        $atual = $n->status_tecnico ?? NotificacaoExtrajudicial::STATUS_TECNICO_GERADA;

        $novo = match ($dest['status'] ?? null) {
            DocumentoArDigitalEnvio::STATUS_ENTREGUE => NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE,
            DocumentoArDigitalEnvio::STATUS_VISUALIZADO => NotificacaoExtrajudicial::STATUS_TECNICO_ABERTA,
            DocumentoArDigitalEnvio::STATUS_ERRO => NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO,
            default => null,
        };

        if ($novo === null || $novo === $atual) {
            return null;
        }

        if ($novo === NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO) {
            // Erro só marca quem ainda estava no estágio de envio; nunca rebaixa
            // uma entrega/abertura já confirmada.
            $marcavel = in_array($atual, [
                NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
                NotificacaoExtrajudicial::STATUS_TECNICO_REENVIADA,
            ], true);

            if (!$marcavel) {
                return null;
            }
        } elseif ((self::ORDEM[$novo] ?? 0) <= (self::ORDEM[$atual] ?? 0)) {
            return null;
        }

        $n->status_tecnico = $novo;
        $n->status_tecnico_atualizado_em = now();

        return match ($novo) {
            NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE => [
                self::EVENTO_ENTREGA_CONFIRMADA,
                'Entrega confirmada pela GreenSign para ' . $n->destinatario_email . '.',
            ],
            NotificacaoExtrajudicial::STATUS_TECNICO_ABERTA => [
                self::EVENTO_ABERTURA_CONFIRMADA,
                'Abertura confirmada pela GreenSign por ' . $n->destinatario_email . '.',
            ],
            default => [
                self::EVENTO_ERRO_ENVIO,
                'A GreenSign reportou falha no envio para ' . $n->destinatario_email . '.',
            ],
        };
    }

    /**
     * O laudo de entrega da GreenSign apareceu para este destinatario.
     *
     * Nao mexe em nenhuma coluna: o laudo ja vive no array do envio e a tela
     * de Detalhes o le de la. O que este metodo produz e o carimbo na trilha
     * -- que e, ao mesmo tempo, a memoria que impede o aviso de se repetir
     * (ver `$jaTemEventoDeLaudo` em `sincronizar`).
     *
     * Existe porque `GreenSignService::sincronizarEnvio` para de consultar um
     * destinatario assim que ele fica "visualizado": na pratica o laudo quase
     * sempre chega pelo botao "Baixar laudo", que e a terceira porta deste
     * servico. Sem isto, o laudo aparecia na tela e ninguem era avisado.
     *
     * @param  array<string, mixed>  $dest
     * @return array{0: string, 1: string}|null
     */
    private static function aplicarLaudo(NotificacaoExtrajudicial $n, array $dest): ?array
    {
        $url = $dest['laudo_url'] ?? null;

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        // A URL do laudo NAO entra na descricao: a trilha e lida na tela e
        // exportada, e o link e credencial de acesso ao comprovante.
        return [
            self::EVENTO_LAUDO_DISPONIBILIZADO,
            'Laudo de entrega disponibilizado pela GreenSign para ' . $n->destinatario_email . '.',
        ];
    }

    /**
     * Backfill de `data_limite` para as regras contadas do marco (entrega ou
     * abertura): grava uma única vez, em dias corridos, quando o marco já
     * ocorreu. Nunca recalcula uma data já preenchida.
     *
     * @param  array<string, mixed>  $dest
     * @return array{0: string, 1: string}|null
     */
    private static function aplicarPrazo(NotificacaoExtrajudicial $n, array $dest): ?array
    {
        if ($n->data_limite !== null || $n->prazo_dias === null) {
            return null;
        }

        $marco = match ($n->prazo_regra) {
            NotificacaoExtrajudicial::PRAZO_REGRA_CONTADO_ENTREGA => $dest['entregue_em'] ?? null,
            NotificacaoExtrajudicial::PRAZO_REGRA_CONTADO_ABERTURA => $dest['visualizado_em'] ?? null,
            default => null,
        };

        if (!is_string($marco) || trim($marco) === '') {
            return null;
        }

        try {
            $inicio = Carbon::parse(trim($marco));
        } catch (\Throwable $e) {
            return null;
        }

        // Dias corridos -- decisão de domínio registrada na spec (30/08).
        $limite = $inicio->copy()->addDays((int) $n->prazo_dias);
        $n->data_limite = $limite->toDateString();

        $rotulo = $n->prazo_regra === NotificacaoExtrajudicial::PRAZO_REGRA_CONTADO_ABERTURA
            ? 'abertura'
            : 'entrega';

        return [
            self::EVENTO_PRAZO_INICIADO,
            sprintf(
                'Prazo iniciado pela %s em %s: %d dia(s) corrido(s), vence em %s.',
                $rotulo,
                $inicio->toDateString(),
                (int) $n->prazo_dias,
                $limite->toDateString()
            ),
        ];
    }
}
