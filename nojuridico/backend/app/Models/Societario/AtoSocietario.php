<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O ato e a unidade de mudanca societaria. A fonte oficial da situacao da
 * sociedade e o ultimo ato REGISTRADO E VALIDADO -- nunca a ultima minuta.
 */
class AtoSocietario extends Model
{
    use Auditable;

    protected $table = 'atos_societarios';

    public const TIPO_CONSTITUICAO = 'constituicao';
    public const TIPO_ALTERACAO_CONTRATUAL = 'alteracao_contratual';
    public const TIPO_ATA_REUNIAO = 'ata_reuniao';
    public const TIPO_ASSEMBLEIA = 'assembleia';
    public const TIPO_AUMENTO_CAPITAL = 'aumento_capital';
    public const TIPO_REDUCAO_CAPITAL = 'reducao_capital';
    public const TIPO_CESSAO_QUOTAS = 'cessao_quotas';
    public const TIPO_NOMEACAO_DESTITUICAO = 'nomeacao_destituicao';
    public const TIPO_TRANSFORMACAO = 'transformacao';
    public const TIPO_INCORPORACAO = 'incorporacao';
    public const TIPO_FUSAO = 'fusao';
    public const TIPO_CISAO = 'cisao';
    public const TIPO_DISSOLUCAO = 'dissolucao';
    public const TIPO_DISTRIBUICAO_LUCROS = 'distribuicao_lucros';
    public const TIPO_APROVACAO_CONTAS = 'aprovacao_contas';
    public const TIPO_OUTRO = 'outro';

    public const TIPOS = [
        self::TIPO_CONSTITUICAO,
        self::TIPO_ALTERACAO_CONTRATUAL,
        self::TIPO_ATA_REUNIAO,
        self::TIPO_ASSEMBLEIA,
        self::TIPO_AUMENTO_CAPITAL,
        self::TIPO_REDUCAO_CAPITAL,
        self::TIPO_CESSAO_QUOTAS,
        self::TIPO_NOMEACAO_DESTITUICAO,
        self::TIPO_TRANSFORMACAO,
        self::TIPO_INCORPORACAO,
        self::TIPO_FUSAO,
        self::TIPO_CISAO,
        self::TIPO_DISSOLUCAO,
        self::TIPO_DISTRIBUICAO_LUCROS,
        self::TIPO_APROVACAO_CONTAS,
        self::TIPO_OUTRO,
    ];

    /**
     * Tipos que alteram o contrato social -- so estes geram versao nova ao ser
     * validados. Uma ata de aprovacao de contas conclui sem criar V(n+1).
     */
    public const TIPOS_QUE_GERAM_VERSAO = [
        self::TIPO_CONSTITUICAO,
        self::TIPO_ALTERACAO_CONTRATUAL,
        self::TIPO_TRANSFORMACAO,
        self::TIPO_INCORPORACAO,
        self::TIPO_FUSAO,
        self::TIPO_CISAO,
    ];

    public const STATUS_RASCUNHO = 'rascunho';
    public const STATUS_EM_PREPARACAO = 'em_preparacao';
    public const STATUS_EM_REVISAO = 'em_revisao';
    public const STATUS_AGUARDANDO_ASSINATURA = 'aguardando_assinatura';
    public const STATUS_ASSINADO = 'assinado';
    public const STATUS_AGUARDANDO_REGISTRO = 'aguardando_registro';
    public const STATUS_REGISTRADO = 'registrado';
    public const STATUS_CONCLUIDO = 'concluido';
    public const STATUS_CANCELADO = 'cancelado';

    /**
     * A ORDEM importa: o workflow so anda para o proximo estado ou volta para o
     * anterior. `cancelado` fica fora da linha -- e alcancavel de qualquer
     * estado, exceto `concluido`.
     */
    public const STATUS = [
        self::STATUS_RASCUNHO,
        self::STATUS_EM_PREPARACAO,
        self::STATUS_EM_REVISAO,
        self::STATUS_AGUARDANDO_ASSINATURA,
        self::STATUS_ASSINADO,
        self::STATUS_AGUARDANDO_REGISTRO,
        self::STATUS_REGISTRADO,
        self::STATUS_CONCLUIDO,
        self::STATUS_CANCELADO,
    ];

