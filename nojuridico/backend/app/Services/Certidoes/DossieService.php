<?php

namespace App\Services\Certidoes;

use App\Models\Certidao;
use App\Models\CertidaoCategoria;
use App\Models\Parte;
use Illuminate\Support\Collection;

/**
 * Monta os tres formatos de leitura da spec de certidoes v3 (T1/T2):
 * painel do grupo, matriz empresas x tipos, e dossie de uma empresa.
 *
 * Tudo aqui e SO LEITURA -- nada grava. A unica escrita relacionada
 * (semeadura do catalogo) e feita por `CatalogoTipos`, chamada no inicio de
 * cada metodo publico (b da spec: "sob demanda quando uma empresa sem tipos
 * acessa painel/dossie/tipos").
 */
class DossieService
{
    private CatalogoTipos $catalogo;

    private SituacaoCertidoes $situacao;

    private VigenciaCertidoes $vigencia;

    public function __construct(
        ?CatalogoTipos $catalogo = null,
        ?SituacaoCertidoes $situacao = null,
        ?VigenciaCertidoes $vigencia = null,
    ) {
        $this->catalogo = $catalogo ?? new CatalogoTipos();
        $this->situacao = $situacao ?? new SituacaoCertidoes();
        $this->vigencia = $vigencia ?? new VigenciaCertidoes();
    }

    /** Os titulares (Partes) desta empresa que tem ao menos uma certidao vinculada. */
    private function titularesComCertidao(int $empresaId): Collection
    {
        $parteIds = Certidao::where('empresa_id', $empresaId)
            ->whereNotNull('parte_id')
            ->distinct()
            ->pluck('parte_id');

        return Parte::whereIn('id', $parteIds)->get()->sortBy(
            fn (Parte $p) => $p->nomeExibicao(),
            SORT_NATURAL | SORT_FLAG_CASE
        )->values();
    }

    /** Tipos exigidos e ativos da empresa, ordenados por esfera e ordem -- as colunas do painel/matriz. */
    private function tiposExigidos(int $empresaId): Collection
    {
        return CertidaoCategoria::where('empresa_id', $empresaId)
            ->where('exigida', true)
            ->where('ativa', true)
            ->orderBy('esfera')
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get();
    }

    /**
     * Todas as certidoes vigentes (substituida_por_id nulo) de um titular,
     * agrupadas por tipo (categoria_id). Quando mais de uma sobrevive
     * vigente para o mesmo tipo (ver `VigenciaCertidoes`), fica so a mais
     * recente.
     *
     * @return Collection<int, Certidao> chave = categoria_id
     */
    private function vigentesPorTipo(int $empresaId, int $parteId): Collection
    {
        return Certidao::with('apontamentos')
            ->where('empresa_id', $empresaId)
            ->where('parte_id', $parteId)
            ->whereNull('substituida_por_id')
            ->whereNotNull('categoria_id')
            ->get()
            ->groupBy('categoria_id')
            ->map(fn (Collection $grupo) => $this->vigencia->maisRecente($grupo));
    }

    /**
     * O item de situacao de UM tipo exigido para um titular -- usado pelo
     * painel, matriz e regularidade. `null` em `$vigente` -> 'faltando'.
     *
     * @return array{situacao: string, resultado: ?string, certidao: ?Certidao}
     */
    private function itemDoTipo(?Certidao $vigente, ?CertidaoCategoria $tipo = null): array
    {
        if ($vigente === null) {
            return ['situacao' => SituacaoCertidoes::FALTANDO, 'resultado' => null, 'certidao' => null];
        }

        return [
            'situacao' => $this->situacao->situacaoData($vigente->data_vencimento, $tipo?->aviso_vencimento_dias),
            'resultado' => $vigente->resultado,
            'certidao' => $vigente,
        ];
    }

    /** `{id, nome, documento, tipo}` -- mesmo formato do `titular` da spec v2. */
    private function serializarParte(Parte $parte): array
    {
        return [
            'id' => $parte->id,
            'nome' => $parte->nomeExibicao(),
            'documento' => $parte->documento,
            'tipo' => $parte->tipo,
        ];
    }

    private function serializarTipo(CertidaoCategoria $tipo): array
    {
        return [
            'id' => $tipo->id,
            'nome' => $tipo->nome,
            'esfera' => $tipo->esfera,
            'ordem' => $tipo->ordem,
        ];
    }

    // ========== T1: PAINEL ==========

