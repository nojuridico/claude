<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    protected $fillable = [
        'acao',
        'entidade',
        'entidade_id',
        'user_id',
        'empresa_id',
        'ip_address',
        'user_agent',
        'dados_antes',
        'dados_depois',
        'campos_alterados',
        'descricao',
    ];

    protected $casts = [
        'dados_antes' => 'array',
        'dados_depois' => 'array',
        'campos_alterados' => 'array',
    ];

    // Ações disponíveis
    const ACAO_CREATED = 'created';
    const ACAO_UPDATED = 'updated';
    const ACAO_DELETED = 'deleted';

    // Labels para ações
    public static function getAcaoLabel(string $acao): string
    {
        return match ($acao) {
            self::ACAO_CREATED => 'Criado',
            self::ACAO_UPDATED => 'Atualizado',
            self::ACAO_DELETED => 'Excluído',
            default => $acao,
        };
    }

    // Relacionamentos
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Registrar uma atividade
     */
    public static function registrar(
        string $acao,
        string $entidade,
        int $entidadeId,
        ?array $dadosAntes = null,
        ?array $dadosDepois = null,
        ?string $descricao = null
    ): self {
        $request = request();
        $user = $request->user();

        // Calcular campos alterados
        $camposAlterados = null;
        if ($acao === self::ACAO_UPDATED && $dadosAntes && $dadosDepois) {
            $camposAlterados = [];
            foreach ($dadosDepois as $key => $value) {
                if (!isset($dadosAntes[$key]) || $dadosAntes[$key] !== $value) {
                    $camposAlterados[] = $key;
                }
            }
        }

        // Obter empresa_id do contexto
        $empresaId = self::normalizarEmpresaId(
            $request->header('X-Empresa-Id')
                ?? $request->input('empresa_id')
                ?? session('empresa_id')
                ?? ($dadosDepois['empresa_id'] ?? null)
                ?? ($dadosAntes['empresa_id'] ?? null)
        );

        return self::create([
            'acao' => $acao,
            'entidade' => $entidade,
            'entidade_id' => $entidadeId,
            'user_id' => $user?->id,
            'empresa_id' => $empresaId,
            'ip_address' => $request->ip(),
            'user_agent' => substr($request->userAgent() ?? '', 0, 255),
            'dados_antes' => $dadosAntes,
            'dados_depois' => $dadosDepois,
            'campos_alterados' => $camposAlterados,
            'descricao' => $descricao,
        ]);
    }

    private static function normalizarEmpresaId(mixed $empresaId): ?int
    {
        if (is_array($empresaId)) {
            $empresaId = $empresaId['id'] ?? null;
        }

        if (is_string($empresaId)) {
            $valor = trim($empresaId);

            if ($valor === '') {
                return null;
            }

            if (is_numeric($valor)) {
                return (int) $valor;
            }

            $decoded = json_decode($valor, true);
            if (is_array($decoded) && isset($decoded['id']) && is_numeric($decoded['id'])) {
                return (int) $decoded['id'];
            }

            return null;
        }

        return is_numeric($empresaId) ? (int) $empresaId : null;
    }
}
