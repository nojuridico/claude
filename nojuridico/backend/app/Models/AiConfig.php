<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiConfig extends Model
{
    protected $fillable = [
        'empresa_id',
        'provider',
        'model',
        'api_key',
        'api_url',
        'ativo',
        'max_tokens',
        'temperature',
        'config_extra',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'temperature' => 'float',
        'config_extra' => 'array',
    ];

    protected $hidden = [
        'api_key',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * A configuracao da plataforma. Uma so, para todos.
     *
     * Substitui `ativaPara($empresaId)`, que filtrava por empresa exata e sem
     * fallback — o que deixava 3 das 9 empresas sem IA nenhuma.
     */
    public static function daPlataforma(): ?self
    {
        return static::whereNull('empresa_id')->where('ativo', true)->orderBy('id')->first();
    }

    /**
     * A configuracao que esta empresa usa de fato, pela origem escolhida.
     *
     * `propria` devolve a config ativa da empresa — ou `null`, se ela nao
     * tiver nenhuma. Nao ha fallback para a plataforma aqui, e isso e
     * deliberado: com origem `propria` o `IaExecutor` nao debita credito, e
     * cair na chave da plataforma faria a NoJuridico pagar a OpenAI sem
     * cobrar de ninguem. Melhor a IA dessa empresa parar e avisar (a tela
     * Configuracoes > IA existe justamente para arrumar isso).
     *
     * `plataforma` (o default) devolve sempre a config da plataforma, mesmo
     * que a empresa tenha chave propria cadastrada: chave cadastrada nao e
     * escolha de origem.
     */
    public static function paraEmpresa(?int $empresaId): ?self
    {
        if ($empresaId !== null && Empresa::iaOrigemDe($empresaId) === Empresa::IA_PROPRIA) {
            return static::where('empresa_id', $empresaId)
                ->where('ativo', true)
                ->orderByDesc('id')
                ->first();
        }

        return static::daPlataforma();
    }
}