    /** @return array<string, mixed> */
    public function painel(int $empresaId): array
    {
        $this->catalogo->garantirSeVazio($empresaId);

        $tiposExigidos = $this->tiposExigidos($empresaId);
        $titulares = $this->titularesComCertidao($empresaId);

        $contadores = ['regular' => 0, 'atencao' => 0, 'irregular' => 0];
        $totalVencendo = 0;
        $totalVencidas = 0;
        $totalFaltando = 0;
        $totalPositivas = 0;

        $empresas = $titulares->map(function (Parte $parte) use ($tiposExigidos, &$contadores, &$totalVencendo, &$totalVencidas, &$totalFaltando, &$totalPositivas) {
            $vigentesPorTipo = $this->vigentesPorTipo($parte->empresa_id, $parte->id);

            $itens = $tiposExigidos->map(fn (CertidaoCategoria $tipo) => $this->itemDoTipo($vigentesPorTipo->get($tipo->id), $tipo));

            $resumo = $this->situacao->regularidadeEmpresa($itens->map(fn ($i) => [
                'situacao' => $i['situacao'], 'resultado' => $i['resultado'],
            ])->all());

            $contadores[$resumo['regularidade']]++;

            $vencendo = $itens->where('situacao', SituacaoCertidoes::VENCENDO)->count();
            $vencidas = $itens->where('situacao', SituacaoCertidoes::VENCIDA)->count();
            $faltando = $itens->where('situacao', SituacaoCertidoes::FALTANDO)->count();
            $positivas = $itens->filter(fn ($i) => $i['resultado'] === 'positiva')->count();

            $totalVencendo += $vencendo;
            $totalVencidas += $vencidas;
            $totalFaltando += $faltando;
            $totalPositivas += $positivas;

            $itemProximo = $itens
                ->filter(fn ($i) => $i['certidao'] !== null && $i['certidao']->data_vencimento !== null && $i['situacao'] !== SituacaoCertidoes::VENCIDA)
                ->sortBy(fn ($i) => $i['certidao']->data_vencimento)
                ->first();
            $proximoVencimento = $itemProximo['certidao']->data_vencimento ?? null;

            return [
                'parte' => $this->serializarParte($parte),
                'regularidade' => $resumo['regularidade'],
                'exigidas_total' => $resumo['exigidas_total'],
                'exigidas_em_dia' => $resumo['exigidas_em_dia'],
                'vencendo' => $vencendo,
                'vencidas' => $vencidas,
                'faltando' => $faltando,
                'positivas' => $positivas,
                'proximo_vencimento' => $proximoVencimento?->toDateString(),
                // A janela de "vencendo" e por tipo -- a tela nao adivinha
                // pelos dias, usa a situacao ja calculada.
                'proximo_vencimento_vencendo' => ($itemProximo['situacao'] ?? null) === SituacaoCertidoes::VENCENDO,
            ];
        })->sortBy(fn ($e) => match ($e['regularidade']) {
            'irregular' => 0,
            'atencao' => 1,
            default => 2,
        })->values();

        $semTitular = Certidao::where('empresa_id', $empresaId)->whereNull('parte_id')->count();

        return [
            'indicadores' => [
                'empresas_regulares' => $contadores['regular'],
                'empresas_atencao' => $contadores['atencao'],
                'empresas_irregulares' => $contadores['irregular'],
                'vencendo' => $totalVencendo,
                'vencidas' => $totalVencidas,
                'faltando' => $totalFaltando,
                'positivas' => $totalPositivas,
            ],
            'empresas' => $empresas->all(),
            'sem_titular' => $semTitular,
            'tipos_exigidos' => $tiposExigidos->map(fn ($t) => $this->serializarTipo($t))->all(),
        ];
    }

    // ========== T1: MATRIZ ==========

    /** @return array<string, mixed> */
    public function matriz(int $empresaId): array
    {
        $this->catalogo->garantirSeVazio($empresaId);

        $tiposExigidos = $this->tiposExigidos($empresaId);
        $titulares = $this->titularesComCertidao($empresaId);

        $linhas = $titulares->map(function (Parte $parte) use ($tiposExigidos) {
            $vigentesPorTipo = $this->vigentesPorTipo($parte->empresa_id, $parte->id);

            $celulas = [];
            foreach ($tiposExigidos as $tipo) {
                $vigente = $vigentesPorTipo->get($tipo->id);
                $item = $this->itemDoTipo($vigente, $tipo);

                $celulas[$tipo->id] = [
                    'situacao' => $item['situacao'],
                    'certidao_id' => $vigente?->id,
                    'data_vencimento' => $vigente?->data_vencimento?->toDateString(),
                    'dias' => $this->situacao->diasParaVencer($vigente?->data_vencimento),
                    'resultado' => $item['resultado'],
                ];
            }

            return [
                'parte' => $this->serializarParte($parte),
                'celulas' => $celulas,
            ];
        })->values();

        return [
            'tipos' => $tiposExigidos->map(fn ($t) => $this->serializarTipo($t))->all(),
            'linhas' => $linhas->all(),
        ];
    }

    // ========== T2: DOSSIE ==========

