<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\Auditable;

class Certidao extends Model
{
    use Auditable;

    protected $table = 'certidoes';

    protected $fillable = [
        'empresa_id',
        'parte_id',
        'nome',
        'categoria',
        'categoria_id',
        'orgao_emissor',
        'nome_envolvidos',
        'data_emissao',
        'data_vencimento',
        'vencimento_estimado',
        'certidao_obrigatoria',
        'certidao_ativa_monitoramento',
        'anexo',
        'hash_arquivo',
        'tamanho_bytes',
        'possui_apontamentos_pendencias',
        // C2/C3 da spec de certidoes v3.
        'resultado',
        'substituida_por_id',
        'ativa',
    ];

    protected $casts = [
        'data_emissao' => 'date',
        'data_vencimento' => 'date',
        'vencimento_estimado' => 'boolean',
        'certidao_obrigatoria' => 'boolean',
        'certidao_ativa_monitoramento' => 'boolean',
        'possui_apontamentos_pendencias' => 'boolean',
        'ativa' => 'boolean',
    ];

    /**
     * `titular`, `tipo` e `situacao` saem calculados -- a API nao muda para
     * quem so olha o JSON, mas todo lugar que serializa a certidao (index,
     * show, store, update, relatorio) passa a trazer os tres sem cada
     * controller lembrar de incluir.
     */
    protected $appends = ['titular', 'tipo', 'situacao'];

    /**
     * Empresa dona da certidão
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Apontamentos da certidão
     */
    public function apontamentos(): HasMany
    {
        return $this->hasMany(CertidaoApontamento::class, 'certidao_id');
    }

    /**
     * Categoria da certidão
     */
    public function categoriaRelation(): BelongsTo
    {
        return $this->belongsTo(CertidaoCategoria::class, 'categoria_id');
    }

    /**
     * O TITULAR da certidão (D1) -- a Parte a quem ela se refere. Nome curto
     * e proposital: evita colidir com o acessor `titular` (abaixo), que e o
     * formato resumido que a tela consome.
     */
    public function parte(): BelongsTo
    {
        return $this->belongsTo(Parte::class, 'parte_id');
    }

    /**
     * `titular: {id, nome, documento, tipo} | null` -- o formato que a API
     * promete (tabela da spec de certidoes v2). `nomeExibicao()` já resolve
     * PF/PJ certo (ver `Parte::nomeExibicao`); aqui só embrulha.
     */
    public function getTitularAttribute(): ?array
    {
        $parte = $this->relationLoaded('parte') ? $this->getRelation('parte') : $this->parte()->first();

        if (!$parte) {
            return null;
        }

        return [
            'id' => $parte->id,
            'nome' => $parte->nomeExibicao(),
            'documento' => $parte->documento,
            'tipo' => $parte->tipo,
        ];
    }

    /**
     * A certidao que SUBSTITUIU esta (C3) -- nulo enquanto esta certidao e a
     * vigente do seu titular+tipo. `nullOnDelete`: apagar a substituta nunca
     * pode arrastar a substituida de volta ao limbo.
     */
    public function substituidaPor(): BelongsTo
    {
        return $this->belongsTo(Certidao::class, 'substituida_por_id');
    }

    /**
     * `tipo: {id, nome, esfera, exigida, ordem} | null` -- C1: o tipo do
     * catalogo (mesma tabela/id de `categoriaRelation`, so que com o formato
     * curto que painel/matriz/dossie usam).
     */
    public function getTipoAttribute(): ?array
    {
        $categoria = $this->relationLoaded('categoriaRelation')
            ? $this->getRelation('categoriaRelation')
            : $this->categoriaRelation()->first();

        if (!$categoria) {
            return null;
        }

        return [
            'id' => $categoria->id,
            'nome' => $categoria->nome,
            'esfera' => $categoria->esfera,
            'exigida' => (bool) $categoria->exigida,
            'ordem' => $categoria->ordem,
        ];
    }

    /**
     * `situacao` (C4): 'vencida'|'vencendo'|'valida', calculada em PHP a
     * partir de hoje -- nunca gravada. Vale tanto para a vigente quanto para
     * uma substituida (e so uma leitura da data, sem julgar se esta ainda
     * conta para a regularidade -- isso e `SituacaoCertidoes::regularidadeEmpresa`).
     */
    public function getSituacaoAttribute(): string
    {
        $categoria = $this->relationLoaded('categoriaRelation')
            ? $this->getRelation('categoriaRelation')
            : ($this->categoria_id ? $this->categoriaRelation()->first() : null);

        return (new \App\Services\Certidoes\SituacaoCertidoes())
            ->situacaoData($this->data_vencimento, $categoria?->aviso_vencimento_dias);
    }

    /**
     * Verifica se a certidão está vencida
     */
    public function isVencida(): bool
    {
        if (!$this->data_vencimento) {
            return false;
        }
        return $this->data_vencimento->isPast();
    }

    /**
     * Verifica se a certidão está próxima do vencimento (5 dias)
     */
    public function isProximaVencimento(): bool
    {
        if (!$this->data_vencimento) {
            return false;
        }
        return $this->data_vencimento->isBetween(now(), now()->addDays(5));
    }
}
