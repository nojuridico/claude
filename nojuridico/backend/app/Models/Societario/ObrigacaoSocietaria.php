<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\User;
use App\Traits\Auditable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma obrigacao societaria com responsavel, checklist e -- quando o prazo e
 * determinado -- data limite; as de natureza continua nascem sem ela
 * (`data_limite` nulo, criticidade `sem_prazo`). Nasce a mao ou
 * do motor (`origem`), e nesse segundo caso carrega `competencia` -- a chave de
 * idempotencia que impede o gerador de duplicar ano apos ano.
 */
class ObrigacaoSocietaria extends Model
{
    use Auditable;

    protected $table = 'obrigacoes_societarias';

    public const TIPO_APROVACAO_CONTAS = 'aprovacao_contas';
    public const TIPO_AGO_REUNIAO_SOCIOS = 'ago_reuniao_socios';
    public const TIPO_ASSEMBLEIA = 'assembleia';
    public const TIPO_REUNIAO_CONSELHO = 'reuniao_conselho';
    public const TIPO_RENOVACAO_MANDATO = 'renovacao_mandato';
    public const TIPO_INTEGRALIZACAO_CAPITAL = 'integralizacao_capital';
    public const TIPO_ARQUIVAMENTO_ATO = 'arquivamento_ato';
    public const TIPO_DEMONSTRACOES_FINANCEIRAS = 'demonstracoes_financeiras';
    public const TIPO_PERSONALIZADA = 'personalizada';

    public const TIPOS = [
        self::TIPO_APROVACAO_CONTAS,
        self::TIPO_AGO_REUNIAO_SOCIOS,
        self::TIPO_ASSEMBLEIA,
        self::TIPO_REUNIAO_CONSELHO,
        self::TIPO_RENOVACAO_MANDATO,
        self::TIPO_INTEGRALIZACAO_CAPITAL,
        self::TIPO_ARQUIVAMENTO_ATO,
        self::TIPO_DEMONSTRACOES_FINANCEIRAS,
        self::TIPO_PERSONALIZADA,
    ];

    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_EM_ANDAMENTO = 'em_andamento';
    public const STATUS_CONCLUIDA = 'concluida';
    public const STATUS_CANCELADA = 'cancelada';

    public const STATUS = [
        self::STATUS_PENDENTE,
        self::STATUS_EM_ANDAMENTO,
        self::STATUS_CONCLUIDA,
        self::STATUS_CANCELADA,
    ];

    /** Os dois estados em que a obrigacao ainda cobra alguma coisa de alguem. */
    public const STATUS_ABERTOS = [self::STATUS_PENDENTE, self::STATUS_EM_ANDAMENTO];

    public const RECORRENCIA_NENHUMA = 'nenhuma';
    public const RECORRENCIA_MENSAL = 'mensal';
    public const RECORRENCIA_BIMESTRAL = 'bimestral';
    public const RECORRENCIA_TRIMESTRAL = 'trimestral';
    public const RECORRENCIA_SEMESTRAL = 'semestral';
    public const RECORRENCIA_ANUAL = 'anual';

    public const RECORRENCIAS = [
        self::RECORRENCIA_NENHUMA,
        self::RECORRENCIA_MENSAL,
        self::RECORRENCIA_BIMESTRAL,
        self::RECORRENCIA_TRIMESTRAL,
        self::RECORRENCIA_SEMESTRAL,
        self::RECORRENCIA_ANUAL,
    ];

    public const ORIGEM_MANUAL = 'manual';
    public const ORIGEM_REGRA = 'regra';

    public const ORIGENS = [self::ORIGEM_MANUAL, self::ORIGEM_REGRA];

    public const CRITICIDADE_VENCIDA = 'vencida';
    public const CRITICIDADE_CRITICA = 'critica';
    public const CRITICIDADE_ATENCAO = 'atencao';
    public const CRITICIDADE_NORMAL = 'normal';
    public const CRITICIDADE_NENHUMA = 'nenhuma';

    /**
     * Obrigacao aberta que NAO TEM prazo (NOJUR-1) -- a de natureza continua.
     *
     * Palavra emprestada da notificacao extrajudicial
     * (`NotificacaoExtrajudicial::PRAZO_SEM_PRAZO`), que ja chama isto assim na
     * situacao de prazo dela: e o mesmo fato ("nao ha data") em outro modulo, e
     * dois nomes para ele so fariam o usuario aprender duas vezes.
     *
     * Nao se confunde com `nenhuma`, que e o oposto: a obrigacao ENCERRADA, que
     * tinha prazo e nao tem mais urgencia. Uma nunca vai vencer; a outra ja
     * passou.
     */
    public const CRITICIDADE_SEM_PRAZO = 'sem_prazo';

    public const CRITICIDADES = [
        self::CRITICIDADE_VENCIDA,
        self::CRITICIDADE_CRITICA,
        self::CRITICIDADE_ATENCAO,
        self::CRITICIDADE_NORMAL,
        self::CRITICIDADE_SEM_PRAZO,
        self::CRITICIDADE_NENHUMA,
    ];

