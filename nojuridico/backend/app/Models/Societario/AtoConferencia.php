<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\User;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O resultado de uma conferencia do documento registrado contra a minuta
 * aprovada (C3, §14) -- nunca um fato societario.
 *
 * Assim como `AtoGeracaoIa` (Tarefa 3), esta linha guarda o que a IA
 * ENCONTROU (resumo, divergencias) e o consumo de IA que a produziu. O que
 * ela NAO guarda, de proposito, e o que ela nunca muda: `status` do ato,
 * versao societaria, quadro, capital ou administracao. A conferencia informa
 * quem vai validar o registro (fatia A) -- ela nao bloqueia nem autoriza.
 *
 * Dois estados:
 * - `invalida`: a resposta nao trouxe o JSON no formato exigido. A linha
 *   existe mesmo assim, para auditoria -- a chamada foi paga.
 * - `valida`: a comparacao terminou e esta pronta para a tela de validacao
 *   mostrar como aviso.
 */
class AtoConferencia extends Model
{
    use Auditable;

    protected $table = 'ato_conferencias';

    public const STATUS_VALIDA = 'valida';
    public const STATUS_INVALIDA = 'invalida';

    public const STATUS = [self::STATUS_VALIDA, self::STATUS_INVALIDA];

    /** O texto deste papel saiu da extracao local, de graca. */
    public const BASE_TEXTO_EXTRAIDO = 'texto_extraido';

    /**
     * A extracao local nao devolveu texto (PDF escaneado, o caso comum do
     * documento registrado na junta comercial) e o proprio arquivo foi ao
     * modelo na MESMA chamada da conferencia.
     */
    public const BASE_DOCUMENTO_ENVIADO = 'documento_enviado';

    /**
     * A base estruturada nao tem valor para este campo, entao qualquer coisa
     * que o documento diga "divergiria" dele. E ausencia de dado NOSSO, nao
     * divergencia do orgao de registro -- vai para `diferencas_ignoradas`.
     */
    public const MOTIVO_CAMPO_SEM_BASE = 'campo_sem_base';

    /**
     * A diferenca natural entre uma MINUTA completa e um DOCUMENTO DE
     * ALTERACAO, que reproduz so as clausulas alteradas e fecha com "as
     * demais clausulas permanecem inalteradas". E a forma normal do
     * documento, nao clausula que sumiu.
     */
    public const MOTIVO_DIFERENCA_DE_ALTERACAO = 'documento_de_alteracao';

    protected $fillable = [
        'empresa_id',
        'ato_id',
        'status',
        'modelo',
        'base_minuta',
        'base_registrado',
        'resposta_crua',
        'resumo',
        'divergencias_texto',
        'divergencias_estruturadas',
        'diferencas_ignoradas',
        'erros',
        'ia_consumo_id',
        'conferida_por',
    ];

    protected $attributes = [
        'status' => self::STATUS_INVALIDA,
    ];

    protected $casts = [
        'divergencias_texto' => 'array',
        'divergencias_estruturadas' => 'array',
        'diferencas_ignoradas' => 'array',
        'erros' => 'array',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
    }

    public function consumo(): BelongsTo
    {
        return $this->belongsTo(IaConsumo::class, 'ia_consumo_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conferida_por');
    }

    public function estaValida(): bool
    {
        return $this->status === self::STATUS_VALIDA;
    }

    /** Ha divergencia estruturada relevante -- a tela de validacao usa isso para o aviso (criterio 12). */
    public function temDivergenciaEstruturada(): bool
    {
        return !empty($this->divergencias_estruturadas);
    }
}
