<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AiController extends Controller
{
    public function gerarModelo(Request $request)
    {
        $request->validate([
            'descricao' => 'required|string|max:2000',
            'categoria' => 'nullable|string|max:255',
            'partes' => 'nullable|array',
            'variaveis' => 'nullable|array',
        ]);

        $descricao = $request->input('descricao');
        $categoria = $request->input('categoria', '');
        $partes = $request->input('partes', []);
        $variaveis = $request->input('variaveis', []);

        $partesTexto = '';
        if (!empty($partes)) {
            $partesTexto = "\n\nPartes envolvidas:\n";
            foreach ($partes as $i => $parte) {
                $num = $i + 1;
                $partesTexto .= "- PARTE_{$num}: {$parte}\n";
            }
        }

        $variaveisPadrao = \App\Services\AiService::variaveisPadraoTexto();

        $systemPrompt = <<<SYSTEM
Você é um assistente jurídico especializado em gerar modelos de documentos e contratos no Brasil.
Gere documentos profissionais, completos e juridicamente adequados.

RESPONDA APENAS com um JSON válido (sem markdown, sem texto antes/depois) no formato:
{
  "nome": "Título curto e descritivo do modelo (ex: Contrato de Aluguel Residencial)",
  "categoria": "Categoria jurídica curta (1-3 palavras, ex: Locação, Trabalhista, NDA)",
  "descricao": "Descrição em 1-2 frases sobre quando usar este modelo",
  "html": "<O HTML COMPLETO DO DOCUMENTO AQUI>"
}

REGRAS PARA O HTML:
1. Use tags HTML semânticas: <h1>, <h2>, <p>, <strong>, <em>, <ul>, <ol>, <li>, <table>, <tr>, <td>, <th>.
2. Use variáveis no formato {{NOME_DA_VARIAVEL}} para campos dinâmicos.
3. SEMPRE use as VARIÁVEIS PADRÃO listadas abaixo quando o documento referenciar dados de partes (nome, CPF/CNPJ, endereço, e-mail, telefone, representante legal, etc.). Só crie variáveis novas se o conceito NÃO existir na lista padrão.
4. Para valores monetários, datas e prazos use: {{valor_contrato}}, {{data_inicio}}, {{data_fim}}, {{prazo}}, {{local_assinatura}}, {{data_assinatura}} — ou crie no mesmo padrão se precisar.
5. Inclua todas as cláusulas padrão necessárias para o tipo de documento.
6. Inclua cláusula de foro, data e local de assinatura.
7. NÃO inclua tags <html>, <head>, <body> ou <style>.
8. Escape aspas duplas dentro do HTML como \\\".

VARIÁVEIS PADRÃO DO SISTEMA (USAR SEMPRE QUE APLICÁVEL):
{$variaveisPadrao}
SYSTEM;

        if (!empty($variaveis)) {
            $listaVars = implode(', ', array_map(fn($v) => '{{' . $v . '}}', $variaveis));
            $systemPrompt .= "\n\nVARIÁVEIS JÁ DEFINIDAS NESTE MODELO (priorize sobre tudo, use exatamente esses nomes quando aplicável):\n{$listaVars}";
        }

        $prompt = "Gere um modelo de documento/contrato com a seguinte descrição:\n\n{$descricao}";
        if ($categoria) {
            $prompt .= "\n\nCategoria sugerida: {$categoria}";
        }
        $prompt .= $partesTexto;

        try {
            $resposta = IaExecutor::executar(
                null, $request->user(), 'gerar_modelo',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            // Limpar markdown
            $resposta = preg_replace('/^```json?\s*/i', '', $resposta);
            $resposta = preg_replace('/\s*```\s*$/', '', $resposta);
            $resposta = trim($resposta);

            $dados = json_decode($resposta, true);

            // Fallback: se não veio JSON válido, trata como HTML puro
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($dados) || empty($dados['html'])) {
                Log::warning('gerarModelo admin: IA retornou formato inesperado, tratando como HTML puro');
                $html = preg_replace('/^```html?\s*/i', '', $resposta);
                $html = preg_replace('/\s*```\s*$/', '', $html);
                return response()->json([
                    'success' => true,
                    'html' => trim($html),
                    'metadados' => null,
                ]);
            }

            return response()->json([
                'success' => true,
                'html' => $dados['html'],
                'metadados' => [
                    'nome' => $dados['nome'] ?? null,
                    'categoria' => $dados['categoria'] ?? null,
                    'descricao' => $dados['descricao'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Erro ao gerar modelo admin com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao gerar modelo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Avalia o documento atual e retorna feedback/sugestões em texto livre.
     */
    public function avaliar(Request $request)
    {
        $request->validate([
            'html' => 'required|string',
            'foco' => 'nullable|string|max:500',
        ]);

        $systemPrompt = <<<SYSTEM
Você é um advogado revisor experiente em contratos brasileiros.
Receba o HTML de um documento jurídico e faça uma avaliação crítica.

ESTRUTURA DA RESPOSTA (markdown simples, sem HTML):
**✅ Pontos fortes:**
- ...

**⚠️ Riscos / pontos de atenção:**
- ...

**💡 Sugestões de melhoria:**
- ...

**📋 Cláusulas que podem estar faltando:**
- ...

Seja objetivo, técnico e prático. Cite trechos do documento quando relevante.
NÃO retorne o HTML novamente, apenas a avaliação.
SYSTEM;

        $prompt = "Avalie este documento:\n\n" . $request->input('html');
        if ($request->input('foco')) {
            $prompt .= "\n\nFoco específico da análise: " . $request->input('foco');
        }

        try {
            $texto = IaExecutor::executar(
                null, $request->user(), 'avaliar',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            return response()->json(['success' => true, 'texto' => trim($texto)]);
        } catch (\Throwable $e) {
            Log::error('Erro ao avaliar documento admin com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao avaliar documento: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Tirar dúvida sobre cláusulas, termos jurídicos ou aspectos do contrato.
     * Não modifica o documento; apenas responde.
     */
    public function tirarDuvida(Request $request)
    {
        $request->validate([
            'pergunta' => 'required|string|max:1000',
            'contexto' => 'nullable|string|max:8000',
        ]);

        $systemPrompt = <<<SYSTEM
Você é um advogado consultor que ajuda a esclarecer dúvidas sobre contratos brasileiros.
Responda de forma clara, prática e tecnicamente correta, em português do Brasil.

REGRAS:
- Use markdown simples (negrito, listas) — NÃO use HTML.
- Se a dúvida for sobre uma cláusula específica, explique o que ela faz e quando usar.
- Se for um termo jurídico, defina e dê exemplo prático.
- Se houver risco ou pegadinha, mencione.
- Seja objetivo. Não responda mais do que foi perguntado.
- NÃO retorne HTML do documento, apenas a explicação.
SYSTEM;

        $prompt = "Pergunta: " . $request->input('pergunta');
        if ($request->input('contexto')) {
            $prompt .= "\n\nDocumento atual (para contexto, se relevante):\n" . $request->input('contexto');
        }

        try {
            $texto = IaExecutor::executar(
                null, $request->user(), 'chat',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            return response()->json(['success' => true, 'texto' => trim($texto)]);
        } catch (\Throwable $e) {
            Log::error('Erro ao responder duvida admin com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao responder dúvida: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function sugerirClausula(Request $request)
    {
        $request->validate([
            'descricao' => 'required|string|max:1000',
            'contexto' => 'nullable|string|max:5000',
            'variaveis' => 'nullable|array',
        ]);

        $variaveis = $request->input('variaveis', []);

        $systemPrompt = <<<SYSTEM
Você é um assistente jurídico. Gere APENAS o HTML da cláusula solicitada, sem explicações.
Use variáveis no formato {{NOME}} quando apropriado.
Use tags HTML semânticas. Não inclua tags <html>, <head>, <body>.
SYSTEM;

        if (!empty($variaveis)) {
            $listaVars = implode(', ', array_map(fn($v) => '{{' . $v . '}}', $variaveis));
            $systemPrompt .= "\n\nVARIÁVEIS JÁ DEFINIDAS NO MODELO (use exatamente esses nomes quando aplicável):\n{$listaVars}\nSe precisar de variáveis adicionais, pode criar novas no mesmo formato {{NOME}}, mas priorize usar as já existentes.";
        }

        $prompt = "Gere uma cláusula contratual: {$request->input('descricao')}";
        if ($request->input('contexto')) {
            $prompt .= "\n\nContexto do documento:\n{$request->input('contexto')}";
        }

        try {
            $html = IaExecutor::executar(
                null, $request->user(), 'sugerir_clausula',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            $html = preg_replace('/^```html?\s*/i', '', $html);
            $html = preg_replace('/\s*```\s*$/', '', $html);
            $html = trim($html);

            return response()->json(['success' => true, 'html' => $html]);
        } catch (\Throwable $e) {
            Log::error('Erro ao sugerir clausula admin com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao gerar cláusula: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function melhorar(Request $request)
    {
        $request->validate([
            'html' => 'required|string',
            'instrucao' => 'required|string|max:1000',
            'variaveis' => 'nullable|array',
        ]);

        $variaveis = $request->input('variaveis', []);

        $systemPrompt = <<<SYSTEM
Você é um assistente jurídico especializado em melhorar documentos legais brasileiros.
Receba o HTML de um documento/contrato e aplique as melhorias solicitadas.

REGRAS:
1. Retorne APENAS o HTML completo do documento melhorado, sem explicações.
2. Mantenha todas as variáveis {{VARIAVEL}} existentes.
3. Mantenha a estrutura e formatação HTML.
4. Não inclua tags <html>, <head>, <body> ou <style>.
5. Aplique apenas as alterações solicitadas, preservando o restante.
SYSTEM;

        if (!empty($variaveis)) {
            $listaVars = implode(', ', array_map(fn($v) => '{{' . $v . '}}', $variaveis));
            $systemPrompt .= "\n\nVARIÁVEIS JÁ DEFINIDAS NO MODELO (use exatamente esses nomes):\n{$listaVars}\nNÃO remova ou renomeie essas variáveis. Se precisar de novas, crie no mesmo formato {{NOME}}.";
        }

        $prompt = "Documento atual:\n\n{$request->input('html')}\n\nInstrução de melhoria: {$request->input('instrucao')}";

        try {
            $html = IaExecutor::executar(
                null, $request->user(), 'melhorar',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            $html = preg_replace('/^```html?\s*/i', '', $html);
            $html = preg_replace('/\s*```\s*$/', '', $html);
            $html = trim($html);

            return response()->json(['success' => true, 'html' => $html]);
        } catch (\Throwable $e) {
            Log::error('Erro ao melhorar documento admin com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao melhorar documento: ' . $e->getMessage(),
            ], 500);
        }
    }
}
