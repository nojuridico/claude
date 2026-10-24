<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\Notificacao;
use App\Models\NotificacaoExtrajudicial;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Quem fica sabendo do que acontece com uma notificacao extrajudicial, e como
 * isso vira linha em `notificacoes` (o sino; o e-mail sai depois, no digest
 * diario).
 *
 * O defeito que este servico corrige: a notificacao era entregue, aberta, dava
 * erro ou vencia o prazo e ninguem dentro do escritorio ficava sabendo -- so
 * quem abrisse a tela e olhasse.
 *
 * Igual ao aviso de obrigacao societaria (e diferente dos alertas de
 * certidao/procuracao, que criam UMA notificacao por empresa), o aviso aqui e
 * ENDERECADO: a notificacao tem responsavel e equipe, e "o prazo da NTF-2026-028
 * vence hoje" e recado deles, nao mural da empresa. Cada destinatario ganha a
 * sua linha, com `user_id` preenchido.
 *
 * O que este servico NAO faz: filtrar destinatario pela habilidade
 * `notificacoes_extrajudiciais.visualizar`. Quem nao pode ver a notificacao
 * simplesmente nao abre o deep link -- e o controller ja nega. Duplicar a regra
 * de permissao aqui daria duas fontes de verdade que envelheceriam diferente.
 */
class NotificacaoExtrajudicialAvisoService
{
    /** Os tipos que o sino e o digest usam para reconhecer estes avisos. */
    public const TIPO_ENTREGUE = 'notif_extra_entregue';

    public const TIPO_ABERTA = 'notif_extra_aberta';

    public const TIPO_ERRO = 'notif_extra_erro';

    public const TIPO_LAUDO = 'notif_extra_laudo';

    public const TIPO_PRAZO = 'notif_extra_prazo';

    public const TIPO_RETORNO = 'notif_extra_retorno';

    public const TIPO_CUMPRIMENTO = 'notif_extra_cumprimento';

    public const TIPO_RESPONSAVEL = 'notif_extra_responsavel';

    /** Limiares default, em dias corridos antes da `data_limite`. */
    public const DIAS_PADRAO = [5, 3, 1];

    /**
     * Os limiares que a empresa nao configura: o dia do vencimento e UMA vez
     * depois de vencido. Passado o prazo a informacao nova acabou -- repetir
     * "-3, -7, -15" so treinaria o usuario a ignorar o sino.
     */
    public const DIAS_VENCE_HOJE = 0;

    public const DIAS_ESGOTADO = -1;

    /**
     * Grava um aviso por destinatario.
     *
     * `$apenasUserId` estreita a lista a uma pessoa so -- e o caso do
     * "responsavel atribuido" (L5), onde o recado e do novo dono, nao da
     * equipe inteira. `$diasAntes` so e preenchido pelo alerta de prazo: e a
     * coluna que segura o dedupe do comando diario.
     */
    public static function avisar(
        NotificacaoExtrajudicial $n,
        string $tipo,
        string $titulo,
        string $mensagem,
        ?int $apenasUserId = null,
        ?int $diasAntes = null
    ): void {
        try {
            $destinatarios = self::destinatarios($n, $apenasUserId);
        } catch (Throwable $e) {
            self::registrarFalha('montar a lista de destinatarios do aviso', $n, null, $e);

            return;
        }

        foreach ($destinatarios as $usuario) {
            try {
                Notificacao::create([
                    'empresa_id' => $n->empresa_id,
                    'user_id' => $usuario->id,
                    'notificacao_extrajudicial_id' => $n->id,
                    'dias_antes_vencimento' => $diasAntes,
                    'admin' => false,
                    'tipo' => $tipo,
                    'titulo' => mb_substr($titulo, 0, 255),
                    'mensagem' => $mensagem,
                    'lida' => false,
                ]);
            } catch (Throwable $e) {
                // Item a item, como o comando de alerta de prazos e o
                // societario: quem vem depois na fila nao paga pelo erro de
                // quem veio antes.
                self::registrarFalha('gravar o aviso', $n, (int) $usuario->id, $e);
            }
        }
    }

