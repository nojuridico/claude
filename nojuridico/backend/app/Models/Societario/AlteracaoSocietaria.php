<?php

namespace App\Models\Societario;

use App\Models\Empresa;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O que o ato muda, em forma estruturada. `dados_depois` e o contrato lido pelo
 * aplicador na validacao (e escrito pela IA na fatia C); o formato por tipo esta
 * na spec. Quadro societario e administracao carregam sempre a LISTA COMPLETA
 * vigente apos o ato, nao o delta.
 */
class AlteracaoSocietaria extends Model
{
    use Auditable;

    protected $table = 'alteracoes_societarias';

    public const TIPO_ENDERECO = 'endereco';
    public const TIPO_CAPITAL = 'capital';
    public const TIPO_QUADRO_SOCIETARIO = 'quadro_societario';
    public const TIPO_ADMINISTRACAO = 'administracao';
    public const TIPO_OBJETO_SOCIAL = 'objeto_social';
    public const TIPO_RAZAO_SOCIAL = 'razao_social';
    public const TIPO_NOME_FANTASIA = 'nome_fantasia';
    public const TIPO_OUTRO = 'outro';

    public const TIPOS = [
        self::TIPO_ENDERECO,
        self::TIPO_CAPITAL,
        self::TIPO_QUADRO_SOCIETARIO,
        self::TIPO_ADMINISTRACAO,
        self::TIPO_OBJETO_SOCIAL,
        self::TIPO_RAZAO_SOCIAL,
        self::TIPO_NOME_FANTASIA,
        self::TIPO_OUTRO,
    ];

    /**
     * Ordem FIXA de aplicacao na validacao (spec, secao 15): identidade antes de
     * endereco, endereco antes de capital, e o quadro depois de tudo -- o
     * calculo de participacao depende do capital ja atualizado.
     */
    public const ORDEM_APLICACAO = [
        self::TIPO_RAZAO_SOCIAL,
        self::TIPO_NOME_FANTASIA,
        self::TIPO_ENDERECO,
        self::TIPO_OBJETO_SOCIAL,
        self::TIPO_CAPITAL,
        self::TIPO_QUADRO_SOCIETARIO,
        self::TIPO_ADMINISTRACAO,
    ];

    public const ORIGEM_MANUAL = 'manual';
    public const ORIGEM_IA = 'ia';

    public const ORIGENS = [self::ORIGEM_MANUAL, self::ORIGEM_IA];

    protected $fillable = [
        'empresa_id',
        'ato_id',
        'tipo',
        'dados_antes',
        'dados_depois',
        'aplicada_em',
        'origem',
    ];

    protected $attributes = [
        'origem' => self::ORIGEM_MANUAL,
    ];

    protected $casts = [
        'dados_antes' => 'array',
        'dados_depois' => 'array',
        'aplicada_em' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ato(): BelongsTo
    {
        return $this->belongsTo(AtoSocietario::class, 'ato_id');
    }

    public function foiAplicada(): bool
    {
        return $this->aplicada_em !== null;
    }
}
