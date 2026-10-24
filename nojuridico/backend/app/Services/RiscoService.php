<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\Certidao;
use App\Models\CertidaoApontamento;
use App\Models\Obrigacao;
use App\Models\Procuracao;
use Carbon\Carbon;

class RiscoService
{
    // Pesos dos pilares
    private const PESO_CONTRATOS = 350;          // 35% = 350 pontos máx
    private const PESO_CERTIDOES = 150;          // 15% = 150 pontos máx
    private const PESO_PROCURACOES = 50;         // 5% = 50 pontos máx
    private const PESO_RISCOS_DECLARADOS = 350;  // 35% = 350 pontos máx
    private const PESO_OBRIGACOES = 100;         // 10% = 100 pontos máx

    // Pontos por ocorrência
    private const PONTOS_CONTRATO_VENCIDO = 30;
    private const PONTOS_CONTRATO_RESCINDIDO = 20;
    private const PONTOS_CLAUSULA_SENSIVEL = 50;
    private const PONTOS_CERTIDAO_VENCIDA = 40;
    private const PONTOS_CERTIDAO_A_VENCER = 15;
    private const PONTOS_CERTIDAO_APONTAMENTO = 30;
    private const PONTOS_APONTAMENTO_LEVE = 10;
    private const PONTOS_APONTAMENTO_MEDIO = 25;
    private const PONTOS_APONTAMENTO_GRAVE = 45;
    private const PONTOS_PROCURACAO_EXPIRADA = 20;
    private const PONTOS_PROCURACAO_ALTO_RISCO = 30;
    private const PONTOS_PROCURACAO_MEDIO_RISCO = 15;
    private const PONTOS_PROCURACAO_BAIXO_RISCO = 5;
    private const PONTOS_RISCO_DECLARADO = 40;
    private const PONTOS_OBRIGACAO_VENCIDA = 25;

    /**
     * Calcula o IR-NJ (Índice de Risco NoJurídico) para uma empresa
     */
    public function calcularIRNJ(int $empresaId): array
    {
        $pilarContratos = $this->calcularPilarContratos($empresaId);
        $pilarCertidoes = $this->calcularPilarCertidoes($empresaId);
        $pilarProcuracoes = $this->calcularPilarProcuracoes($empresaId);
        $pilarRiscosDeclarados = $this->calcularPilarRiscosDeclarados($empresaId);
        $pilarObrigacoes = $this->calcularPilarObrigacoes($empresaId);

        $scoreTotal = $pilarContratos['pontos'] + $pilarCertidoes['pontos'] +
            $pilarProcuracoes['pontos'] + $pilarRiscosDeclarados['pontos'] +
            $pilarObrigacoes['pontos'];

        // Limitar score entre 0 e 1000
        $scoreTotal = min(1000, max(0, $scoreTotal));

        return [
            'score' => $scoreTotal,
            'nivel' => $this->getNivelRisco($scoreTotal),
            'nivel_label' => $this->getNivelLabel($scoreTotal),
            'pilares' => [
                'contratos' => $pilarContratos,
                'certidoes' => $pilarCertidoes,
                'procuracoes' => $pilarProcuracoes,
                'riscos_declarados' => $pilarRiscosDeclarados,
                'obrigacoes' => $pilarObrigacoes,
            ],
            'atualizado_em' => now()->toISOString(),
        ];
    }