    /**
     * Responsavel + equipe, deduplicados. Se ambos estao vazios, quem criou a
     * notificacao -- alguem precisa ficar sabendo, e ele e o unico nome que a
     * notificacao tem.
     *
     * Ter responsavel/equipe e nao passar no crivo NAO cai de volta no criador:
     * a notificacao tem dono, e "ninguem foi avisado" e um problema visivel na
     * tela; "todo mundo foi avisado" e ruido silencioso.
     *
     * @return Collection<int, User>
     */
    public static function destinatarios(NotificacaoExtrajudicial $n, ?int $apenasUserId = null): Collection
    {
        $empresaId = (int) $n->empresa_id;

        if ($apenasUserId !== null) {
            $candidatos = collect(array_filter([User::find($apenasUserId)]));
        } else {
            $candidatos = collect(array_filter([$n->responsavel]))
                ->concat($n->equipe()->get()->all());

            if ($candidatos->isEmpty()) {
                $candidatos = collect(array_filter([$n->criadoPor]));
            }
        }

        return $candidatos
            ->filter(fn (User $user) => self::recebeAvisos($user, $empresaId))
            ->unique('id')
            ->values();
    }

    /**
     * O gancho que o `NotificacaoExtrajudicialSyncService` chama a cada
     * transicao real -- passado como callback pelas TRES portas que sincronizam
     * um envio (cron, atualizacao manual, laudo).
     *
     * A deteccao de transicao (e a idempotencia) e toda de la: se o sync nao
     * chamou, nao houve mudanca, e o aviso nao se repete no dia seguinte.
     *
     * `prazo_iniciado` de proposito nao vira aviso: ele acompanha a entrega/
     * abertura que acabou de gerar o seu, e "o prazo comecou" e a mesma noticia
     * dita duas vezes.
     *
     * Nada daqui escapa para o sync: o laco de la percorre TODAS as
     * notificacoes do envio, a transicao de `status_tecnico` ja foi salva
     * quando este callback roda e o sync e idempotente -- uma excecao que
     * subisse derrubaria o laco e deixaria as notificacoes seguintes sem
     * aviso PARA SEMPRE, porque na proxima rodada nao ha mais transicao a
     * detectar. Aviso e efeito colateral do sync, nao condicao dele.
     */
    public static function aoSincronizar(NotificacaoExtrajudicial $n, string $evento): void
    {
        try {
            // A base historica e alinhada em SILENCIO: o sync ja gravou o
            // status e a trilha quando este callback roda; o que o corte
            // impede e o aviso sobre uma entrega de semanas atras detectada
            // pela primeira vez na madrugada do deploy. Ver
            // config/notificacoes_extrajudiciais.php.
            if (self::anteriorAoCorte(self::marcoDoEvento($n, $evento))) {
                return;
            }

            self::montarAvisoDoSync($n, $evento);
        } catch (Throwable $e) {
            self::registrarFalha("avisar sobre o evento {$evento}", $n, null, $e);
        }
    }

    private static function montarAvisoDoSync(NotificacaoExtrajudicial $n, string $evento): void
    {
        $referencia = $n->referencia ?: "#{$n->id}";
        $destinatario = $n->destinatario_nome ?: $n->destinatario_email;

        [$tipo, $titulo, $mensagem] = match ($evento) {
            NotificacaoExtrajudicialSyncService::EVENTO_ENTREGA_CONFIRMADA => [
                self::TIPO_ENTREGUE,
                "{$referencia} — entrega confirmada",
                "A notificação {$referencia} foi entregue a {$destinatario}.",
            ],
            NotificacaoExtrajudicialSyncService::EVENTO_ABERTURA_CONFIRMADA => [
                self::TIPO_ABERTA,
                "{$referencia} — aberta pelo destinatário",
                "{$destinatario} abriu a notificação {$referencia}.",
            ],
            NotificacaoExtrajudicialSyncService::EVENTO_ERRO_ENVIO => [
                self::TIPO_ERRO,
                "{$referencia} — falha no envio",
                "O envio da notificação {$referencia} para {$destinatario} falhou. "
                    . 'Confira o e-mail do destinatário e reenvie.',
            ],
            NotificacaoExtrajudicialSyncService::EVENTO_LAUDO_DISPONIBILIZADO => [
                self::TIPO_LAUDO,
                "{$referencia} — laudo de entrega disponível",
                "O laudo de entrega da notificação {$referencia} para {$destinatario} "
                    . 'já pode ser baixado.',
            ],
            default => [null, null, null],
        };

        if ($tipo === null) {
            return;
        }

        self::avisar($n, $tipo, $titulo, $mensagem . self::rodapeDoPrazo($n));
    }

