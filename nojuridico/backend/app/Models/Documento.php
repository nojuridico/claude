<?php

namespace App\Models;

use App\Models\Concerns\RespeitaPastaSigilosa;
use App\Models\Concerns\TemTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Traits\Auditable;

class Documento extends Model
{
    /**
     * Aviso no sino quando o documento termina de ser assinado -- aqui, na
     * transicao de status, para valer igual em todos os caminhos que marcam
     * `assinado` (webhooks e sincronizacoes). Ver DocumentoAssinadoAvisoService.
     */
    protected static function booted(): void
    {
        static::updated(function (Documento $documento) {
            if ($documento->wasChanged('status') && $documento->status === self::STATUS_ASSINADO) {
                \App\Services\DocumentoAssinadoAvisoService::avisar($documento);
            }
        });
    }

    use RespeitaPastaSigilosa;
    use TemTags;

    use Auditable;
    protected $fillable = [
        'empresa_id',
        'pasta_id',
        'modelo_id',
        'dados_preenchidos',
        'parent_id',
        'titulo',
        'descricao',
        'status',
        'tipo_arquivo',
        'arquivo_path',
        'conteudo_html',
        'tamanho_arquivo',
        'is_externo',
        'valor_contrato',
        'financeiro_direcao',
        'financeiro_status',
        'financeiro_liquidado_em',
        'indice_reajuste',
        'prazo_meses',
        'tipo_operacao',
        'data_vencimento',
        'obrigacoes',
        'possui_clausula_sensivel',
        'notas_clausula_sensivel',
        'risco_ativo',
        'risco_texto',
        'versao',
        'created_by',
    ];

    protected $casts = [
        'is_externo' => 'boolean',
        'possui_clausula_sensivel' => 'boolean',
        'risco_ativo' => 'boolean',
        'valor_contrato' => 'decimal:2',
        'data_vencimento' => 'date',
        'financeiro_liquidado_em' => 'date',
        'dados_preenchidos' => 'array',
    ];

    protected $appends = [
        'financeiro_vencido',
    ];

    // Status disponíveis
    public const STATUS_RASCUNHO = 'rascunho';
    public const STATUS_EM_REVISAO = 'em_revisao';
    public const STATUS_REVISADO = 'revisado';
    public const STATUS_ENVIADO_ASSINATURA = 'enviado_assinatura';
    public const STATUS_ASSINADO = 'assinado';
    public const STATUS_EM_EXECUCAO = 'em_execucao';
    public const STATUS_FINALIZADO = 'finalizado';
    public const STATUS_RESCINDIDO = 'rescindido';
    public const STATUS_CANCELADO = 'cancelado';
    public const STATUS_EXPIRADO = 'expirado';

    public static function getStatusOptions(): array
    {
        return [
            self::STATUS_RASCUNHO => 'Rascunho',
            self::STATUS_EM_REVISAO => 'Em Revisão',
            self::STATUS_REVISADO => 'Revisado',
            self::STATUS_ENVIADO_ASSINATURA => 'Enviado p/ Assinatura',
            self::STATUS_ASSINADO => 'Assinado',
            self::STATUS_EM_EXECUCAO => 'Em Execução',
            self::STATUS_FINALIZADO => 'Finalizado',
            self::STATUS_RESCINDIDO => 'Rescindido',
            self::STATUS_CANCELADO => 'Cancelado',
            self::STATUS_EXPIRADO => 'Expirado',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function pasta(): BelongsTo
    {
        return $this->belongsTo(Pasta::class);
    }

    public function modelo(): BelongsTo
    {
        return $this->belongsTo(Modelo::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Documento::class, 'parent_id');
    }

    public function aditivos(): HasMany
    {
        return $this->hasMany(Documento::class, 'parent_id');
    }

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function partes(): HasMany
    {
        // orderBy('id') -- sem isso a ordem depende do plano de execucao do
        // banco (M4, revisao da Tarefa 1): irrelevante pra ancoragem por
        // papel do DocuSign (usa o "papel" gravado, nao a posicao), mas
        // afeta o fallback numerico legado e a ordem exibida/enviada ao
        // ClickSign/ZapSign -- a ordem de insercao (id crescente) e o
        // padrao mais previsivel.
        return $this->hasMany(DocumentoParte::class)->orderBy('id');
    }

    public function valores(): HasMany
    {
        return $this->hasMany(DocumentoValor::class);
    }

    public function historicos(): HasMany
    {
        return $this->hasMany(DocumentoHistorico::class)->orderByDesc('created_at');
    }

    public function notificacoesExtrajudiciais(): HasMany
    {
        return $this->hasMany(NotificacaoExtrajudicial::class);
    }

    // Registrar ação no histórico
    public function registrarHistorico(string $acao, ?string $detalhes = null, ?User $user = null): DocumentoHistorico
    {
        return $this->historicos()->create([
            'acao' => $acao,
            'detalhes' => $detalhes,
            'user_id' => $user?->id,
            'user_nome' => $user?->name,
        ]);
    }

    /**
     * Obrigações do documento
     */
    public function obrigacoes(): HasMany
    {
        return $this->hasMany(Obrigacao::class);
    }

    /**
     * Documentos vinculados a este documento
     */
    public function vinculos(): HasMany
    {
        return $this->hasMany(DocumentoVinculo::class, 'documento_id');
    }

    /**
     * Documentos que vinculam a este documento
     */
    public function vinculadoPor(): HasMany
    {
        return $this->hasMany(DocumentoVinculo::class, 'documento_vinculado_id');
    }

    /**
     * Assinatura digital do documento (mais antiga — mantida por compat).
     * Para fluxos novos, use assinaturaAtual().
     */
    public function assinatura()
    {
        return $this->hasOne(DocumentoAssinatura::class);
    }

    /**
     * Todas as assinaturas (1 por provider) — multiplas linhas quando o doc
     * passou por mais de um provedor (ex: tentou ClickSign, depois ZapSign).
     */
    public function assinaturas()
    {
        return $this->hasMany(DocumentoAssinatura::class);
    }

    /**
     * Assinatura "atual" — a mais recente entre os providers, prioriza
     * status assinado > enviado > pendente, depois data de envio desc.
     */
    public function assinaturaAtual()
    {
        return $this->hasOne(DocumentoAssinatura::class)
            ->orderByRaw("CASE status WHEN 'assinado' THEN 1 WHEN 'enviado' THEN 2 ELSE 3 END")
            ->orderByDesc('enviado_em')
            ->orderByDesc('id');
    }

    /**
     * Envios AR digital (GreenSign) — complemento aos assinadores digitais.
     */
    public function arDigitalEnvios(): HasMany
    {
        return $this->hasMany(DocumentoArDigitalEnvio::class)->orderByDesc('enviado_em');
    }

    /**
     * O texto extraido do arquivo atual (Camada 0 da IA que le e busca
     * dentro dos documentos) -- ver `DocumentoTexto` e `TextoDocumentoService`.
     */
    public function texto(): HasOne
    {
        return $this->hasOne(DocumentoTexto::class);
    }

    /**
     * Vencido nao e coluna: e derivado. Gravar criaria um estado que precisa de
     * job para virar sozinho, e job que esquece de rodar mente na tela.
     */
    public function getFinanceiroVencidoAttribute(): bool
    {
        $emAberto = $this->financeiro_status === 'em_aberto' && $this->data_vencimento !== null;

        if (! $emAberto) {
            return false;
        }

        return $this->data_vencimento->lt(now()->startOfDay());
    }
}
