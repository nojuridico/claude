<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;

/**
 * Grupos que toda empresa ganha pronta para uso. São atalhos: nascem vazios e
 * o cliente pode renomear, editar ou apagar. Nenhum acesso muda por existirem.
 */
class GruposPadraoService
{
    public const GERA_DOCUMENTOS = 'Gera documentos';

    /**
     * Definição dos presets. `modelos.usar` sem `modelos.editar` é o ponto:
     * produz documento a partir do modelo sem poder alterar o modelo.
     */
    private const PRESETS = [
        self::GERA_DOCUMENTOS => [
            'descricao' => 'Gera documentos a partir de modelos, sem editar os modelos.',
            'habilidades' => [
                'arquivos.visualizar',
                'arquivos.cadastrar',
                'modelos.visualizar',
                'modelos.usar',
                'partes.visualizar',
            ],
        ],
    ];

    /**
     * Idempotente: preset já existente na empresa é deixado como está, mesmo
     * que o cliente tenha editado as habilidades dele.
     */
    public static function garantirParaEmpresa(Empresa|int $empresa): void
    {
        $empresaId = $empresa instanceof Empresa ? $empresa->id : $empresa;

        foreach (self::PRESETS as $nome => $preset) {
            $jaExiste = Grupo::where('empresa_id', $empresaId)->where('nome', $nome)->exists();

            if ($jaExiste) {
                continue;
            }

            $grupo = Grupo::create([
                'nome' => $nome,
                'descricao' => $preset['descricao'],
                'empresa_id' => $empresaId,
                'ativo' => true,
            ]);

            $ids = Habilidade::whereIn('nome', $preset['habilidades'])->pluck('id')->all();

            if ($ids !== []) {
                $grupo->habilidades()->sync($ids);
            }
        }
    }
}