    /**
     * A data de corte dos avisos, ou null quando nao ha corte.
     *
     * E a data em que o modulo entrou no ar: antes dela nada era observado,
     * entao nada dali e novidade. Uma leitura so da configuracao, consultada
     * pelos DOIS caminhos que geram aviso (o gancho do sync e o comando
     * diario de prazos) -- a mesma disciplina de `limiarMaximoDaEmpresa`.
     */
    public static function corteDosAvisos(): ?Carbon
    {
        $valor = config('notificacoes_extrajudiciais.avisos_a_partir_de');

        if (! is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($valor))->startOfDay();
        } catch (Throwable $e) {
            // Corte ilegivel e o mesmo que corte nenhum: avisar demais e
            // recuperavel, deixar de avisar em silencio nao e.
            return null;
        }
    }

    /**
     * O acontecimento e anterior ao corte (ou seja: base historica)?
     *
     * `false` quando nao ha corte configurado E quando o acontecimento nao
     * tem data legivel -- de proposito. Sem carimbo nao da para afirmar que
     * e velho, e perder um evento real por causa da mitigacao seria pior do
     * que o backlog que ela evita.
     */
    public static function anteriorAoCorte(Carbon|string|null $quando): bool
    {
        $corte = self::corteDosAvisos();

        if ($corte === null || $quando === null) {
            return false;
        }

        if (is_string($quando)) {
            if (trim($quando) === '') {
                return false;
            }

            try {
                $quando = Carbon::parse(trim($quando));
            } catch (Throwable $e) {
                return false;
            }
        }

        return $quando->lt($corte);
    }

    /**
     * QUANDO o que o sync acabou de detectar aconteceu -- o carimbo da
     * GreenSign, nao o instante da deteccao (que e sempre "agora" e nao
     * distinguiria nada).
     *
     * A falha de envio nao tem carimbo proprio no payload: vale a data do
     * envio, que e quando ela aconteceu.
     *
     * O laudo tambem nao tem carimbo -- a GreenSign devolve so a URL. Vale a
     * abertura (ou, na falta dela, a entrega): o laudo e consequencia delas e
     * nunca as antecede, entao esse carimbo e o piso da data do laudo. E a
     * unica excecao consciente ao "sem carimbo, avisa" que este arquivo
     * defende em `anteriorAoCorte`: sem ela, a primeira sincronizacao depois
     * do deploy avisaria de UMA VEZ sobre todo laudo que a base historica ja
     * tinha guardado no array do envio -- exatamente a avalanche que o corte
     * existe para evitar. O evento na trilha continua sendo registrado
     * normalmente; o que o corte cala e so o aviso no sino.
     */
    private static function marcoDoEvento(NotificacaoExtrajudicial $n, string $evento): Carbon|string|null
    {
        $destinatario = $n->destinatarioNoEnvio();

        return match ($evento) {
            NotificacaoExtrajudicialSyncService::EVENTO_ENTREGA_CONFIRMADA => $destinatario['entregue_em'] ?? null,
            NotificacaoExtrajudicialSyncService::EVENTO_ABERTURA_CONFIRMADA => $destinatario['visualizado_em'] ?? null,
            NotificacaoExtrajudicialSyncService::EVENTO_ERRO_ENVIO => $n->arDigitalEnvio?->enviado_em,
            NotificacaoExtrajudicialSyncService::EVENTO_LAUDO_DISPONIBILIZADO => $destinatario['visualizado_em']
                ?? $destinatario['entregue_em']
                ?? null,
            default => null,
        };
    }

    /**
     * O dedupe do alerta de prazo: por par (notificacao, dias), nao por
     * usuario. Sem ele o comando diario reenvia o mesmo aviso todo dia ate a
     * pessoa aprender a ignorar o sino.
     */
    public static function jaAvisadoDoPrazo(NotificacaoExtrajudicial $n, int $diasAntes): bool
    {
        return Notificacao::where('notificacao_extrajudicial_id', $n->id)
            ->where('dias_antes_vencimento', $diasAntes)
            ->exists();
    }

    /**
     * Os limiares configurados pela empresa, ou os default. Os obrigatorios
     * (0 e -1) NAO entram aqui: eles nao sao configuraveis, e o comando os
     * trata a parte.
     *
     * @return array<int, int>
     */
    public static function limiaresDaEmpresa(?Empresa $empresa): array
    {
        $config = $empresa?->alertas_config['notificacoes_extrajudiciais']['dias'] ?? null;

        if (! is_array($config)) {
            return self::DIAS_PADRAO;
        }

        // Empresa que configura `dias: []` esta dizendo "so me avise no
        // vencimento" -- e uma escolha, nao uma config faltando.
        return collect($config)
            ->filter(fn ($d) => is_numeric($d) && (int) $d > 0)
            ->map(fn ($d) => (int) $d)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }

    /**
     * O maior limiar configurado pela empresa -- a janela do "vencendo em
     * breve" do dashboard.
     *
     * Existe para que o dashboard e o sino leiam a MESMA configuracao: o
     * dashboard usava um `addDays(5)` fixo, entao a empresa que pedia aviso
     * com 10 dias via a tela discordar do proprio alerta que recebia.
     *
     * `dias: []` ("so me avise no vencimento") e uma escolha valida para o
     * sino, mas o dashboard precisa de alguma janela para chamar de "em
     * breve" -- sem limiar configurado ele volta ao padrao.
     */
    public static function limiarMaximoDaEmpresa(?Empresa $empresa): int
    {
        $limiares = self::limiaresDaEmpresa($empresa);

        return $limiares === [] ? max(self::DIAS_PADRAO) : max($limiares);
    }

    /** A empresa nao desligou os alertas deste modulo. Ausencia = ligado. */
    public static function empresaRecebeAlertas(?Empresa $empresa): bool
    {
        return (bool) ($empresa?->alertas_config['notificacoes_extrajudiciais']['ativo'] ?? true);
    }

    /**
     * Quem pode ser responsavel por uma notificacao desta empresa: vinculo
     * ativo mais uma das duas habilidades de trabalho do modulo -- `.editar`
     * (registrar retorno e cumprimento) ou `.gerenciar` (reenviar, encerrar,
     * redistribuir). Quem so `.visualizar` nao fica de fora por rigor: nao ha
     * nada que ele possa fazer com a bola na mao.
     *
     * `PermissaoService::pode()` resolve o owner por cima da habilidade -- e
     * por isso que "editores + gestores + owners" e uma consulta so, e nao
     * tres listas costuradas.
     *
     * O gemeo disto no societario e `ObrigacaoAvisoService::podemEditarOSocietario`,
     * que alimenta o `GET societario/responsaveis`. A mesma pergunta ("quem
     * pode ser dono?") mora no servico do modulo, nao no controller, para que
     * a tela e o backend nunca respondam diferente.
     *
     * Conta anonimizada (LGPD) e conta desativada ficam de fora: nenhuma das
     * duas representa alguem a quem cobrar uma providencia.
     *
     * @return Collection<int, User>
     */
    public static function podemCuidarDasNotificacoes(int $empresaId): Collection
    {
        return AvisoService::equipeQuePode(
            $empresaId,
            'notificacoes_extrajudiciais.editar',
            'notificacoes_extrajudiciais.gerenciar',
        );
    }

    // ------------------------------------------------------------- internos

    /**
     * A falha vai para o log com os ids que permitem achar o caso -- e nada
     * do conteudo do aviso: titulo e mensagem carregam nome e e-mail do
     * destinatario da notificacao, que nao tem por que morar no log.
     */
    private static function registrarFalha(
        string $acao,
        NotificacaoExtrajudicial $n,
        ?int $userId,
        Throwable $e
    ): void {
        Log::error("Notificacao extrajudicial: falha ao {$acao}", [
            'notificacao_extrajudicial_id' => $n->id ?? null,
            'empresa_id' => $n->empresa_id ?? null,
            'user_id' => $userId,
            'excecao' => $e::class,
            'erro' => $e->getMessage(),
        ]);
    }

    /** O prazo, quando existe, dito no fim de todo aviso do sync. */
    private static function rodapeDoPrazo(NotificacaoExtrajudicial $n): string
    {
        return $n->data_limite
            ? "\n\nPrazo para retorno: " . $n->data_limite->format('d/m/Y') . '.'
            : '';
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
