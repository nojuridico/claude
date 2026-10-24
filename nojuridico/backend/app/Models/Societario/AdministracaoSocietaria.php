<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\Parte;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Registro temporal da administracao. Mesma regra do quadro societario, com uma
 * excecao proposital: mandato com prazo pode ter `data_fim` PREVISTA convivendo
 * com `status = vigente`, ate ser encerrado por ato ou pela data.
 */
class AdministracaoSocietaria extends Model
{
    use Auditable;

    protected $table = 'administracoes_societarias';

    public const CARGO_ADMINISTRADOR = 'administrador';
    public const CARGO_DIRETOR = 'diretor';
    public const CARGO_DIRETOR_PRESIDENTE = 'diretor_presidente';
    public const CARGO_CONSELHEIRO = 'conselheiro';
    public const CARGO_PRESIDENTE_CONSELHO = 'presidente_conselho';
    public const CARGO_PROCURADOR = 'procurador';
    public const CARGO_OUTRO = 'outro';

    public const CARGOS = [
        self::CARGO_ADMINISTRADOR,
        self::CARGO_DIRETOR,
        self::CARGO_DIRETOR_PRESIDENTE,
        self::CARGO_CONSELHEIRO,
        self::CARGO_PRESIDENTE_CONSELHO,
        self::CARGO_PROCURADOR,
        self::CARGO_OUTRO,
    ];

    public const REPRESENTACAO_ISOLADA = 'isolada';
    public const REPRESENTACAO_CONJUNTA = 'conjunta';
    public const REPRESENTACAO_CONJUNTA_COM_PROCURADOR = 'conjunta_com_procurador';
    public const REPRESENTACAO_OUTRA = 'outra';

    public const FORMAS_REPRESENTACAO = [
        self::REPRESENTACAO_ISOLADA,
        self::REPRESENTACAO_CONJUNTA,
        self::REPRESENTACAO_CONJUNTA_COM_PROCURADOR,
        self::REPRESENTACAO_OUTRA,
    ];

    public const STATUS_VIGENTE = 'vigente';
    public const STATUS_ENCERRADA = 'encerrada';

    public const STATUS = [self::STATUS_VIGENTE, self::STATUS_ENCERRADA];

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'pessoa_parte_id',
        'cargo',
        'cargo_descricao',
        'data_nomeacao',
        'data_inicio',
        'data_fim',
        'mandato_indeterminado',
        'forma_representacao',
        'poderes',
        'restricoes',
        'ato_nomeacao_id',
        'ato_destituicao_id',
        'status',
    ];

    protected $attributes = [
        'mandato_indeterminado' => true,
        'status' => self::STATUS_VIGENTE,
    ];

    protected $casts = [
        'data_nomeacao' => 'date',
        'data_inicio' => 'date',
        'data_fim' => 'date',
        'mandato_indeterminado' => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(Parte::class, 'pessoa_parte_id');
    }

    public function atoNomeacao(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_nomeacao_id');
    }

    public function atoDestituicao(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_destituicao_id');
    }

    /**
     * As obrigacoes de renovacao de mandato geradas para esta administracao --
     * o vinculo que impede o motor de criar uma segunda para o mesmo mandato.
     */
    public function obrigacoesRenovacao(): HasMany
    {
        return $this->hasMany(ObrigacaoSocietaria::class, 'administracao_id');
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VIGENTE);
    }

    public function scopeHistorico(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ENCERRADA);
    }

    public function estaVigente(): bool
    {
        return $this->status === self::STATUS_VIGENTE;
    }

    /** Rotulo do cargo, respeitando a descricao livre de `outro`. */
    public function getCargoRotuloAttribute(): string
    {
        if ($this->cargo === self::CARGO_OUTRO && $this->cargo_descricao) {
            return $this->cargo_descricao;
        }

        return $this->cargo;
    }
}
