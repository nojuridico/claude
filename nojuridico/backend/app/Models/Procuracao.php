<?php

namespace App\Models;

use App\Models\Concerns\TemTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Traits\Auditable;

class Procuracao extends Model
{
    use Auditable;
    use TemTags;

    protected $table = 'procuracoes';

    protected $fillable = [
        'empresa_id',
        'codigo_controle',
        'parte_outorgante_id',
        'parte_outorgado_id',
        'anexo',
        'tamanho_bytes',
        'poderes_outorgados',
        'data_emissao',
        'data_validade',
        'risco',
        'ativo',
        'em_uso',
    ];

    protected $casts = [
        'data_emissao' => 'date',
        'data_validade' => 'date',
        'ativo' => 'boolean',
        'em_uso' => 'boolean',
    ];

    /**
     * Auto-gerar código de controle ao criar
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($procuracao) {
            if (empty($procuracao->codigo_controle)) {
                $ano = now()->year;
                $ultimoSeq = static::where('empresa_id', $procuracao->empresa_id)
                    ->where('codigo_controle', 'LIKE', "PROC-{$ano}-%")
                    ->count();
                $procuracao->codigo_controle = sprintf('PROC-%d-%04d', $ano, $ultimoSeq + 1);
            }
        });
    }

    /**
     * Empresa dona da procuração
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Parte que outorga poderes (quem dá a procuração)
     */
    public function outorgante(): BelongsTo
    {
        return $this->belongsTo(Parte::class, 'parte_outorgante_id');
    }

    /**
     * Parte que recebe os poderes (quem recebe a procuração)
     */
    public function outorgado(): BelongsTo
    {
        return $this->belongsTo(Parte::class, 'parte_outorgado_id');
    }

    /**
     * Verifica se a procuração está vencida
     */
    public function isVencida(): bool
    {
        if (!$this->data_validade) {
            return false;
        }
        return $this->data_validade->isPast();
    }

    /**
     * Verifica se a procuração está próxima do vencimento (30 dias)
     */
    public function isProximaVencimento(): bool
    {
        if (!$this->data_validade) {
            return false;
        }
        return $this->data_validade->isBetween(now(), now()->addDays(30));
    }

    /**
     * Verifica se a procuração é urgente (em uso + vencida)
     */
    public function isUrgente(): bool
    {
        return $this->em_uso && $this->isVencida();
    }
}
