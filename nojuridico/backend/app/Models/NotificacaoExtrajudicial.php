<?php

namespace App\Models;

use App\Models\Concerns\TemTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Registro central de uma notificação extrajudicial -- envolve (sem
 * substituir) o envio já feito pela GreenSign via DocumentoArDigitalEnvio,
 * acrescentando referência, providência exigida, prazo com regra de
 * contagem, responsável, e os estados de retorno/cumprimento (sempre
 * registrados manualmente -- a GreenSign não informa resposta do
 * destinatário nem cumprimento da obrigação notificada).
 *
 * 1 notificação = 1 destinatário. Um envio pra múltiplos destinatários gera
 * uma NotificacaoExtrajudicial por destinatário.
 */
class NotificacaoExtrajudicial extends Model
{
    use TemTags;

    protected $table = 'notificacoes_extrajudiciais';

    protected $fillable = [
        'empresa_id',
        'referencia',
        'ano',
        'tipo',
        'documento_id',
        'ar_digital_envio_id',
        'parte_id',
        'destinatario_nome',
        'destinatario_email',
        'responsavel_id',
        'providencia_exigida',
        'prazo_regra',
        'prazo_dias',
        'prazo_data_fixa',
        'data_limite',
        'status_tecnico',
        'status_tecnico_atualizado_em',
        'status_retorno',
        'retorno_observacao',
        'retorno_registrado_em',
        'retorno_registrado_por_id',
        'status_cumprimento',
        'cumprimento_descricao',
        'cumprimento_registrado_em',
        'cumprimento_registrado_por_id',
        'encerrada_em',
        'encerrada_por_id',
        'observacoes',
        'created_by',
    ];

    protected $casts = [
        'prazo_data_fixa' => 'date',
        'data_limite' => 'date',
        'status_tecnico_atualizado_em' => 'datetime',
        'retorno_registrado_em' => 'datetime',
        'cumprimento_registrado_em' => 'datetime',
        'encerrada_em' => 'datetime',
    ];

    // Regra de contagem do prazo
    public const PRAZO_REGRA_CONTADO_ENVIO = 'contado_envio';
    public const PRAZO_REGRA_CONTADO_ENTREGA = 'contado_entrega';
    public const PRAZO_REGRA_CONTADO_ABERTURA = 'contado_abertura';
    public const PRAZO_REGRA_DATA_FIXA = 'data_fixa';

    // status_tecnico -- espelha o destinatario do envio GreenSign vinculado
    public const STATUS_TECNICO_GERADA = 'gerada';
    public const STATUS_TECNICO_ENVIADA = 'enviada';
    public const STATUS_TECNICO_ENTREGUE = 'entregue';
    public const STATUS_TECNICO_ABERTA = 'aberta';
    public const STATUS_TECNICO_COM_ERRO = 'com_erro';
    public const STATUS_TECNICO_REENVIADA = 'reenviada';

    // status_retorno -- sempre manual (GreenSign nao informa resposta do destinatario)
    public const STATUS_RETORNO_NAO_RECEBIDO = 'nao_recebido';
    public const STATUS_RETORNO_RECEBIDO = 'recebido';

    // status_cumprimento -- sempre manual, com descricao/evidencia
    public const STATUS_CUMPRIMENTO_PENDENTE = 'pendente';
    public const STATUS_CUMPRIMENTO_PARCIAL = 'parcial';
    public const STATUS_CUMPRIMENTO_INTEGRAL = 'integral';
    public const STATUS_CUMPRIMENTO_NAO_CUMPRIDA = 'nao_cumprida';

    // situacao de prazo -- DERIVADA (ver situacaoDePrazo), nunca coluna.
    public const PRAZO_SEM_PRAZO = 'sem_prazo';
    public const PRAZO_ESGOTADO = 'esgotado';
    public const PRAZO_VENCENDO_HOJE = 'vencendo_hoje';
    public const PRAZO_VENCENDO_EM_BREVE = 'vencendo_em_breve';
    public const PRAZO_DENTRO_DO_PRAZO = 'dentro_do_prazo';

    /** O vocabulario completo de `situacaoDePrazo` -- e o do filtro do Controle. */
    public const SITUACOES_DE_PRAZO = [
        self::PRAZO_SEM_PRAZO,
        self::PRAZO_ESGOTADO,
        self::PRAZO_VENCENDO_HOJE,
        self::PRAZO_VENCENDO_EM_BREVE,
        self::PRAZO_DENTRO_DO_PRAZO,
    ];

    // entrega -- DERIVADA (ver foiEntregue/foiAberta), nunca coluna. E o
    // vocabulario do filtro `entrega` do Controle, o mesmo que os cards
    // "Entregues" e "Abertas" do Dashboard contam.
    public const ENTREGA_ENTREGUE = 'entregue';
    public const ENTREGA_ABERTA = 'aberta';

