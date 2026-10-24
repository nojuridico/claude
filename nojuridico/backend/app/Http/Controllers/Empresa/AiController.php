<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AiController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * Resolve o empresa_id da requisicao (header X-Empresa-Id ou primeira empresa do usuario).
     */
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }


    public function gerarModelo(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'modelos.cadastrar')) {
            return $erro;
        }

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

REGRAS IMPORTANTES:
1. Gere APENAS o conteúdo HTML do documento, sem explicações antes ou depois.
2. Use tags HTML semânticas: <h1>, <h2>, <p>, <strong>, <em>, <ul>, <ol>, <li>, <table>, <tr>, <td>, <th>.
3. Use variáveis no formato {{NOME_DA_VARIAVEL}} para campos dinâmicos.
4. SEMPRE use as VARIÁVEIS PADRÃO listadas abaixo quando o documento referenciar dados de partes (nome, CPF/CNPJ, endereço, e-mail, telefone, representante legal, etc.). Só crie variáveis novas se o conceito NÃO existir na lista padrão.
5. Para valores monetários, datas e prazos use: {{valor_contrato}}, {{data_inicio}}, {{data_fim}}, {{prazo}}, {{local_assinatura}}, {{data_assinatura}} — ou crie no mesmo padrão se precisar.
6. Inclua todas as cláusulas padrão necessárias para o tipo de documento.
7. Inclua cláusula de foro, data e local de assinatura.
8. O HTML deve ser limpo, bem formatado e pronto para uso em um editor rich text.
9. NÃO inclua tags <html>, <head>, <body> ou <style>. Apenas o conteúdo do corpo do documento.

VARIÁVEIS PADRÃO DO SISTEMA (USAR SEMPRE QUE APLICÁVEL):
{$variaveisPadrao}
SYSTEM;

        if (!empty($variaveis)) {
            $listaVars = implode(', ', array_map(fn($v) => '{{' . $v . '}}', $variaveis));
            $systemPrompt .= "\n\nVARIÁVEIS JÁ DEFINIDAS NESTE MODELO (priorize sobre tudo, use exatamente esses nomes quando aplicável):\n{$listaVars}";
        }

        $prompt = "Gere um modelo de documento/contrato com a seguinte descrição:\n\n{$descricao}";

        if ($categoria) {
            $prompt .= "\n\nCategoria: {$categoria}";
        }

        $prompt .= $partesTexto;

        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
            }
            $html = IaExecutor::executar(
                $empresaId, $request->user(), 'gerar_modelo',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            // Limpar possíveis blocos de código markdown
            $html = preg_replace('/^```html?\s*/i', '', $html);
            $html = preg_replace('/\s*```\s*$/', '', $html);
            $html = trim($html);

            return response()->json([
                'success' => true,
                'html' => $html,
            ]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao gerar modelo com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao gerar modelo: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function sugerirClausula(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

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
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
            }
            $html = IaExecutor::executar(
                $empresaId, $request->user(), 'sugerir_clausula',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            $html = preg_replace('/^```html?\s*/i', '', $html);
            $html = preg_replace('/\s*```\s*$/', '', $html);
            $html = trim($html);

            return response()->json([
                'success' => true,
                'html' => $html,
            ]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao sugerir cláusula com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao gerar cláusula: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function melhorar(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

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
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
            }
            $html = IaExecutor::executar(
                $empresaId, $request->user(), 'melhorar',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            $html = preg_replace('/^```html?\s*/i', '', $html);
            $html = preg_replace('/\s*```\s*$/', '', $html);
            $html = trim($html);

            return response()->json([
                'success' => true,
                'html' => $html,
            ]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao melhorar documento com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao melhorar documento: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sugere a função de cada PARTE_X com base no conteúdo do modelo
     * POST /empresa/ai/sugerir-funcao-partes
     */
    public function sugerirFuncaoPartes(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $request->validate([
            'conteudo'  => 'required|string',
            'partes'    => 'required|array',   // ex: ['PARTE_1', 'PARTE_2', ...]
        ]);

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $conteudo = strip_tags($request->input('conteudo'));
        $conteudo = html_entity_decode($conteudo);
        // Limitar conteúdo para não exceder tokens
        if (mb_strlen($conteudo) > 8000) {
            $conteudo = mb_substr($conteudo, 0, 8000) . '...';
        }

        $partesStr = implode(', ', $request->input('partes'));

        $prompt = <<<PROMPT
Analise o texto abaixo e identifique a função/papel de cada parte no contrato.

As partes presentes são: {$partesStr}

Texto do contrato:
---
{$conteudo}
---

Retorne SOMENTE um JSON válido no formato abaixo, sem explicações, sem markdown, sem texto adicional:
{"PARTE_1":"Contratante","PARTE_2":"Contratado"}

Regras:
- Use nomes curtos e objetivos (ex: Contratante, Contratado, Vendedor, Comprador, Locador, Locatário, Fiador, Testemunha, Interveniente, Cessionário, Cedente, Devedor, Credor, Avalista)
- Só inclua as partes que realmente aparecem no texto
- Se não conseguir identificar, use "Parte N" como fallback
PROMPT;

        try {
            $resposta = IaExecutor::executar(
                $empresaId, $request->user(), 'sugerir_funcao_partes',
                fn (AiService $s) => $s->gerarTexto($prompt, 'Você é um assistente jurídico especializado em análise de contratos brasileiros. Responda sempre com JSON puro, sem markdown.')
            )->texto;

            // Limpar possível markdown ```json ... ```
            $resposta = trim($resposta);
            $resposta = preg_replace('/^```(?:json)?\s*/i', '', $resposta);
            $resposta = preg_replace('/\s*```$/', '', $resposta);

            $funcoes = json_decode($resposta, true);

            if (!is_array($funcoes)) {
                return response()->json(['success' => false, 'message' => 'IA não retornou JSON válido'], 422);
            }

            return response()->json(['success' => true, 'funcoes' => $funcoes]);

        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao sugerir funções de partes com IA', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Erro ao consultar IA: ' . $e->getMessage()], 500);
        }
    }
}
