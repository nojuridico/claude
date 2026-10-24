<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EmailTemplateController extends Controller
{
    /**
     * Lista todos os templates da empresa
     */
    public function index()
    {
        $empresaId = Auth::user()->empresa_id;

        // Buscar templates existentes
        $templates = EmailTemplate::where('empresa_id', $empresaId)->get();

        // Montar resposta com todos os tipos (existentes ou padrão)
        $tiposDisponiveis = EmailTemplate::getTiposDisponiveis();
        $resultado = [];

        foreach ($tiposDisponiveis as $tipo => $label) {
            $templateExistente = $templates->firstWhere('tipo', $tipo);

            if ($templateExistente) {
                $resultado[] = [
                    'id' => $templateExistente->id,
                    'tipo' => $tipo,
                    'label' => $label,
                    'assunto' => $templateExistente->assunto,
                    'corpo' => $templateExistente->corpo,
                    'rodape' => $templateExistente->rodape,
                    'ativo' => $templateExistente->ativo,
                    'personalizado' => true,
                    'variaveis' => EmailTemplate::VARIAVEIS[$tipo] ?? [],
                ];
            } else {
                $padrao = EmailTemplate::TEMPLATES_PADRAO[$tipo] ?? [];
                $resultado[] = [
                    'id' => null,
                    'tipo' => $tipo,
                    'label' => $label,
                    'assunto' => $padrao['assunto'] ?? '',
                    'corpo' => $padrao['corpo'] ?? '',
                    'rodape' => $padrao['rodape'] ?? '',
                    'ativo' => true,
                    'personalizado' => false,
                    'variaveis' => EmailTemplate::VARIAVEIS[$tipo] ?? [],
                ];
            }
        }

        return response()->json($resultado);
    }

    /**
     * Salva ou atualiza um template
     */
    public function store(Request $request)
    {
        $request->validate([
            'tipo' => 'required|string|in:' . implode(',', array_keys(EmailTemplate::getTiposDisponiveis())),
            'assunto' => 'required|string|max:255',
            'corpo' => 'required|string',
            'rodape' => 'nullable|string',
        ]);

        $empresaId = Auth::user()->empresa_id;

        $template = EmailTemplate::updateOrCreate(
            [
                'empresa_id' => $empresaId,
                'tipo' => $request->tipo,
            ],
            [
                'assunto' => $request->assunto,
                'corpo' => $request->corpo,
                'rodape' => $request->rodape,
                'ativo' => true,
            ]
        );

        return response()->json([
            'message' => 'Template salvo com sucesso!',
            'template' => $template,
        ]);
    }

    /**
     * Restaura um template para o padrão
     */
    public function restaurarPadrao(Request $request, string $tipo)
    {
        $empresaId = Auth::user()->empresa_id;

        // Remove o template personalizado (voltará a usar o padrão)
        EmailTemplate::where('empresa_id', $empresaId)
            ->where('tipo', $tipo)
            ->delete();

        $padrao = EmailTemplate::TEMPLATES_PADRAO[$tipo] ?? [];

        return response()->json([
            'message' => 'Template restaurado para o padrão!',
            'template' => [
                'tipo' => $tipo,
                'assunto' => $padrao['assunto'] ?? '',
                'corpo' => $padrao['corpo'] ?? '',
                'rodape' => $padrao['rodape'] ?? '',
                'personalizado' => false,
            ],
        ]);
    }

    /**
     * Preview do template com dados de exemplo
     */
    public function preview(Request $request)
    {
        $request->validate([
            'tipo' => 'required|string',
            'assunto' => 'required|string',
            'corpo' => 'required|string',
            'rodape' => 'nullable|string',
        ]);

        $empresaId = Auth::user()->empresa_id;
        $empresa = Auth::user()->empresa;

        // Criar template temporário para preview
        $template = new EmailTemplate();
        $template->assunto = $request->assunto;
        $template->corpo = $request->corpo;
        $template->rodape = $request->rodape ?? '';

        // Dados de exemplo para preview
        $dadosExemplo = $this->getDadosExemplo($request->tipo, $empresa->nome ?? 'Empresa Exemplo');

        $resultado = $template->substituirVariaveis($dadosExemplo);

        return response()->json($resultado);
    }

    /**
     * Retorna dados de exemplo para preview
     */
    private function getDadosExemplo(string $tipo, string $nomeEmpresa): array
    {
        $base = [
            '{{NOME_EMPRESA}}' => $nomeEmpresa,
        ];

        switch ($tipo) {
            case EmailTemplate::TIPO_USUARIO_CRIADO:
                return array_merge($base, [
                    '{{NOME_USUARIO}}' => 'João da Silva',
                    '{{EMAIL}}' => 'joao@exemplo.com',
                    '{{SENHA}}' => 'Abc@12345',
                ]);

            case EmailTemplate::TIPO_ALERTA_DIGEST:
                return array_merge($base, [
                    '{{NOME_USUARIO}}' => 'João da Silva',
                    '{{NOME_SISTEMA}}' => 'NoJurídico',
                    '{{QTD_AVISOS}}' => '3',
                    '{{PLURAL_AVISOS}}' => 's',
                    '{{LISTA_AVISOS}}' => $this->renderizarListaAvisosExemplo(),
                ]);

            case EmailTemplate::TIPO_RECUPERACAO_SENHA:
                return array_merge($base, [
                    '{{NOME_USUARIO}}' => 'João da Silva',
                    '{{EMAIL}}' => 'joao@exemplo.com',
                    '{{SENHA_TEMPORARIA}}' => 'Abc1Xyz9',
                    '{{URL_SISTEMA}}' => config('app.url'),
                ]);

            case EmailTemplate::TIPO_OBRIGACAO_CADASTRADA:
                return array_merge($base, [
                    '{{NOME_USUARIO}}' => 'João da Silva',
                    '{{DOCUMENTO_TITULO}}' => 'Contrato de Prestação de Serviços',
                    '{{OBRIGACAO_DESCRICAO}}' => 'Pagamento da parcela mensal',
                    '{{DATA_VALIDADE}}' => now()->addDays(30)->format('d/m/Y'),
                    '{{ALERTA_DIAS}}' => '30, 7 dias antes',
                    '{{DATA_CADASTRO}}' => now()->format('d/m/Y H:i'),
                    '{{URL_DOCUMENTO}}' => config('app.frontend_url', config('app.url')) . '/login?redirect=%2Farquivos',
                    '{{URL_SISTEMA}}' => config('app.frontend_url', config('app.url')),
                ]);

            default:
                return $base;
        }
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