    /**
     * Pilar de Contratos (40% = 400 pontos máx)
     * Avalia vencimentos, rescisões e cláusulas sensíveis
     */
    private function calcularPilarContratos(int $empresaId): array
    {
        $documentos = Documento::where('empresa_id', $empresaId)->get();
        $pontos = 0;
        $detalhes = [];

        $contratosVencidos = 0;
        $contratosRescindidos = 0;
        $clausulasSensiveis = 0;

        foreach ($documentos as $doc) {
            // Verificar vencimento
            if ($doc->data_vencimento && Carbon::parse($doc->data_vencimento)->isPast()) {
                $pontos += self::PONTOS_CONTRATO_VENCIDO;
                $contratosVencidos++;
            }

            // Verificar rescisão
            if ($doc->status === Documento::STATUS_RESCINDIDO) {
                $pontos += self::PONTOS_CONTRATO_RESCINDIDO;
                $contratosRescindidos++;
            }

            // Verificar cláusulas sensíveis
            if ($doc->possui_clausula_sensivel) {
                $pontos += self::PONTOS_CLAUSULA_SENSIVEL;
                $clausulasSensiveis++;
            }
        }

        // Limitar ao peso máximo do pilar
        $pontos = min(self::PESO_CONTRATOS, $pontos);

        return [
            'nome' => 'Contratos',
            'peso' => '40%',
            'peso_pontos' => self::PESO_CONTRATOS,
            'pontos' => $pontos,
            'percentual' => self::PESO_CONTRATOS > 0 ? round(($pontos / self::PESO_CONTRATOS) * 100) : 0,
            'detalhes' => [
                'total_documentos' => $documentos->count(),
                'vencidos' => $contratosVencidos,
                'rescindidos' => $contratosRescindidos,
                'clausulas_sensiveis' => $clausulasSensiveis,
            ],
        ];
    }

    /**
     * Pilar de Certidões e Compliance (15% = 150 pontos máx)
     * Avalia certidões vencidas, a vencer e com apontamentos
     */
    private function calcularPilarCertidoes(int $empresaId): array
    {
        $certidoes = Certidao::where('empresa_id', $empresaId)
            ->where('ativa', true)
            ->get();
        $pontos = 0;

        $vencidas = 0;
        $aVencer = 0;
        $comApontamentos = 0;
        $apontamentosLeve = 0;
        $apontamentosMedio = 0;
        $apontamentosGrave = 0;

        foreach ($certidoes as $cert) {
            // Verificar vencimento
            if ($cert->isVencida()) {
                $pontos += self::PONTOS_CERTIDAO_VENCIDA;
                $vencidas++;
            } elseif ($cert->isProximaVencimento()) {
                $pontos += self::PONTOS_CERTIDAO_A_VENCER;
                $aVencer++;
            }

            // Verificar apontamentos com peso por gravidade
            if ($cert->possui_apontamentos_pendencias) {
                $comApontamentos++;
                $apontamentosCert = CertidaoApontamento::where('certidao_id', $cert->id)->get();
                if ($apontamentosCert->count() > 0) {
                    foreach ($apontamentosCert as $ap) {
                        switch ($ap->gravidade) {
                            case 'grave':
                                $pontos += self::PONTOS_APONTAMENTO_GRAVE;
                                $apontamentosGrave++;
                                break;
                            case 'medio':
                                $pontos += self::PONTOS_APONTAMENTO_MEDIO;
                                $apontamentosMedio++;
                                break;
                            default:
                                $pontos += self::PONTOS_APONTAMENTO_LEVE;
                                $apontamentosLeve++;
                                break;
                        }
                    }
                } else {
                    // Flag marcada mas sem apontamentos cadastrados - usar padrão
                    $pontos += self::PONTOS_CERTIDAO_APONTAMENTO;
                }
            }
        }

        // Limitar ao peso máximo do pilar
        $pontos = min(self::PESO_CERTIDOES, $pontos);

        return [
            'nome' => 'Certidões e Compliance',
            'peso' => '15%',
            'peso_pontos' => self::PESO_CERTIDOES,
            'pontos' => $pontos,
            'percentual' => self::PESO_CERTIDOES > 0 ? round(($pontos / self::PESO_CERTIDOES) * 100) : 0,
            'detalhes' => [
                'total_certidoes' => $certidoes->count(),
                'vencidas' => $vencidas,
                'a_vencer_15_dias' => $aVencer,
                'com_apontamentos' => $comApontamentos,
                'apontamentos_leve' => $apontamentosLeve,
                'apontamentos_medio' => $apontamentosMedio,
                'apontamentos_grave' => $apontamentosGrave,
            ],
        ];
    }