    /** @var list<string> */
    public const SITUACOES_DE_ENTREGA = [
        self::ENTREGA_ENTREGUE,
        self::ENTREGA_ABERTA,
    ];

    // resultado -- DERIVADO (accessor), nunca coluna. Ver getResultadoAttribute.
    public const RESULTADO_CUMPRIDA = 'cumprida';
    public const RESULTADO_CUMPRIMENTO_PARCIAL = 'cumprimento_parcial';
    public const RESULTADO_PROVIDENCIA_NECESSARIA = 'providencia_necessaria';
    public const RESULTADO_RETORNO_EM_ANALISE = 'retorno_em_analise';
    public const RESULTADO_AGUARDANDO_RETORNO = 'aguardando_retorno';

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class);
    }

    public function arDigitalEnvio(): BelongsTo
    {
        return $this->belongsTo(DocumentoArDigitalEnvio::class, 'ar_digital_envio_id');
    }

    public function parte(): BelongsTo
    {
        return $this->belongsTo(Parte::class);
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    public function retornoRegistradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retorno_registrado_por_id');
    }

    public function cumprimentoRegistradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cumprimento_registrado_por_id');
    }

    public function encerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'encerrada_por_id');
    }

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function equipe(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'notificacao_extrajudicial_equipe',
            'notificacao_extrajudicial_id',
            'user_id'
        )->withTimestamps();
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(NotificacaoExtrajudicialEvento::class)->orderByDesc('created_at');
    }

    public function anexos(): HasMany
    {
        return $this->hasMany(NotificacaoExtrajudicialAnexo::class);
    }

    /**
     * Cria um evento de auditoria vinculado a esta notificação -- única
     * porta de entrada pra escrever na trilha. Nunca edite/apague eventos;
     * correções geram um evento novo.
     */
    public function registrarEvento(
        string $tipoEvento,
        ?User $user = null,
        ?string $descricao = null,
        ?array $dadosAntes = null,
        ?array $dadosDepois = null
    ): NotificacaoExtrajudicialEvento {
        return $this->eventos()->create([
            'empresa_id' => $this->empresa_id,
            'tipo_evento' => $tipoEvento,
            'user_id' => $user?->id,
            'descricao' => $descricao,
            'dados_antes' => $dadosAntes,
            'dados_depois' => $dadosDepois,
        ]);
    }

    /**
     * O status consolidado da tabela 6.3 da spec: uma frase só no lugar de
     * dois status crus que o usuário tinha de cruzar na cabeça.
     *
     * A ORDEM aqui é a regra, não detalhe de implementação: o cumprimento
     * decide primeiro, o retorno só depois. Invertida, "o destinatário
     * respondeu mas não cumpriu" viraria `retorno_em_analise` -- como se não
     * houvesse nada a fazer, quando é exatamente o caso que pede providência.
     *
     * Derivado, sem coluna: gravar isto seria um terceiro estado para manter
     * em sincronia com os dois que já existem.
     */
    public function getResultadoAttribute(): string
    {
        return match ($this->status_cumprimento) {
            self::STATUS_CUMPRIMENTO_INTEGRAL => self::RESULTADO_CUMPRIDA,
            self::STATUS_CUMPRIMENTO_PARCIAL => self::RESULTADO_CUMPRIMENTO_PARCIAL,
            self::STATUS_CUMPRIMENTO_NAO_CUMPRIDA => self::RESULTADO_PROVIDENCIA_NECESSARIA,
            default => $this->status_retorno === self::STATUS_RETORNO_RECEBIDO
                ? self::RESULTADO_RETORNO_EM_ANALISE
                : self::RESULTADO_AGUARDANDO_RETORNO,
        };
    }

    /**
     * O retorno chegou dentro do prazo? `null` quando a pergunta não cabe --
     * e `null` NÃO é `false`: sem `data_limite` não há com o que comparar, e
     * sem retorno ele ainda pode chegar dentro do prazo. Dizer "fora do
     * prazo" nos dois casos seria uma acusação inventada.
     *
     * "Sem retorno" é `status_retorno != recebido`, e não apenas
     * `retorno_registrado_em` vazio: registrar que o retorno NÃO veio também
     * carimba a data do registro, e essa data é do registro, não de um
     * retorno que não existe.
     *
     * Comparação por DIA: o prazo vence no fim do dia da `data_limite`, então
     * retorno em cima do limite conta como no prazo.
     */
    public function getRetornoNoPrazoAttribute(): ?bool
    {
        if (
            !$this->data_limite
            || !$this->retorno_registrado_em
            || $this->status_retorno !== self::STATUS_RETORNO_RECEBIDO
        ) {
            return null;
        }

        return $this->retorno_registrado_em->toDateString() <= $this->data_limite->toDateString();
    }

    /**
     * Em que situacao de prazo esta notificacao esta -- UMA regra, lida pelo
     * contador do Dashboard e pelo filtro do Controle.
     *
     * Existe porque cada tela classificava prazo do seu jeito: o dashboard
     * com buckets exclusivos e o Controle com um `match` proprio em que
     * "dentro do prazo" ainda incluia o que vence hoje. Clicar no chip do
     * dashboard levava a uma lista que discordava do numero clicado.
     *
     * A janela do "vencendo em breve" NAO e 5 fixo: e o limiar configurado
     * pela empresa (`NotificacaoExtrajudicialAvisoService::limiarMaximoDaEmpresa`),
     * o mesmo que o sino usa -- por isso entra por parametro em vez de ser
     * lido aqui dentro.
     *
     * `null` para notificacao encerrada: prazo encerrado nao vence nem corre,
     * e por isso ela nao entra em bucket nenhum (a mesma regra de
     * `estaComPrazoVencido`). A tela mostra "Encerrada" no lugar do prazo.
     */
    public function situacaoDePrazo(int $limiarEmBreveEmDias): ?string
    {
        if ($this->estaEncerrada()) {
            return null;
        }

        // O prazo vence no FIM do dia da data_limite -- vencer hoje as 09h da
        // manha ainda e "vence hoje", nao "esgotado".
        $limite = $this->data_limite?->copy()->endOfDay();

        if (!$limite) {
            return self::PRAZO_SEM_PRAZO;
        }
        if ($limite->isPast()) {
            return self::PRAZO_ESGOTADO;
        }
        if ($limite->isToday()) {
            return self::PRAZO_VENCENDO_HOJE;
        }
        if ($limite->lte(now()->startOfDay()->addDays($limiarEmBreveEmDias)->endOfDay())) {
            return self::PRAZO_VENCENDO_EM_BREVE;
        }

        return self::PRAZO_DENTRO_DO_PRAZO;
    }

    /**
     * Está dentro da janela do "vencendo em breve"? A janela é INCLUSIVA nas
     * duas pontas -- hoje (0) e o último dia (o limiar) contam.
     *
     * Não é sinônimo do balde `PRAZO_VENCENDO_EM_BREVE`: o balde é exclusivo
     * porque o donut do Dashboard precisa somar o total exatamente uma vez,
     * então "vence hoje" sai dele. A JANELA é a união dos dois -- e excluir
     * hoje dela esconderia do filtro justamente as mais urgentes.
     *
     * Definida sobre `situacaoDePrazo` de propósito: uma regra só, duas
     * leituras dela (o balde e a janela), nada para divergir.
     */
    public function venceEmBreve(int $limiarEmBreveEmDias): bool
    {
        return in_array(
            $this->situacaoDePrazo($limiarEmBreveEmDias),
            [self::PRAZO_VENCENDO_HOJE, self::PRAZO_VENCENDO_EM_BREVE],
            true
        );
    }

    /**
     * O destinatario DESTA notificacao dentro do envio GreenSign, ou null.
     *
     * 1 notificacao = 1 destinatario, mas o envio guarda o array inteiro: e
     * daqui que saem os carimbos de entrega, abertura e o laudo.
     *
     * @return array<string, mixed>|null
     */
    public function destinatarioNoEnvio(): ?array
    {
        return collect($this->arDigitalEnvio?->destinatarios ?? [])
            ->firstWhere('email', $this->destinatario_email);
    }

    /**
     * A entrega ACONTECEU -- pergunta CUMULATIVA, nao "parou em entregue".
     *
     * Existe pelo mesmo motivo de `situacaoDePrazo`: uma regra so, lida pelo
     * card do Dashboard e pelo filtro do Controle. Antes o card contava o
     * carimbo `entregue_em` (cumulativo) e o clique filtrava
     * `status_tecnico=entregue` (estado ATUAL, que o sync avanca para
     * `aberta`): quem ja tinha aberto sumia da lista e continuava no card.
     *
     * Cumulativo de proposito: a pergunta util e "quantas foram entregues",
     * nao "quantas pararam em entregue".
     */
    public function foiEntregue(): bool
    {
        return !empty($this->destinatarioNoEnvio()['entregue_em']);
    }

    /** A abertura ACONTECEU -- cumulativa, pelo mesmo motivo de `foiEntregue`. */
    public function foiAberta(): bool
    {
        return !empty($this->destinatarioNoEnvio()['visualizado_em']);
    }

    /** A situacao de entrega casa com este recorte? Vocabulario em SITUACOES_DE_ENTREGA. */
    public function temSituacaoDeEntrega(string $situacao): bool
    {
        return match ($situacao) {
            self::ENTREGA_ENTREGUE => $this->foiEntregue(),
            self::ENTREGA_ABERTA => $this->foiAberta(),
            default => false,
        };
    }

    public function estaEncerrada(): bool
    {
        return $this->encerrada_em !== null;
    }

    public function estaComPrazoVencido(): bool
    {
        if (!$this->data_limite || $this->estaEncerrada()) {
            return false;
        }

        return $this->data_limite->endOfDay()->isPast();
    }
}
