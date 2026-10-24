<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class EmailTemplateController extends Controller
{
    /**
     * Listar todos os tipos de templates
     */
    public function index()
    {
        try {
            $tiposDisponiveis = EmailTemplate::getTiposDisponiveis();
            $templates = [];

            foreach ($tiposDisponiveis as $tipo => $label) {
                $template = EmailTemplate::where('tipo', $tipo)->first();

                if ($template) {
                    $templates[] = [
                        'id' => $template->id,
                        'tipo' => $tipo,
                        'label' => $label,
                        'assunto' => $template->assunto,
                        'corpo' => $template->corpo,
                        'rodape' => $template->rodape,
                        'ativo' => $template->ativo,
                        'personalizado' => true,
                        'variaveis' => EmailTemplate::VARIAVEIS[$tipo] ?? [],
                    ];
                } else {
                    // Template padrão
                    $templates[] = [
                        'id' => null,
                        'tipo' => $tipo,
                        'label' => $label,
                        'assunto' => EmailTemplate::TEMPLATES_PADRAO[$tipo]['assunto'] ?? '',
                        'corpo' => EmailTemplate::TEMPLATES_PADRAO[$tipo]['corpo'] ?? '',
                        'rodape' => EmailTemplate::TEMPLATES_PADRAO[$tipo]['rodape'] ?? '',
                        'ativo' => true,
                        'personalizado' => false,
                        'variaveis' => EmailTemplate::VARIAVEIS[$tipo] ?? [],
                    ];
                }
            }

            return response()->json($templates);
        } catch (\Exception $e) {
            Log::error('Erro ao listar templates de email: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar templates'], 500);
        }
    }

    /**
     * Criar ou atualizar template
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'tipo' => 'required|string|in:' . implode(',', array_keys(EmailTemplate::getTiposDisponiveis())),
            'assunto' => 'required|string|max:500',
            'corpo' => 'required|string',
            'rodape' => 'nullable|string',
        ]);

        try {
            $template = EmailTemplate::updateOrCreate(
                ['tipo' => $validated['tipo']],
                [
                    'assunto' => $validated['assunto'],
                    'corpo' => $validated['corpo'],
                    'rodape' => $validated['rodape'] ?? '',
                    'ativo' => true,
                ]
            );

            return response()->json([
                'message' => 'Template salvo com sucesso!',
                'template' => $template,
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao salvar template: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao salvar template'], 500);
        }
    }

    /**
     * Restaurar template para o padrão
     */
    public function restaurarPadrao(string $tipo)
    {
        try {
            if (!array_key_exists($tipo, EmailTemplate::getTiposDisponiveis())) {
                return response()->json(['message' => 'Tipo de template inválido'], 422);
            }

            // Remove template customizado, voltando ao padrão
            EmailTemplate::where('tipo', $tipo)->delete();

            return response()->json(['message' => 'Template restaurado para o padrão!']);
        } catch (\Exception $e) {
            Log::error('Erro ao restaurar template: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao restaurar template'], 500);
        }
    }

    /**
     * Preview do template com variáveis de exemplo
     */
    public function preview(Request $request)
    {
        $validated = $request->validate([
            'tipo' => 'required|string',
            'assunto' => 'required|string',
            'corpo' => 'required|string',
            'rodape' => 'nullable|string',
        ]);

        $variaveis = [
            '{{NOME_EMPRESA}}' => 'Empresa Exemplo LTDA',
            '{{NOME_USUARIO}}' => 'João da Silva',
            '{{NOME_SISTEMA}}' => 'NoJurídico',
            '{{EMAIL}}' => 'joao@exemplo.com',
            '{{SENHA}}' => 'SenhaSegura123',
            '{{SENHA_TEMPORARIA}}' => 'Abc1Xyz9',
            '{{URL_SISTEMA}}' => config('app.url'),
            '{{DATA_ATUAL}}' => now()->format('d/m/Y'),
            '{{ANO}}' => date('Y'),
            '{{QTD_AVISOS}}' => '3',
            '{{PLURAL_AVISOS}}' => 's',
            '{{LISTA_AVISOS}}' => $this->renderizarListaAvisosExemplo(),
            '{{DOCUMENTO_TITULO}}' => 'Contrato de Prestação de Serviços',
            '{{OBRIGACAO_DESCRICAO}}' => 'Pagamento da parcela mensal',
            '{{DATA_VALIDADE}}' => now()->addDays(30)->format('d/m/Y'),
            '{{ALERTA_DIAS}}' => '30, 7 dias antes',
            '{{DATA_CADASTRO}}' => now()->format('d/m/Y H:i'),
            '{{URL_DOCUMENTO}}' => config('app.frontend_url', config('app.url')) . '/login?redirect=%2Farquivos',
        ];

        $assunto = $validated['assunto'];
        $corpo = $validated['corpo'];
        $rodape = $validated['rodape'] ?? '';

        foreach ($variaveis as $chave => $valor) {
            $assunto = str_replace($chave, $valor, $assunto);
            $corpo = str_replace($chave, $valor, $corpo);
            $rodape = str_replace($chave, $valor, $rodape);
        }

        return response()->json([
            'assunto' => $assunto,
            'corpo' => $corpo,
            'rodape' => $rodape,
        ]);
    }

    /**
     * HTML de exemplo da lista de avisos para preview do digest diario.
     */
    private function renderizarListaAvisosExemplo(): string
    {
        $exemplos = [
            ['categoria' => 'Certidão', 'titulo' => 'CND Federal vence em 5 dias', 'detalhes' => 'Receita Federal — Empresa ABC', 'dias' => 5, 'cor' => '#d97706'],
            ['categoria' => 'Procuração', 'titulo' => 'Procuração Ad Judicia vence em 10 dias', 'detalhes' => 'Outorgante: Maria Oliveira', 'dias' => 10, 'cor' => '#d97706'],
            ['categoria' => 'Obrigação', 'titulo' => 'Pagamento da 3ª parcela', 'detalhes' => 'Contrato #123 · Empresa XYZ', 'dias' => 2, 'cor' => '#dc2626'],
        ];

        $html = '<table style="width:100%; border-collapse:collapse;">';
        foreach ($exemplos as $item) {
            $html .= '<tr><td style="padding:12px 0; border-bottom:1px solid #eef0f5;">';
            $html .= '<p style="margin:0; font-size:11px; letter-spacing:.12em; color:#6b7280; text-transform:uppercase;">' . $item['categoria'] . ' · ' . $item['dias'] . ' dia' . ($item['dias'] === 1 ? '' : 's') . '</p>';
            $html .= '<p style="margin:4px 0 0; font-size:15px; font-weight:bold; color:#111;">' . $item['titulo'] . '</p>';
            $html .= '<p style="margin:4px 0 0; font-size:13px; color:#4b5563;">' . $item['detalhes'] . '</p>';
            $html .= '<p style="margin:8px 0 0;"><a href="#" style="display:inline-block; background:' . $item['cor'] . '; color:#fff; padding:6px 14px; border-radius:6px; font-size:12px; font-weight:bold; text-decoration:none;">Acessar item</a></p>';
            $html .= '</td></tr>';
        }
        $html .= '</table>';
        return $html;
    }
}