    /**
     * Pilar de Procurações (5% = 50 pontos máx)
     * Avalia procurações expiradas e de alto risco
     */
    private function calcularPilarProcuracoes(int $empresaId): array
    {
        $procuracoes = Procuracao::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->get();
        $pontos = 0;

        $expiradas = 0;
        $altoRisco = 0;
        $medioRisco = 0;
        $urgentes = 0;
        $emUso = 0;

        foreach ($procuracoes as $proc) {
            $pontosProcuracao = 0;

            // Verificar validade
            if ($proc->isVencida()) {
                $pontosProcuracao += self::PONTOS_PROCURACAO_EXPIRADA;
                $expiradas++;
            }

            // Pontuar por nível de risco
            if ($proc->risco === 'alto') {
                $pontosProcuracao += self::PONTOS_PROCURACAO_ALTO_RISCO;
                $altoRisco++;
            } elseif ($proc->risco === 'medio') {
                $pontosProcuracao += self::PONTOS_PROCURACAO_MEDIO_RISCO;
                $medioRisco++;
            } else {
                $pontosProcuracao += self::PONTOS_PROCURACAO_BAIXO_RISCO;
            }

            // Em uso
            if ($proc->em_uso) {
                $emUso++;
            }

            // Multiplicador de urgência: em uso + vencida = 2x
            if ($proc->isUrgente()) {
                $pontosProcuracao *= 2;
                $urgentes++;
            }

            $pontos += $pontosProcuracao;
        }

        // Limitar ao peso máximo do pilar
        $pontos = min(self::PESO_PROCURACOES, $pontos);

        return [
            'nome' => 'Procurações',
            'peso' => '5%',
            'peso_pontos' => self::PESO_PROCURACOES,
            'pontos' => $pontos,
            'percentual' => self::PESO_PROCURACOES > 0 ? round(($pontos / self::PESO_PROCURACOES) * 100) : 0,
            'detalhes' => [
                'total_procuracoes' => $procuracoes->count(),
                'expiradas' => $expiradas,
                'alto_risco' => $altoRisco,
                'medio_risco' => $medioRisco,
                'em_uso' => $emUso,
                'urgentes' => $urgentes,
            ],
        ];
    }

    /**
     * Pilar de Riscos Declarados (40% = 400 pontos máx)
     * Baseado em documentos com risco_ativo = true
     */
    private function calcularPilarRiscosDeclarados(int $empresaId): array
    {
        $documentosComRisco = Documento::where('empresa_id', $empresaId)
            ->where('risco_ativo', true)
            ->count();

        $pontos = $documentosComRisco * self::PONTOS_RISCO_DECLARADO;

        // Limitar ao peso máximo do pilar
        $pontos = min(self::PESO_RISCOS_DECLARADOS, $pontos);

        return [
            'nome' => 'Riscos Declarados',
            'peso' => '40%',
            'peso_pontos' => self::PESO_RISCOS_DECLARADOS,
            'pontos' => $pontos,
            'percentual' => self::PESO_RISCOS_DECLARADOS > 0 ? round(($pontos / self::PESO_RISCOS_DECLARADOS) * 100) : 0,
            'detalhes' => [
                'alertas_ativos' => $documentosComRisco,
            ],
        ];
    }

    /**
     * Pilar de Obrigações (10% = 100 pontos máx)
     * Avalia obrigações vencidas e não concluídas
     */
    private function calcularPilarObrigacoes(int $empresaId): array
    {
        $totalObrigacoes = Obrigacao::where('empresa_id', $empresaId)->count();

        $obrigacoesVencidas = Obrigacao::where('empresa_id', $empresaId)
            ->where('concluido', false)
            ->whereNotNull('data_validade')
            ->whereDate('data_validade', '<', Carbon::today())
            ->count();

        $obrigacoesConcluidas = Obrigacao::where('empresa_id', $empresaId)
            ->where('concluido', true)
            ->count();

        $pontos = $obrigacoesVencidas * self::PONTOS_OBRIGACAO_VENCIDA;

        // Limitar ao peso máximo do pilar
        $pontos = min(self::PESO_OBRIGACOES, $pontos);

        return [
            'nome' => 'Obrigações',
            'peso' => '10%',
            'peso_pontos' => self::PESO_OBRIGACOES,
            'pontos' => $pontos,
            'percentual' => self::PESO_OBRIGACOES > 0 ? round(($pontos / self::PESO_OBRIGACOES) * 100) : 0,
            'detalhes' => [
                'total_obrigacoes' => $totalObrigacoes,
                'vencidas_nao_concluidas' => $obrigacoesVencidas,
                'concluidas' => $obrigacoesConcluidas,
            ],
        ];
    }