    /**
     * @return array<string, mixed>|null  null quando a parte nao existe/nao e desta empresa
     */
    public function dossie(int $empresaId, int $parteId): ?array
    {
        $this->catalogo->garantirSeVazio($empresaId);

        $parte = Parte::where('empresa_id', $empresaId)->where('id', $parteId)->first();
        if ($parte === null) {
            return null;
        }

        $tipos = CertidaoCategoria::where('empresa_id', $empresaId)
            ->orderBy('esfera')
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get();

        $vigentesPorTipo = $this->vigentesPorTipo($empresaId, $parteId);

        $todasDoTitular = Certidao::with('apontamentos')
            ->where('empresa_id', $empresaId)
            ->where('parte_id', $parteId)
            ->whereNotNull('categoria_id')
            ->get()
            ->groupBy('categoria_id');

        $esferas = [];
        $itensExigidosParaRegularidade = [];
        $pendencias = [];

        foreach ($tipos as $tipo) {
            $vigente = $vigentesPorTipo->get($tipo->id);
            $item = $this->itemDoTipo($vigente, $tipo);

            $historico = ($todasDoTitular->get($tipo->id) ?? collect())
                ->reject(fn (Certidao $c) => $vigente !== null && $c->id === $vigente->id)
                ->sortByDesc(fn (Certidao $c) => [$c->data_emissao?->timestamp ?? 0, $c->id])
                ->values();

            // Tipo nao exigido so aparece se houver certidao (vigente ou historico).
            if (!$tipo->exigida && $vigente === null && $historico->isEmpty()) {
                continue;
            }

            if ($tipo->exigida) {
                $itensExigidosParaRegularidade[] = ['situacao' => $item['situacao'], 'resultado' => $item['resultado']];
            }

            if ($vigente !== null && in_array($vigente->resultado, ['positiva', 'positiva_efeito_negativa'], true)) {
                $pendencias[] = [
                    'certidao_id' => $vigente->id,
                    'resultado' => $vigente->resultado,
                    'orgao_emissor' => $vigente->orgao_emissor,
                    'data_emissao' => $vigente->data_emissao?->toDateString(),
                    'tipo' => $this->serializarTipo($tipo),
                    'apontamentos' => $vigente->apontamentos->map(fn ($a) => [
                        'id' => $a->id,
                        'nome' => $a->nome,
                        'descricao_apontamento' => $a->descricao_apontamento,
                        'gravidade' => $a->gravidade,
                    ])->all(),
                ];
            }

            $esferas[$tipo->esfera ?? 'outra'][] = [
                'tipo' => [
                    'id' => $tipo->id,
                    'nome' => $tipo->nome,
                    'esfera' => $tipo->esfera,
                    'exigida' => (bool) $tipo->exigida,
                    'ordem' => $tipo->ordem,
                ],
                'situacao' => $item['situacao'],
                'certidao' => $vigente ? $this->serializarCertidaoResumo($vigente) : null,
                'historico' => $historico->map(fn (Certidao $c) => $this->serializarCertidaoResumo($c))->all(),
            ];
        }

        $resumo = $this->situacao->regularidadeEmpresa($itensExigidosParaRegularidade);

        // Resumo do relatorio (T2/e): os mesmos 4 numeros do painel, so que
        // restritos aos tipos EXIGIDOS deste titular -- mesmo universo usado
        // pela regularidade acima.
        $vencendo = 0;
        $vencidas = 0;
        $faltando = 0;
        $positivas = 0;
        foreach ($itensExigidosParaRegularidade as $itemExigido) {
            if ($itemExigido['situacao'] === SituacaoCertidoes::VENCENDO) {
                $vencendo++;
            } elseif ($itemExigido['situacao'] === SituacaoCertidoes::VENCIDA) {
                $vencidas++;
            } elseif ($itemExigido['situacao'] === SituacaoCertidoes::FALTANDO) {
                $faltando++;
            }
            if ($itemExigido['resultado'] === 'positiva') {
                $positivas++;
            }
        }

        return [
            'parte' => $this->serializarParte($parte),
            'regularidade' => $resumo['regularidade'],
            'percentual' => $resumo['percentual'],
            'exigidas_total' => $resumo['exigidas_total'],
            'exigidas_em_dia' => $resumo['exigidas_em_dia'],
            'vencendo' => $vencendo,
            'vencidas' => $vencidas,
            'faltando' => $faltando,
            'positivas' => $positivas,
            'esferas' => collect($esferas)->map(fn ($itens, $esfera) => [
                'esfera' => $esfera,
                'itens' => $itens,
            ])->values()->all(),
            'pendencias' => $pendencias,
        ];
    }

    /** @return array<string, mixed> */
    private function serializarCertidaoResumo(Certidao $certidao): array
    {
        return [
            'id' => $certidao->id,
            'nome' => $certidao->nome,
            'orgao_emissor' => $certidao->orgao_emissor,
            'data_emissao' => $certidao->data_emissao?->toDateString(),
            'data_vencimento' => $certidao->data_vencimento?->toDateString(),
            'vencimento_estimado' => (bool) $certidao->vencimento_estimado,
            'resultado' => $certidao->resultado,
            'situacao' => $this->situacao->situacaoData($certidao->data_vencimento),
            'dias' => $this->situacao->diasParaVencer($certidao->data_vencimento),
            'anexo' => $certidao->anexo,
            'substituida_por_id' => $certidao->substituida_por_id,
        ];
    }
}
