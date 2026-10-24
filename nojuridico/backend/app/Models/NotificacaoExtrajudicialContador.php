<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class NotificacaoExtrajudicialContador extends Model
{
    protected $table = 'notificacao_extrajudicial_contadores';

    protected $fillable = [
        'empresa_id',
        'ano',
        'ultimo_numero',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Gera a proxima referencia sequencial "NTF-2026-028" para a empresa, de
     * forma segura sob concorrencia (lock pessimista na linha do contador).
     * Nunca reaproveita numero de uma notificacao excluida -- o contador so
     * anda pra frente, ao contrario de um MAX(numero)+1.
     */
    public static function proximaReferencia(int $empresaId, ?int $ano = null): string
    {
        $ano = $ano ?? (int) now()->format('Y');

        for ($tentativa = 0; $tentativa < 5; $tentativa++) {
            try {
                return DB::transaction(function () use ($empresaId, $ano) {
                    $contador = self::where('empresa_id', $empresaId)
                        ->where('ano', $ano)
                        ->lockForUpdate()
                        ->first();

                    if (!$contador) {
                        $contador = self::create([
                            'empresa_id' => $empresaId,
                            'ano' => $ano,
                            'ultimo_numero' => 0,
                        ]);
                        // Re-le com lock pra serializar criadores concorrentes
                        // que tambem cairam no "nao existe ainda" ao mesmo tempo.
                        $contador = self::where('id', $contador->id)->lockForUpdate()->first();
                    }

                    $contador->increment('ultimo_numero');

                    return sprintf('NTF-%d-%03d', $ano, $contador->ultimo_numero);
                });
            } catch (QueryException $e) {
                // Colisao no unique(empresa_id, ano) ao criar concorrentemente -- tenta de novo.
                if ((int) $e->getCode() === 23000 && $tentativa < 4) {
                    usleep(50000);
                    continue;
                }
                throw $e;
            }
        }

        throw new \RuntimeException('Não foi possível gerar a referência da notificação após múltiplas tentativas.');
    }
}