    /**
     * Retorna o nível de risco baseado no score
     */
    private function getNivelRisco(int $score): string
    {
        if ($score <= 300) {
            return 'baixo';
        } elseif ($score <= 600) {
            return 'moderado';
        }
        return 'alto';
    }

    /**
     * Retorna o label do nível de risco
     */
    private function getNivelLabel(int $score): string
    {
        if ($score <= 300) {
            return 'Baixo Risco';
        } elseif ($score <= 600) {
            return 'Risco Moderado';
        }
        return 'Alto Risco';
    }

    /**
     * Retorna lista de alertas ativos para uma empresa
     */
    public function getAlertasAtivos(int $empresaId): array
    {
        $alertas = [];

        // Documentos com risco ativo
        $documentosRisco = Documento::where('empresa_id', $empresaId)
            ->where('risco_ativo', true)
            ->select('id', 'titulo', 'data_vencimento', 'notas_clausula_sensivel')
            ->get();

        foreach ($documentosRisco as $doc) {
            $alertas[] = [
                'tipo' => 'documento',
                'id' => $doc->id,
                'titulo' => $doc->titulo,
                'descricao' => 'Risco declarado ativo',
                'nota' => $doc->notas_clausula_sensivel,
                'data_vencimento' => $doc->data_vencimento?->format('Y-m-d'),
            ];
        }

        // Documentos com cláusulas sensíveis
        $docsSensiveis = Documento::where('empresa_id', $empresaId)
            ->where('possui_clausula_sensivel', true)
            ->select('id', 'titulo', 'notas_clausula_sensivel')
            ->get();

        foreach ($docsSensiveis as $doc) {
            $alertas[] = [
                'tipo' => 'clausula_sensivel',
                'id' => $doc->id,
                'titulo' => $doc->titulo,
                'descricao' => 'Cláusula sensível identificada',
                'nota' => $doc->notas_clausula_sensivel,
            ];
        }

        // Certidões vencidas
        $certidoesVencidas = Certidao::where('empresa_id', $empresaId)
            ->where('ativa', true)
            ->get()
            ->filter(fn($c) => $c->isVencida());

        foreach ($certidoesVencidas as $cert) {
            $alertas[] = [
                'tipo' => 'certidao',
                'id' => $cert->id,
                'titulo' => $cert->nome,
                'descricao' => 'Certidão vencida',
                'data_vencimento' => $cert->data_vencimento?->format('Y-m-d'),
            ];
        }

        // Procurações expiradas
        $procuracoesExpiradas = Procuracao::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->get()
            ->filter(fn($p) => $p->isVencida());

        foreach ($procuracoesExpiradas as $proc) {
            $alertas[] = [
                'tipo' => 'procuracao',
                'id' => $proc->id,
                'titulo' => 'Procuração - ' . ($proc->outorgado?->nome ?? 'N/A'),
                'descricao' => 'Procuração expirada',
                'data_vencimento' => $proc->data_validade?->format('Y-m-d'),
            ];
        }

        // Obrigações vencidas e não concluídas
        $obrigacoesVencidas = Obrigacao::where('empresa_id', $empresaId)
            ->where('concluido', false)
            ->whereNotNull('data_validade')
            ->whereDate('data_validade', '<', Carbon::today())
            ->with(['contrato', 'documento'])
            ->get();

        foreach ($obrigacoesVencidas as $obg) {
            $vinculo = $obg->contrato?->nome ?? $obg->documento?->titulo ?? 'N/A';
            $alertas[] = [
                'tipo' => 'obrigacao',
                'id' => $obg->id,
                'titulo' => $obg->descricao,
                'descricao' => "Obrigação vencida — {$vinculo}",
                'data_vencimento' => $obg->data_validade?->format('Y-m-d'),
            ];
        }

        return $alertas;
    }
}
