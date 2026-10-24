<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Assinatura;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Pagamento;
use App\Models\Plano;
use Illuminate\Http\Request;

class AdminDashboardController extends Controller
{
    /**
     * Resumo de métricas reais para o dashboard do admin.
     *
     * Nasceu pra substituir o placeholder de "Acessos à landing page" (que
     * exigiria instrumentação nova, fora de escopo) por documentos/empresas
     * criados na janela. Passou a cobrir também os 4 KPIs do topo
     * (Empresas, Planos, Assinaturas, Pagamentos) e a Receita total: o front
     * calculava esses números com `.length`/`.reduce` sobre listas que os
     * endpoints `/admin/empresas`, `/admin/planos`, `/admin/assinaturas` e
     * `/admin/pagamentos` retornam PAGINADAS (15 por página) — com mais de
     * 15 registros os cards mostravam só a primeira página, não o total.
     * Aqui os totais vêm de `count()`/`sum()` direto no banco, sem paginação.
     *
     * Aceita ?dias= (padrão 30) só para a janela de documentos/empresas
     * novas, que casa com o gráfico de atividade (últimos 30 dias via
     * /admin/activity-logs); os KPIs do topo (empresas, planos, assinaturas,
     * pagamentos, receita) são totais gerais, sem janela de tempo — os
     * mesmos que os cards do topo sempre pretenderam mostrar.
     */
    public function resumo(Request $request)
    {
        $dias = max(1, (int) $request->get('dias', 30));
        $dataInicio = now()->subDays($dias - 1)->startOfDay();

        return response()->json([
            'dias' => $dias,
            'documentos_criados' => Documento::where('created_at', '>=', $dataInicio)->count(),
            'novas_empresas' => Empresa::where('created_at', '>=', $dataInicio)->count(),

            // KPIs do topo — totais reais, não a página carregada.
            'total_empresas' => Empresa::count(),
            'total_planos' => Plano::count(),
            'total_assinaturas' => Assinatura::count(),
            'assinaturas_ativas' => Assinatura::where('ativo', true)->count(),
            'total_pagamentos' => Pagamento::count(),
            'receita_total' => (float) Pagamento::sum('valor_pago'),
        ]);
    }
}