    /** Os 8 estados da linha do workflow, sem o `cancelado`. */
    public const STATUS_FLUXO = [
        self::STATUS_RASCUNHO,
        self::STATUS_EM_PREPARACAO,
        self::STATUS_EM_REVISAO,
        self::STATUS_AGUARDANDO_ASSINATURA,
        self::STATUS_ASSINADO,
        self::STATUS_AGUARDANDO_REGISTRO,
        self::STATUS_REGISTRADO,
        self::STATUS_CONCLUIDO,
    ];

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'tipo_ato',
        'numero',
        'ordem',
        'titulo',
        'descricao',
        'data_assinatura',
        'data_registro',
        'orgao_registro',
        'protocolo',
        'status',
        'versao_base_id',
        'versao_resultante_id',
        'criado_por',
        'validado_por',
        'validado_em',
        'cancelado_em',
        'cancelado_por',
        'motivo_cancelamento',
    ];

    /** Espelha os defaults do banco para o objeto recem-instanciado nao mentir. */
    protected $attributes = [
        'status' => self::STATUS_RASCUNHO,
    ];

    protected $casts = [
        'ordem' => 'integer',
        'data_assinatura' => 'date',
        'data_registro' => 'date',
        'validado_em' => 'datetime',
        'cancelado_em' => 'datetime',
    ];

    /**
     * `numero` sequencial por empresa e `ordem` sequencial dentro da sociedade,
     * ambos no creating -- mesmo desenho de Procuracao::codigo_controle.
     *
     * Corrida: duas criacoes simultaneas na mesma empresa leem o mesmo count e
     * tentam o mesmo numero. Os unique (empresa_id, numero) e (sociedade_id,
     * ordem) transformam isso em erro visivel em vez de duplicata silenciosa.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $ato) {
            if (empty($ato->numero)) {
                $ano = now()->year;
                $ultimoSeq = static::where('empresa_id', $ato->empresa_id)
                    ->where('numero', 'LIKE', "ATO-{$ano}-%")
                    ->count();
                $ato->numero = sprintf('ATO-%d-%04d', $ano, $ultimoSeq + 1);
            }

            if (empty($ato->ordem)) {
                $ato->ordem = ((int) static::where('sociedade_id', $ato->sociedade_id)->max('ordem')) + 1;
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    public function versaoBase(): BelongsTo
    {
        return $this->belongsTo(VersaoSocietaria::class, 'versao_base_id');
    }

    public function versaoResultante(): BelongsTo
    {
        return $this->belongsTo(VersaoSocietaria::class, 'versao_resultante_id');
    }

    public function criador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'criado_por');
    }

    public function validador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validado_por');
    }

    public function canceladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelado_por');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(AtoDocumento::class, 'ato_id');
    }

    /** As conferências do registrado x minuta deste ato (C3, §14) -- a mais recente é o aviso vigente. */
    public function conferencias(): HasMany
    {
        return $this->hasMany(AtoConferencia::class, 'ato_id');
    }

    public function alteracoes(): HasMany
    {
        return $this->hasMany(AlteracaoSocietaria::class, 'ato_id');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(AtoEvento::class, 'ato_id');
    }

    public function participacoesOriginadas(): HasMany
    {
        return $this->hasMany(ParticipacaoSocietaria::class, 'ato_origem_id');
    }

    public function administracoesOriginadas(): HasMany
    {
        return $this->hasMany(AdministracaoSocietaria::class, 'ato_nomeacao_id');
    }

    public function scopeEmAndamento(Builder $query): Builder
    {
        return $query->whereNotIn('status', [self::STATUS_CONCLUIDO, self::STATUS_CANCELADO]);
    }

    public function estaConcluido(): bool
    {
        return $this->status === self::STATUS_CONCLUIDO;
    }

    public function estaCancelado(): bool
    {
        return $this->status === self::STATUS_CANCELADO;
    }

    public function geraVersao(): bool
    {
        return in_array($this->tipo_ato, self::TIPOS_QUE_GERAM_VERSAO, true);
    }

    /** Porta unica para a trilha append-only do ato. */
    public function registrarEvento(
        string $tipoEvento,
        ?User $user = null,
        ?string $de = null,
        ?string $para = null,
        ?string $descricao = null,
        ?array $dados = null
    ): AtoEvento {
        return AtoEvento::registrar($this, $user, $tipoEvento, $de, $para, $descricao, $dados);
    }
}
