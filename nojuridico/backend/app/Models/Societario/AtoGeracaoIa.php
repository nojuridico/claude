<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma proposta da IA -- nunca um fato societario.
 *
 * A linha guarda a instrucao, a versao que serviu de base, a resposta como o
 * modelo devolveu e o consumo de IA correspondente (criterio 9). O que ela NAO
 * guarda, de proposito: participacao, capital, administracao ou versao. Isso
 * so nasce da validacao humana do ato registrado, pela fatia A.
 *
 * Tres estados:
 * - `invalida`: a resposta nao passou no contrato de `dados_depois` da fatia A
 *   (JSON quebrado, tipo inexistente, campo fora do contrato). A linha existe
 *   mesmo assim, para auditoria -- a chamada foi paga.
 * - `valida`: a proposta passou e esta pronta para a revisao humana.
 * - `aprovada`: um humano aprovou; o ato, as alteracoes `origem = ia` e a
 *   minuta existem e estao apontados por `ato_id`.
 */
class AtoGeracaoIa extends Model
{
    use Auditable;

    protected $table = 'ato_geracoes_ia';

    public const STATUS_VALIDA = 'valida';
    public const STATUS_INVALIDA = 'invalida';
    public const STATUS_APROVADA = 'aprovada';

    public const STATUS = [self::STATUS_VALIDA, self::STATUS_INVALIDA, self::STATUS_APROVADA];

    /** O texto do contrato vigente saiu da extracao local, de graca. */
    public const BASE_TEXTO_EXTRAIDO = 'texto_extraido';

    /**
     * A extracao local nao devolveu texto (PDF escaneado, o caso comum em
     * junta comercial) e o proprio arquivo registrado foi ao modelo na MESMA
     * chamada da geracao. Uma chamada, nao duas.
     */
    public const BASE_DOCUMENTO_ENVIADO = 'documento_enviado';

    /** Nao ha documento registrado: so o retrato estruturado foi ao modelo. */
    public const BASE_SOMENTE_ESTRUTURADO = 'somente_estruturado';

    protected $fillable = [
        'empresa_id',
        'sociedade_id',
        'ato_id',
        'versao_base_id',
        'acao',
        'tipo_documento',
        'instrucao',
        'deliberacao',
        'status',
        'modelo',
        'base_documental',
        'resposta_crua',
        'alteracoes',
        'minuta_html',
        'pendencias',
        'erros',
        'ia_consumo_id',
        'gerada_por',
        'aprovada_em',
        'aprovada_por',
        'regenerada_de_id',
    ];

    protected $attributes = [
        'status' => self::STATUS_INVALIDA,
    ];

    protected $casts = [
        'deliberacao' => 'array',
        'alteracoes' => 'array',
        'pendencias' => 'array',
        'erros' => 'array',
        'aprovada_em' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sociedade(): BelongsTo
    {
        return $this->belongsTo(Sociedade::class);
    }

    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
    }

    public function versaoBase(): BelongsTo
    {
        return $this->belongsTo(VersaoSocietaria::class, 'versao_base_id');
    }

    public function consumo(): BelongsTo
    {
        return $this->belongsTo(IaConsumo::class, 'ia_consumo_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gerada_por');
    }

    public function aprovador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprovada_por');
    }

    /** A geracao anterior, quando esta nasceu de um "Regenerar". */
    public function regeneradaDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'regenerada_de_id');
    }

    public function estaValida(): bool
    {
        return $this->status === self::STATUS_VALIDA;
    }

    public function foiAprovada(): bool
    {
        return $this->status === self::STATUS_APROVADA;
    }
}