    /** Fronteiras (em dias ate o vencimento) entre os degraus de criticidade. */
    public const DIAS_CRITICA = 5;
    public const DIAS_ATENCAO = 30;

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'tipo',
        'titulo',
        'descricao',
        'data_limite',
        'responsavel_id',
        'status',
        'recorrencia',
        'competencia',
        'regra_origem_id',
        'administracao_id',
        'ato_id',
        'concluida_em',
        'concluida_por',
        'cancelada_em',
        'cancelada_por',
        'motivo_cancelamento',
        'alertas_dias',
        'origem',
    ];

    /** Espelha os defaults do banco para o objeto recem-instanciado nao mentir. */
    protected $attributes = [
        'status' => self::STATUS_PENDENTE,
        'recorrencia' => self::RECORRENCIA_NENHUMA,
        'origem' => self::ORIGEM_MANUAL,
    ];

    protected $casts = [
        'data_limite' => 'date',
        'concluida_em' => 'datetime',
        'cancelada_em' => 'datetime',
        'alertas_dias' => 'array',
    ];

    /** Derivada em tempo de leitura -- o front recebe pronta na listagem. */
    protected $appends = ['criticidade'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    public function regraOrigem(): BelongsTo
    {
        return $this->belongsTo(RegraSocietaria::class, 'regra_origem_id');
    }

    /** So em `renovacao_mandato`: a administracao cujo prazo esta acabando. */
    public function administracao(): BelongsTo
    {
        return $this->belongsTo(AdministracaoSocietaria::class, 'administracao_id');
    }

    /** O ato que cumpriu a obrigacao (vinculado na conclusao). */
    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
    }

    public function concluidaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'concluida_por');
    }

    public function canceladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelada_por');
    }

    public function checklist(): HasMany
    {
        return $this->hasMany(ObrigacaoChecklistItem::class, 'obrigacao_id')
            ->orderBy('ordem')
            ->orderBy('id');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(ObrigacaoDocumento::class, 'obrigacao_id');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(ObrigacaoEvento::class, 'obrigacao_id');
    }

    /** Pendente ou em andamento -- o que ainda cobra alguma coisa de alguem. */
    public function scopeAbertas(Builder $query): Builder
    {
        return $query->whereIn('status', self::STATUS_ABERTOS);
    }

    public function estaAberta(): bool
    {
        return in_array($this->status, self::STATUS_ABERTOS, true);
    }

    public function estaConcluida(): bool
    {
        return $this->status === self::STATUS_CONCLUIDA;
    }

    public function estaCancelada(): bool
    {
        return $this->status === self::STATUS_CANCELADA;
    }

    /**
     * Criticidade DERIVADA de `data_limite` + `status` -- nunca coluna.
     * Persistir significaria um job diario so para envelhecer linhas, e uma
     * janela em que o banco mente sobre o proprio prazo.
     *
     * Usa Carbon::today() (nao now()) para comparar dia com dia: uma obrigacao
     * que vence hoje as 00:00 nao pode aparecer como vencida.
     *
     * Devolve `null` -- nao `normal` -- quando a linha veio de uma projecao
     * parcial sem `status` ou `data_limite`: sem esses dois nao ha criticidade
     * que se possa derivar, e responder o degrau mais tranquilo seria mentir
     * em silencio justamente sobre o que a tela pinta de vermelho.
     */
    public function getCriticidadeAttribute(): ?string
    {
        if (! array_key_exists('status', $this->attributes)
            || ! array_key_exists('data_limite', $this->attributes)) {
            return null;
        }

        if ($this->estaConcluida() || $this->estaCancelada()) {
            return self::CRITICIDADE_NENHUMA;
        }

        // Aberta e sem data: nao ha prazo para classificar. Devolvia `normal`,
        // que era duplamente errado -- prometia um prazo folgado onde nao ha
        // prazo nenhum, e discordava do filtro SQL (`data_limite > hoje+30`,
        // que NULL nunca satisfaz), deixando a obrigacao visivel no resumo e
        // invisivel na lista filtrada pelo mesmo degrau.
        if ($this->data_limite === null) {
            return self::CRITICIDADE_SEM_PRAZO;
        }

        $hoje = Carbon::today();
        $limite = $this->data_limite->copy()->startOfDay();

        if ($limite->lt($hoje)) {
            return self::CRITICIDADE_VENCIDA;
        }

        $dias = (int) $hoje->diffInDays($limite);

        if ($dias <= self::DIAS_CRITICA) {
            return self::CRITICIDADE_CRITICA;
        }

        if ($dias <= self::DIAS_ATENCAO) {
            return self::CRITICIDADE_ATENCAO;
        }

        return self::CRITICIDADE_NORMAL;
    }

    /**
     * Cascata de limiares de alerta: override da obrigacao, senao a regra que a
     * gerou, senao o padrao da plataforma. Sempre inteiros do maior para o menor.
     */
    public function alertasEfetivos(): array
    {
        if (! empty($this->alertas_dias)) {
            return RegraSocietaria::normalizarAlertas($this->alertas_dias);
        }

        $regra = $this->regra_origem_id ? $this->regraOrigem : null;

        if ($regra && ! empty($regra->alertas_dias)) {
            return $regra->alertasEfetivos();
        }

        return RegraSocietaria::normalizarAlertas(config('societario.alertas_padrao', []));
    }

    /** Porta unica para a trilha append-only da obrigacao. */
    public function registrarEvento(
        string $tipoEvento,
        ?User $user = null,
        ?string $descricao = null,
        ?array $dados = null
    ): ObrigacaoEvento {
        return ObrigacaoEvento::registrar($this, $user, $tipoEvento, $descricao, $dados);
    }
}
