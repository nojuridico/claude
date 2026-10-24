<?php

namespace App\Services;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Services\Ia\RespostaIA;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiService
{
    protected AiConfig $config;

    /**
     * A acao que esta sendo executada (`config/ia.php`), quando quem chamou
     * informou -- `IaExecutor` informa sempre. Serve so para o teto de tokens
     * por acao (`maxTokens()`); null mantem o comportamento antigo, o valor
     * unico da config.
     */
    protected ?string $acao = null;

    public function __construct(?AiConfig $config = null)
    {
        if (!$config) {
            throw new \RuntimeException('Nenhuma configuração de IA fornecida. Use AiService::paraEmpresa($empresaId) ou injete um AiConfig.');
        }

        $this->config = $config;

        if ($this->config->provider !== 'openai') {
            throw new \RuntimeException('Gemini está desativado neste ambiente. Configure e ative um provedor OpenAI.');
        }
    }

    /**
     * Cria um AiService com a chave que esta empresa escolheu usar.
     *
     * Modelo hibrido: `ia_origem = propria` usa a chave da propria empresa,
     * `plataforma` (o default) usa a unica chave da NoJuridico. Quem resolve e
     * `AiConfig::paraEmpresa` — aqui so fica o tratamento do caso sem config,
     * que e diferente nos dois lados.
     */
    public static function paraEmpresa(?int $empresaId): self
    {
        $config = AiConfig::paraEmpresa($empresaId);

        if (!$config) {
            if ($empresaId !== null && Empresa::iaOrigemDe($empresaId) === Empresa::IA_PROPRIA) {
                // Aqui a mensagem PODE ser especifica: a empresa escolheu usar
                // a chave dela e tem acesso a tela onde se cadastra a chave.
                // Nada de cair na chave da plataforma — ver AiConfig::paraEmpresa.
                throw new \RuntimeException('A chave de IA da sua empresa não está ativa. Cadastre-a em Configurações > IA ou volte a usar os créditos da NoJurídico.');
            }

            // Detalhe operacional so no log: a mensagem da excecao pode vazar
            // para a resposta HTTP (controllers de Empresa devolvem
            // $e->getMessage() ao usuario) e a falta da chave da plataforma e
            // problema nosso, nao dele.
            Log::error('IA: nenhuma configuração ativa na plataforma', ['empresa_id' => $empresaId]);
            throw new \RuntimeException('O assistente de IA está temporariamente indisponível. Tente de novo em alguns minutos.');
        }

        return new self($config);
    }

    /**
     * Atalho para configuracao da plataforma. Com a chave unica, e a mesma
     * configuracao devolvida por paraEmpresa() para qualquer empresa.
     */
    public static function paraAdmin(): self
    {
        return self::paraEmpresa(null);
    }

    /**
     * A configuracao de IA em uso por este servico. Existe para inspecao
     * (testes, diagnostico) — o uso normal e via gerarTexto/analisarDocumento.
     */
    public function configAtual(): AiConfig
    {
        return $this->config;
    }

    /**
     * Diz a este servico QUAL acao ele esta executando, para que o teto de
     * tokens da resposta possa ser o da acao (`config/ia.php`,
     * `max_tokens_por_acao`) e nao o unico valor da config.
     *
     * `IaExecutor::executar()` chama isto para toda chamada de IA do sistema
     * -- nenhum chamador precisa lembrar.
     */
    public function paraAcao(?string $acao): self
    {
        $this->acao = $acao;

        return $this;
    }

    /**
     * O teto de tokens da resposta desta chamada: o MAIOR entre o que a acao
     * declara em `config/ia.php` e o que a config de IA traz.
     *
     * O maior, e nao o da acao: o numero da acao e o piso do que ela precisa
     * para nao voltar truncada (uma alteracao contratual consolidada nao cabe
     * em 4096), mas uma config deliberadamente mais alta continua valendo --
     * assim esta mudanca nunca faz uma acao caber em menos do que cabia antes.
     */
    protected function maxTokens(): int
    {
        $daConfig = (int) $this->config->max_tokens;
        $daAcao = $this->acao !== null
            ? (int) config("ia.max_tokens_por_acao.{$this->acao}", 0)
            : 0;

        return max($daConfig, $daAcao);
    }

    /**
     * Deteccao CENTRAL de "modelo de raciocinio" -- unico lugar da classe que
     * conhece os prefixos (`gpt-5`, `o1`, `o3`, `o4`). Esses modelos tem duas
     * diferencas de payload em relacao aos modelos "de chat" tradicionais
     * (gpt-4o e anteriores): recusam `temperature` fora do padrao (a API
     * devolve erro) e usam `reasoning_effort` para controlar o quanto pensam
     * antes de responder. Concentrar a deteccao aqui -- em vez de checar
     * `str_starts_with($this->config->model, 'gpt-5')` em cada um dos pontos
     * que montam payload -- e o que deixa a troca de modelo (ida OU volta)
     * ser so a troca do nome em `ai_configs.model`, sem caca a condicional
     * espalhada pelo arquivo.
     */
    /**
     * Falha da OpenAI vira excecao. 429 ganha excecao propria
     * (`ProvedorIaLimiteException`), que o handler global transforma numa
     * mensagem clara -- o resto continua como antes.
     */
    protected function lancarFalhaOpenAi(\Illuminate\Http\Client\Response $response): never
    {
        if ($response->status() === 429) {
            $retryAfter = $response->header('retry-after');

            throw new \App\Exceptions\ProvedorIaLimiteException(
                semSaldo: $response->json('error.code') === 'insufficient_quota',
                chaveDaEmpresa: $this->config->empresa_id !== null,
                tentarEmSegundos: is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null,
            );
        }

        throw new \RuntimeException('Erro na API OpenAI: ' . $response->status());
    }

    protected function ehModeloDeRaciocinio(): bool
    {
        // GPT da geracao 5 em diante e a serie `o` (o1, o3, o4...). Por
        // geracao e nao por lista de prefixos: a lista antiga (`gpt-5`, `o1`,
        // `o3`, `o4`) nao reconhecia o `gpt-6-luna`, lancado em 23/09. Tratado
        // como modelo antigo, ele receberia `temperature` e, no chat com
        // ferramentas, ficaria sem o `reasoning_effort = none` que a API exige
        // — a mesma recusa que ja derrubou o chat no 5.6. Com a deteccao por
        // geracao, o proximo lancamento nao repete o defeito.
        return (bool) preg_match('/^(o\d|gpt-(?:[5-9]|[1-9]\d)(?:\D|$))/', (string) $this->config->model);
    }

    /**
     * O esforco de raciocinio para a ACAO atual (`$this->acao`, ver
     * `paraAcao()`), configuravel em `config/ia.php`
     * (`reasoning_effort_por_acao`). Sem entrada para a acao -- ou chamada
     * fora do `IaExecutor`, que e quem sempre informa a acao -- cai no
     * padrao `low`: e o nivel mais barato e mais rapido, adequado para as
     * acoes de classificacao/sugestao/OCR que sao a maioria do volume; so as
     * duas acoes societarias que redigem/conferem documento juridico (custo
     * de erro alto) pedem `medium` explicitamente em config/ia.php.
     */
    protected function reasoningEffort(): string
    {
        $chave = $this->acao !== null ? "ia.reasoning_effort_por_acao.{$this->acao}" : null;
        $doConfig = $chave !== null ? config($chave) : null;

        return (string) ($doConfig ?? 'low');
    }

    /**
     * Os parametros de geracao comuns a toda chamada de `/chat/completions`,
     * centralizados para que as diferencas entre modelo de raciocinio e
     * modelo tradicional (ver `ehModeloDeRaciocinio()`) sejam resolvidas UMA
     * vez, nao nos 6 pontos deste arquivo que montam payload:
     *
     * - `max_completion_tokens` no lugar do `max_tokens` legado -- a OpenAI
     *   marcou `max_tokens` obsoleto para `/chat/completions` e os modelos de
     *   raciocinio so aceitam o nome novo; o nome novo funciona em qualquer
     *   modelo atual (inclusive gpt-4o), entao a troca e segura nos dois
     *   sentidos.
     * - Modelo de raciocinio: manda `reasoning_effort`, NAO manda
     *   `temperature` (a API recusa valor fora do padrao nesses modelos).
     * - Modelo tradicional: mantem `temperature` exatamente como antes --
     *   `$temperaturaFixa` deixa `callOpenAIWithFile` continuar fixando 0.1
     *   (determinismo na leitura de arquivo) so quando o modelo aceita o
     *   parametro.
     *
     * @return array<string, int|float|string>
     */
    protected function parametrosDeGeracao(?float $temperaturaFixa = null): array
    {
        $parametros = ['max_completion_tokens' => $this->maxTokens()];

        if ($this->ehModeloDeRaciocinio()) {
            $parametros['reasoning_effort'] = $this->reasoningEffort();
        } else {
            $parametros['temperature'] = $temperaturaFixa ?? $this->config->temperature;
        }

        return $parametros;
    }

    /**
     * A resposta veio cortada por bater no teto de tokens?
     *
     * O `/chat/completions` da OpenAI diz isso em `choices[].finish_reason =
     * "length"`. Truncamento e causa DIFERENTE de JSON malformado e precisa
     * de mensagem propria: sem isso, quem gerou a minuta le "a resposta nao e
     * um JSON valido" e vai investigar formato quando o problema e tamanho.
     *
     * Aceitamos tambem `stop_reason`/`max_tokens` porque provedores
     * compativeis com a API da OpenAI (e a propria Responses API) usam esses
     * nomes -- `api_url` e configuravel por empresa.
     *
     * @param  array<string, mixed>  $data
     */
    protected function extrairTruncamento(array $data): bool
    {
        $motivo = $data['choices'][0]['finish_reason']
            ?? $data['choices'][0]['stop_reason']
            ?? $data['stop_reason']
            ?? $data['incomplete_details']['reason']
            ?? null;

        return in_array($motivo, ['length', 'max_tokens', 'max_output_tokens'], true);
    }

    /**
     * O `finish_reason` cru (mesmas fontes de `extrairTruncamento()`, sem
     * reduzir a bool) -- so para diagnostico, ver `RespostaIA::
     * $finishReason`.
     *
     * @param  array<string, mixed>  $data
     */
    protected function extrairFinishReason(array $data): ?string
    {
        $motivo = $data['choices'][0]['finish_reason']
            ?? $data['choices'][0]['stop_reason']
            ?? $data['stop_reason']
            ?? $data['incomplete_details']['reason']
            ?? null;

        return $motivo !== null ? (string) $motivo : null;
    }

    /**
     * Fatia de `tokensEntrada` que veio do cache do provedor
     * (`usage.prompt_tokens_details.cached_tokens`) -- so modelos de
     * raciocinio mandam esse bloco. Null quando ausente (ver docblock de
     * `RespostaIA::$tokensCacheEntrada` para o porque de null e nao 0).
     *
     * @param  array<string, mixed>|null  $usage
     */
    private function extrairCacheEntrada(?array $usage): ?int
    {
        return isset($usage['prompt_tokens_details']['cached_tokens'])
            ? (int) $usage['prompt_tokens_details']['cached_tokens']
            : null;
    }

    /**
     * Tokens de raciocinio dentro de `tokensSaida`
     * (`usage.completion_tokens_details.reasoning_tokens`). So diagnostico
     * (ver docblock de `RespostaIA::$tokensRaciocinio`).
     *
     * @param  array<string, mixed>|null  $usage
     */
    private function extrairRaciocinio(?array $usage): ?int
    {
        return isset($usage['completion_tokens_details']['reasoning_tokens'])
            ? (int) $usage['completion_tokens_details']['reasoning_tokens']
            : null;
    }

    public function gerarTexto(string $prompt, ?string $systemPrompt = null): RespostaIA
    {
        return $this->callOpenAI($prompt, $systemPrompt);
    }

    /**
     * Chat com historico: recebe as mensagens ja no formato `{role, content}`
     * (role = 'user'|'assistant'), alternadas, e monta o array `messages`
     * completo (com o system prompt na frente, se houver).
     *
     * Metodo novo, apartado de gerarTexto/callOpenAI de proposito: 18
     * chamadores dependem da assinatura de prompt unico existente, e nao ha
     * motivo pra mexer nela so porque o chat precisa de historico.
     *
     * @param  array<int, array{role: string, content: string}>  $mensagens
     */
    public function conversar(array $mensagens, ?string $systemPrompt = null): RespostaIA
    {
        return $this->callOpenAIChat($mensagens, $systemPrompt);
    }

    /**
     * Chat com "function calling" FECHADO: o modelo pode pedir para rodar uma
     * das ferramentas em `$ferramentas` antes de responder, mas nunca gera
     * SQL nem escolhe livremente o que ler -- quem executa e `$executor`,
     * fornecido por quem chamou (ver App\Services\Ia\Ferramentas), nunca o
     * modelo.
     *
     * ATE `MAX_RODADAS_FERRAMENTAS` idas OFERECENDO `tools`, e mais UMA ida
     * final FORCADA sem `tools` quando alguma dessas rodadas ainda pediu
     * ferramenta (no maximo `MAX_RODADAS_FERRAMENTAS + 1` idas ao todo). Isto
     * substitui o desenho antigo (no maximo DUAS idas, a 2a sempre sem
     * `tools`), que causou um defeito confirmado em produção com o Luna: a
     * pergunta "algum documento trata de auxílio home office? qual o valor?"
     * fazia o modelo pedir `buscar_em_documentos`, e a 2a ida -- ja sem
     * `tools`, como o desenho antigo forcava -- caia bem no meio do fluxo de
     * DUAS ferramentas que `buscar_em_documentos`/`ler_documento` (e o
     * system prompt do chat, em `IaChatController::INSTRUCAO_FERRAMENTAS`)
     * ensinam ("buscar candidatos, DEPOIS ler para confirmar"): o modelo
     * queria pedir `ler_documento` e nao podia, entao devolvia uma promessa
     * ("vou confirmar antes de prosseguir") em vez do valor que estava no
     * documento. Com multiplas rodadas, o modelo busca (rodada 1), le
     * (rodada 2) e SO ENTAO responde (rodada 3, que nem precisa ser forcada
     * -- ver o loop em `callOpenAIChatComFerramentas`).
     *
     * Cada rodada que EXECUTA ferramenta soma caracteres de resultado a um
     * orcamento por troca (`ORCAMENTO_CARACTERES_FERRAMENTAS`); ao esgotar,
     * a proxima chamada de ferramenta pedida pelo modelo NAO executa de
     * verdade -- devolve um aviso dizendo que o orcamento acabou e que ele
     * deve responder com o que ja tem, e este metodo forca a ida final (sem
     * `tools`) do mesmo jeito que forcaria por ter batido o teto de rodadas.
     * Isso impede que uma sequencia de leituras de documento grande (ver
     * `LerDocumentoFerramenta::LIMITE_CARACTERES`, 200.000 por chamada)
     * inflacione sem limite o contexto reenviado a cada rodada seguinte.
     *
     * `tokensEntrada`/`tokensSaida`/`tokensCacheEntrada`/`tokensRaciocinio`
     * da `RespostaIA` devolvida sao a SOMA de TODAS as idas que de fato
     * aconteceram -- e o gasto real ao provedor, e o numero que
     * `custo_centavos` usa pra medir margem.
     *
     * @param  array<int, array{role: string, content: string}>  $mensagens
     * @param  array<int, array{name: string, description: string, parameters: array<string, mixed>}>  $ferramentas
     * @param  callable(string $nome, array<string, mixed> $argumentos): array<string, mixed>  $executor
     */
    public function conversarComFerramentas(array $mensagens, ?string $systemPrompt, array $ferramentas, callable $executor): RespostaIA
    {
        return $this->callOpenAIChatComFerramentas($mensagens, $systemPrompt, $ferramentas, $executor);
    }

    /**
     * Retorna a lista de variaveis padrao do sistema em formato de texto pronto pra
     * ser inserido em prompts da IA. Usado pelos endpoints de "gerar modelo" para
     * que a IA prefira essas variaveis ao inves de inventar novas.
     */
    public static function variaveisPadraoTexto(): string
    {
        $blocos = [];
        $camposParte = [
            'nome' => 'Nome completo (PF) ou nome fantasia (PJ)',
            'tipo' => 'Tipo (PF ou PJ)',
            'documento' => 'CPF (PF) ou CNPJ (PJ)',
            'razao_social' => 'Razão social (PJ)',
            'nome_fantasia' => 'Nome fantasia (PJ)',
            'representante_legal_nome' => 'Nome do representante legal (PJ)',
            'documento_representante_legal' => 'CPF do representante legal (PJ)',
            'estado_civil' => 'Estado civil (PF)',
            'regime_casamento' => 'Regime de casamento (PF)',
            'profissao' => 'Profissão (PF)',
            'nacionalidade' => 'Nacionalidade (PF)',
            'email' => 'E-mail',
            'telefone' => 'Telefone',
            'cep' => 'CEP',
            'logradouro' => 'Logradouro',
            'numero' => 'Número',
            'complemento' => 'Complemento',
            'bairro' => 'Bairro',
            'cidade' => 'Cidade',
            'uf' => 'UF',
            'conjuge_nome' => 'Nome do cônjuge',
            'conjuge_documento' => 'CPF do cônjuge',
            'conjuge_email' => 'E-mail do cônjuge',
            'conjuge_telefone' => 'Telefone do cônjuge',
            'conjuge_nacionalidade' => 'Nacionalidade do cônjuge',
            'conjuge_profissao' => 'Profissão do cônjuge',
            'conjuge_cep' => 'CEP do cônjuge',
            'conjuge_logradouro' => 'Logradouro do cônjuge',
            'conjuge_numero' => 'Número do endereço do cônjuge',
            'conjuge_complemento' => 'Complemento do endereço do cônjuge',
            'conjuge_bairro' => 'Bairro do cônjuge',
            'conjuge_cidade' => 'Cidade do cônjuge',
            'conjuge_uf' => 'UF do cônjuge',
        ];
        for ($i = 1; $i <= 15; $i++) {
            $linhas = ["PARTE {$i}:"];
            foreach ($camposParte as $campo => $descricao) {
                $linhas[] = "  - {{PARTE_{$i}_{$campo}}} — {$descricao}";
            }
            $blocos[] = implode("\n", $linhas);
        }
        $assinaturas = [];
        for ($i = 1; $i <= 15; $i++) {
            $assinaturas[] = "{{ASSINATURA_{$i}}}";
        }
        $blocos[] = "ASSINATURAS DIGITAIS:\n  " . implode(', ', $assinaturas);
        $blocos[] = "OUTRAS COMUNS:\n  - {{valor_contrato}}, {{data_inicio}}, {{data_fim}}, {{prazo}}, {{local_assinatura}}, {{data_assinatura}}, {{objeto}}, {{descricao}}";
        return implode("\n\n", $blocos);
    }

    /**
     * Analisa um documento (PDF/imagem) enviando o arquivo como base64 para a IA.
     */
    public function analisarDocumento(string $filePath, string $mimeType, string $prompt, ?string $systemPrompt = null): RespostaIA
    {
        return $this->callOpenAIWithFile($filePath, $mimeType, $prompt, $systemPrompt);
    }

    // Codigo morto: o construtor rejeita provider !== 'openai', entao
    // callGemini/callGeminiWithFile nunca sao chamados. Mantidos como estao
    // (assinatura ainda devolvendo string) para nao mudar codigo que nao
    // executa e nao adicionar risco a esta tarefa.
    protected function callGeminiWithFile(string $filePath, string $mimeType, string $prompt, ?string $systemPrompt): string
    {
        $baseUrl = $this->config->api_url ?: 'https://generativelanguage.googleapis.com/v1beta';
        $url = rtrim($baseUrl, '/') . '/models/' . $this->config->model . ':generateContent';

        $fileData = base64_encode(file_get_contents($filePath));

        $contents = [];

        if ($systemPrompt) {
            $contents[] = [
                'role' => 'user',
                'parts' => [['text' => $systemPrompt]],
            ];
            $contents[] = [
                'role' => 'model',
                'parts' => [['text' => 'Entendido. Vou seguir essas instruções.']],
            ];
        }

        $contents[] = [
            'role' => 'user',
            'parts' => [
                [
                    'inline_data' => [
                        'mime_type' => $mimeType,
                        'data' => $fileData,
                    ],
                ],
                ['text' => $prompt],
            ],
        ];

        $maxRetries = 3;
        $response = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $response = Http::timeout(180)
                ->withoutVerifying()
                ->withQueryParameters(['key' => $this->config->api_key])
                ->post($url, [
                    'contents' => $contents,
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'maxOutputTokens' => $this->config->max_tokens,
                    ],
                ]);

            if ($response->successful() || $response->status() < 500) {
                break;
            }

            Log::warning("Gemini API tentativa {$attempt}/{$maxRetries} falhou (file)", ['status' => $response->status()]);
            if ($attempt < $maxRetries) {
                sleep($attempt * 2);
            }
        }

        if (!$response->successful()) {
            Log::error('Gemini API error (file analysis)', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException('Erro na API Gemini: ' . $response->status());
        }

        $data = $response->json();

        return $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    }

    protected function callGemini(string $prompt, ?string $systemPrompt): string
    {
        $baseUrl = $this->config->api_url ?: 'https://generativelanguage.googleapis.com/v1beta';
        $url = rtrim($baseUrl, '/') . '/models/' . $this->config->model . ':generateContent';

        $contents = [];

        if ($systemPrompt) {
            $contents[] = [
                'role' => 'user',
                'parts' => [['text' => $systemPrompt]],
            ];
            $contents[] = [
                'role' => 'model',
                'parts' => [['text' => 'Entendido. Vou seguir essas instruções.']],
            ];
        }

        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $prompt]],
        ];

        $maxRetries = 3;
        $response = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $response = Http::timeout(120)
                ->withoutVerifying()
                ->withQueryParameters(['key' => $this->config->api_key])
                ->post($url, [
                    'contents' => $contents,
                    'generationConfig' => [
                        'temperature' => $this->config->temperature,
                        'maxOutputTokens' => $this->config->max_tokens,
                    ],
                ]);

            if ($response->successful() || $response->status() < 500) {
                break;
            }

            Log::warning("Gemini API tentativa {$attempt}/{$maxRetries} falhou", ['status' => $response->status()]);
            if ($attempt < $maxRetries) {
                sleep($attempt * 2);
            }
        }

        if (!$response->successful()) {
            Log::error('Gemini API error', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException('Erro na API Gemini: ' . $response->status());
        }

        $data = $response->json();

        return $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    }

    protected function callOpenAI(string $prompt, ?string $systemPrompt): RespostaIA
    {
        $baseUrl = $this->config->api_url ?: 'https://api.openai.com/v1';
        $url = rtrim($baseUrl, '/') . '/chat/completions';

        $messages = [];

        if ($systemPrompt) {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        $messages[] = ['role' => 'user', 'content' => $prompt];

        $response = Http::timeout(120)
            ->withoutVerifying()
            ->withToken($this->config->api_key)
            ->post($url, array_merge([
                'model' => $this->config->model,
                'messages' => $messages,
            ], $this->parametrosDeGeracao()));

        if (!$response->successful()) {
            Log::error('OpenAI API error', ['status' => $response->status(), 'body' => $response->body()]);
            $this->lancarFalhaOpenAi($response);
        }

        $data = $response->json();
        $texto = $data['choices'][0]['message']['content'] ?? '';
        $usage = $data['usage'] ?? null;

        // Sem `usage`, estimar por tamanho de texto e marcar a linha. Em
        // portugues, ~4 caracteres por token e a aproximacao usual — grosseira,
        // mas honesta, e melhor que registrar zero.
        $temUso = isset($usage['prompt_tokens'], $usage['completion_tokens']);

        return new RespostaIA(
            texto: $texto,
            tokensEntrada: $temUso ? (int) $usage['prompt_tokens'] : (int) ceil(mb_strlen($prompt . $systemPrompt) / 4),
            tokensSaida: $temUso ? (int) $usage['completion_tokens'] : max(1, (int) ceil(mb_strlen($texto) / 4)),
            modelo: $data['model'] ?? $this->config->model,
            medicaoDoProvedor: $temUso,
            truncada: $this->extrairTruncamento($data),
            tokensCacheEntrada: $this->extrairCacheEntrada($usage),
            tokensRaciocinio: $this->extrairRaciocinio($usage),
            finishReason: $this->extrairFinishReason($data),
        );
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $mensagens
     */
    protected function callOpenAIChat(array $mensagens, ?string $systemPrompt): RespostaIA
    {
        $baseUrl = $this->config->api_url ?: 'https://api.openai.com/v1';
        $url = rtrim($baseUrl, '/') . '/chat/completions';

        $messages = [];

        if ($systemPrompt) {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        foreach ($mensagens as $m) {
            $messages[] = ['role' => $m['role'], 'content' => $m['content']];
        }

        $response = Http::timeout(120)
            ->withoutVerifying()
            ->withToken($this->config->api_key)
            ->post($url, array_merge([
                'model' => $this->config->model,
                'messages' => $messages,
            ], $this->parametrosDeGeracao()));

        if (!$response->successful()) {
            Log::error('OpenAI API error (chat)', ['status' => $response->status(), 'body' => $response->body()]);
            $this->lancarFalhaOpenAi($response);
        }

        $data = $response->json();
        $texto = $data['choices'][0]['message']['content'] ?? '';
        $usage = $data['usage'] ?? null;

        $temUso = isset($usage['prompt_tokens'], $usage['completion_tokens']);

        $textoEntradaEstimativa = ($systemPrompt ?? '') . implode(' ', array_column($mensagens, 'content'));

        return new RespostaIA(
            texto: $texto,
            tokensEntrada: $temUso ? (int) $usage['prompt_tokens'] : (int) ceil(mb_strlen($textoEntradaEstimativa) / 4),
            tokensSaida: $temUso ? (int) $usage['completion_tokens'] : max(1, (int) ceil(mb_strlen($texto) / 4)),
            modelo: $data['model'] ?? $this->config->model,
            medicaoDoProvedor: $temUso,
            truncada: $this->extrairTruncamento($data),
            tokensCacheEntrada: $this->extrairCacheEntrada($usage),
            tokensRaciocinio: $this->extrairRaciocinio($usage),
            finishReason: $this->extrairFinishReason($data),
        );
    }

    /**
     * Teto de RODADAS que ainda oferecem `tools` ao modelo (ida que pode
     * voltar com `tool_calls`) numa mesma troca de `conversarComFerramentas`.
     *
     * DEFEITO que motivou existir esta constante (em vez do "no maximo duas
     * idas" antigo, uma com `tools` e outra sem): as ferramentas de busca em
     * documento (`BuscarEmDocumentosFerramenta`, `LerDocumentoFerramenta`) e
     * o system prompt do chat (`IaChatController::INSTRUCAO_FERRAMENTAS`)
     * ensinam um fluxo de DUAS chamadas -- buscar candidatos, DEPOIS ler um
     * deles para confirmar -- mas so havia orcamento para o modelo PEDIR uma
     * ferramenta uma vez; a segunda ida ja vinha sem `tools`, forcando texto
     * antes do modelo poder pedir a leitura que ele mesmo foi instruido a
     * fazer. Resultado observado em staging: o modelo buscava, encontrava o
     * documento certo, e -- impedido de ler -- respondia "vou confirmar
     * antes de prosseguir" em vez do valor que estava no texto.
     *
     * 3 cobre o fluxo desenhado com folga para MAIS um candidato: rodada 1
     * busca, rodada 2 le o candidato mais provavel, rodada 3 ainda pode ler
     * um segundo candidato (ou ja responder, se a leitura da rodada 2
     * confirmou) -- sem precisar da ida forcada abaixo no caso comum. Se o
     * modelo ainda pedir ferramenta na 3a rodada, a ida seguinte (a 4a, no
     * maximo) e FORCADA sem `tools`, ver o loop em
     * `callOpenAIChatComFerramentas`.
     */
    private const MAX_RODADAS_FERRAMENTAS = 3;

    /**
     * Teto de caracteres ACUMULADOS de resultado de ferramenta nesta troca
     * (soma do `content` json-codificado de toda mensagem `role => tool`
     * que este metodo mandar, em TODAS as rodadas).
     *
     * Existe porque `ler_documento` pode devolver, por chamada, ate 200.000
     * caracteres (`LerDocumentoFerramenta::LIMITE_CARACTERES`) -- e, com
     * `MAX_RODADAS_FERRAMENTAS` rodadas, o modelo pode pedir essa leitura
     * mais de uma vez (buscar, ler candidato 1, ler candidato 2) na MESMA
     * troca. Cada resultado de ferramenta fica no historico e e REENVIADO
     * por inteiro em toda rodada seguinte (o `/chat/completions` nao tem
     * memoria entre chamadas -- o contexto inteiro viaja de novo a cada
     * ida), entao sem um teto agregado tres leituras completas poderiam
     * empilhar 600.000 caracteres reenviados repetidamente e, mais adiante
     * na conversa, colidir com o teto de contexto do modelo.
     *
     * 600.000 = 3 x o limite de UMA chamada de `ler_documento` -- da para
     * cobrir exatamente o pior caso comum (as 3 rodadas de
     * MAX_RODADAS_FERRAMENTAS cada uma lendo um documento no limite) sem
     * cortar o fluxo "buscar, ler, ler outro candidato" que motivou o teto
     * de rodadas acima. Em tokens (mesma estimativa grosseira usada no
     * resto do arquivo, ~4 caracteres por token em portugues): ~150.000
     * tokens -- perto de 14% dos 1.050.000 tokens de contexto do Luna,
     * deixando folga generosa mesmo reenviado por rodada, para o system
     * prompt, o historico da conversa (`chat.janela_mensagens`) e a
     * resposta final. Ver o comentario de `chat_com_ferramentas` em
     * config/ia.php para a conta de custo com este teto no pior caso.
     *
     * Ao esgotar, a PROXIMA chamada de ferramenta que o modelo pedir nao
     * executa de verdade (ver o loop abaixo): devolve so um aviso dizendo
     * que o orcamento acabou, e este metodo forca a ida final sem `tools` --
     * o mesmo caminho de quando bate `MAX_RODADAS_FERRAMENTAS`.
     */
    private const ORCAMENTO_CARACTERES_FERRAMENTAS = 600_000;

    /**
     * Mensagem de sistema acrescentada SO na ida final forcada (bateu o teto
     * de rodadas ou o de orcamento de caracteres, ver as duas constantes
     * acima) -- sem ela, o modelo tende a devolver uma promessa ("vou
     * verificar"/"vou confirmar antes de prosseguir") em vez de responder
     * com o que ja levantou, porque ele ainda "quer" consultar mais e so
     * descobre que nao pode ao reparar que `tools` sumiu do payload. Foi
     * literalmente essa promessa (sem o valor pedido) que o usuario recebeu
     * no defeito de staging que motivou esta reescrita -- ver o docblock de
     * MAX_RODADAS_FERRAMENTAS.
     */
    private const INSTRUCAO_RESPOSTA_FINAL_FORCADA = 'O orçamento de consultas desta mensagem acabou (teto de '
        . 'rodadas de ferramenta, ou teto de caracteres consultados). Responda AGORA ao usuário com base só no que '
        . 'você já consultou até aqui -- nunca diga que vai verificar, confirmar ou consultar algo depois; se não '
        . 'foi possível confirmar alguma parte da pergunta, diga isso explicitamente na resposta.';

    /**
     * @param  array<int, array{role: string, content: string}>  $mensagens
     * @param  array<int, array{name: string, description: string, parameters: array<string, mixed>}>  $ferramentas
     * @param  callable(string, array<string, mixed>): array<string, mixed>  $executor
     */
    protected function callOpenAIChatComFerramentas(array $mensagens, ?string $systemPrompt, array $ferramentas, callable $executor): RespostaIA
    {
        $messages = [];

        if ($systemPrompt) {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        foreach ($mensagens as $m) {
            $messages[] = ['role' => $m['role'], 'content' => $m['content']];
        }

        $tools = array_map(static fn (array $f) => [
            'type' => 'function',
            'function' => [
                'name' => $f['name'],
                'description' => $f['description'],
                'parameters' => $f['parameters'],
            ],
        ], $ferramentas);

        $textoEntradaEstimativa = ($systemPrompt ?? '') . implode(' ', array_column($mensagens, 'content'));

        // Uma entrada por ida REAL ao provedor (1 a MAX_RODADAS_FERRAMENTAS+1
        // chamadas de `postChatCompletions`) -- usada no fim para somar
        // tokens/decidir a estimativa de fallback, sem precisar de variavel
        // separada por rodada como o desenho antigo (`$primeira`/`$segunda`).
        $idas = [];

        $fontes = [];

        // Caracteres de `content` das mensagens `tool` ja mandadas nesta
        // troca, somados de TODAS as rodadas -- ver
        // ORCAMENTO_CARACTERES_FERRAMENTAS.
        $caracteresDeFerramentaAcumulados = 0;

        for ($rodada = 1; $rodada <= self::MAX_RODADAS_FERRAMENTAS; $rodada++) {
            $resposta = $this->postChatCompletions($messages, $tools);
            $idas[] = $resposta;

            $chamadas = $resposta['message']['tool_calls'] ?? [];

            if ($chamadas === []) {
                // O modelo respondeu direto nesta rodada -- termina AQUI, sem
                // ida extra. Isto e o que faltava no desenho antigo (uma
                // unica rodada de ferramenta, sempre seguida de uma ida sem
                // `tools`): la, o modelo nunca tinha a chance de encadear
                // "buscar, depois ler" e responder DEPOIS das duas; aqui, se
                // ele decide responder logo na 1a rodada (sem pedir nada) ou
                // so depois de duas idas de ferramenta, o resultado e o
                // mesmo -- o loop simplesmente para quando ele parar de
                // pedir.
                break;
            }

            // Limite de seguranca POR RODADA (preservado do desenho antigo):
            // catalogo fechado, nunca mais chamadas do que ferramentas
            // oferecidas (+folga pequena) -- um modelo alucinando dezenas de
            // tool_calls na mesma resposta nao pode inflar o gasto real ao
            // provedor nem o tamanho da proxima mensagem.
            $chamadas = array_slice($chamadas, 0, max(1, count($ferramentas)) + 2);

            $messages[] = [
                'role' => 'assistant',
                'content' => $resposta['message']['content'] ?? null,
                'tool_calls' => $chamadas,
            ];

            $orcamentoEsgotadoNestaRodada = false;

            foreach ($chamadas as $chamada) {
                $nomeFuncao = (string) ($chamada['function']['name'] ?? '');
                $argumentosBrutos = $chamada['function']['arguments'] ?? '{}';
                $argumentos = json_decode((string) $argumentosBrutos, true);

                if (!is_array($argumentos)) {
                    $argumentos = [];
                }

                if ($caracteresDeFerramentaAcumulados >= self::ORCAMENTO_CARACTERES_FERRAMENTAS) {
                    // O orcamento ja esgotou numa chamada ANTERIOR (mesma
                    // rodada ou rodada passada) -- esta nem chega a rodar
                    // `$executor`, pra nao crescer mais o contexto reenviado,
                    // e marca a rodada como esgotada: a ida seguinte, mais
                    // abaixo, sera a final forcada (mesmo caminho de bater
                    // MAX_RODADAS_FERRAMENTAS).
                    $resultado = [
                        'orcamento_excedido' => true,
                        'mensagem' => 'O orçamento de consulta a documentos desta mensagem já foi usado. Responda '
                            . 'agora ao usuário com o que você já levantou, sem chamar mais nenhuma ferramenta -- e '
                            . 'diga claramente o que não foi possível confirmar.',
                    ];
                    $orcamentoEsgotadoNestaRodada = true;
                } else {
                    try {
                        $resultado = $executor($nomeFuncao, $argumentos);
                    } catch (\Throwable $e) {
                        Log::warning('IA: executor de ferramenta lancou excecao', ['ferramenta' => $nomeFuncao, 'erro' => $e->getMessage()]);
                        $resultado = ['erro' => 'falha_ao_consultar'];
                    }

                    // So conta como fonte CONSULTADA quando de fato rodou
                    // (mesmo em falha, ver acima) -- a interceptacao por
                    // orcamento no ramo `if` nunca chega a consultar nada,
                    // entao nao entra aqui.
                    $fontes[] = $nomeFuncao;
                    $caracteresDeFerramentaAcumulados += mb_strlen((string) json_encode($resultado, JSON_UNESCAPED_UNICODE));
                }

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($chamada['id'] ?? ''),
                    'content' => json_encode($resultado, JSON_UNESCAPED_UNICODE),
                ];
            }

            if ($rodada === self::MAX_RODADAS_FERRAMENTAS || $orcamentoEsgotadoNestaRodada) {
                // Bateu o teto de rodadas OU o de orcamento: a UNICA ida que
                // falta e FORCADA sem `tools`, com a instrucao curta de
                // responder agora (ver INSTRUCAO_RESPOSTA_FINAL_FORCADA e o
                // docblock das constantes acima).
                $messages[] = ['role' => 'system', 'content' => self::INSTRUCAO_RESPOSTA_FINAL_FORCADA];
                $idas[] = $this->postChatCompletions($messages, []);
                break;
            }
        }

        /** @var array{message: array<string, mixed>, tem_uso: bool, tokens_entrada: int, tokens_saida: int, modelo: string, truncada: bool, cache_entrada: ?int, raciocinio: ?int, finish_reason: ?string} $ultima */
        $ultima = end($idas);
        $texto = $ultima['message']['content'] ?? '';

        // Soma de TODAS as idas que de fato aconteceram (1 a
        // MAX_RODADAS_FERRAMENTAS + 1) -- e o gasto real ao provedor nesta
        // troca, o numero que `custo_centavos` usa pra medir margem.
        $temUsoTodas = true;
        $tokensEntradaSoma = 0;
        $tokensSaidaSoma = 0;
        $cacheSoma = 0;
        $temCacheTodas = true;
        $raciocinioSoma = 0;
        $temRaciocinioTodas = true;

        foreach ($idas as $ida) {
            $temUsoTodas = $temUsoTodas && $ida['tem_uso'];
            $tokensEntradaSoma += $ida['tokens_entrada'];
            $tokensSaidaSoma += $ida['tokens_saida'];

            if ($ida['cache_entrada'] === null) {
                $temCacheTodas = false;
            } else {
                $cacheSoma += $ida['cache_entrada'];
            }

            if ($ida['raciocinio'] === null) {
                $temRaciocinioTodas = false;
            } else {
                $raciocinioSoma += $ida['raciocinio'];
            }
        }

        return new RespostaIA(
            texto: $texto,
            tokensEntrada: $temUsoTodas
                ? $tokensEntradaSoma
                // Fallback SEM `usage` do provedor: multiplica a estimativa
                // de UMA ida pelo numero de idas que de fato aconteceram --
                // generalizacao do "vezes 2" que este metodo usava quando so
                // havia duas idas possiveis. Grosseiro (nao pesa o tamanho
                // crescente do historico entre rodadas), mas honesto sobre a
                // ORIGEM da estimativa (ver `medicaoDoProvedor`).
                : (int) ceil(mb_strlen($textoEntradaEstimativa) / 4) * count($idas),
            tokensSaida: $temUsoTodas
                ? $tokensSaidaSoma
                : max(1, (int) ceil(mb_strlen($texto) / 4)),
            modelo: $ultima['modelo'],
            medicaoDoProvedor: $temUsoTodas,
            truncada: $ultima['truncada'],
            fontesConsultadas: array_values(array_unique($fontes)),
            // Soma de todas as idas, so quando TODAS mediram de verdade --
            // mesma regra de tokensEntrada/tokensSaida acima, para nao somar
            // um numero real com um null (o resultado seria a fatia de
            // algumas chamadas so, escondida como se fosse o total).
            tokensCacheEntrada: $temUsoTodas && $temCacheTodas ? $cacheSoma : null,
            tokensRaciocinio: $temUsoTodas && $temRaciocinioTodas ? $raciocinioSoma : null,
            // Da ULTIMA ida, nao da 1a: e ela quem produziu o `$texto`
            // devolvido (mesma razao de `truncada` usar `$ultima['truncada']`
            // acima).
            finishReason: $ultima['finish_reason'],
        );
    }

    /**
     * Uma ida ao `/chat/completions`, ja com os campos que
     * `callOpenAIChatComFerramentas` precisa extraidos -- existe pra nao
     * repetir a leitura de `usage`/`finish_reason` em cada uma das (ate) duas
     * chamadas daquele metodo.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools
     * @return array{message: array<string, mixed>, tem_uso: bool, tokens_entrada: int, tokens_saida: int, modelo: string, truncada: bool, cache_entrada: ?int, raciocinio: ?int, finish_reason: ?string}
     */
    private function postChatCompletions(array $messages, array $tools): array
    {
        $baseUrl = $this->config->api_url ?: 'https://api.openai.com/v1';
        $url = rtrim($baseUrl, '/') . '/chat/completions';

        $payload = array_merge([
            'model' => $this->config->model,
            'messages' => $messages,
        ], $this->parametrosDeGeracao());

        // O gpt-5.6-luna recusa ferramentas junto com raciocinio nesta rota.
        // Resposta real da OpenAI no staging: "Function tools with
        // reasoning_effort are not supported for gpt-5.6-luna in
        // /v1/chat/completions. To use function tools, use /v1/responses or
        // set reasoning_effort to 'none'." Vale para a conversa inteira, e nao
        // so para as idas que levam `tools`: a ida final forcada ainda carrega
        // no historico as mensagens de ferramenta, e mudar o esforco no meio
        // da mesma conversa e arriscar a mesma recusa na ultima ida. O teste
        // com a API simulada nunca pegaria isso -- so a chamada real pega.
        // Raciocinio nas ferramentas exigiria migrar este loop para a
        // Responses API.
        if ($this->ehModeloDeRaciocinio()) {
            $payload['reasoning_effort'] = 'none';
        }

        if ($tools !== []) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $response = Http::timeout(120)
            ->withoutVerifying()
            ->withToken($this->config->api_key)
            ->post($url, $payload);

        if (!$response->successful()) {
            Log::error('OpenAI API error (chat com ferramentas)', ['status' => $response->status(), 'body' => $response->body()]);
            $this->lancarFalhaOpenAi($response);
        }

        $data = $response->json();
        $usage = $data['usage'] ?? null;
        $temUso = isset($usage['prompt_tokens'], $usage['completion_tokens']);

        return [
            'message' => $data['choices'][0]['message'] ?? [],
            'tem_uso' => $temUso,
            'tokens_entrada' => $temUso ? (int) $usage['prompt_tokens'] : 0,
            'tokens_saida' => $temUso ? (int) $usage['completion_tokens'] : 0,
            'modelo' => $data['model'] ?? $this->config->model,
            'truncada' => $this->extrairTruncamento($data),
            'cache_entrada' => $this->extrairCacheEntrada($usage),
            'raciocinio' => $this->extrairRaciocinio($usage),
            'finish_reason' => $this->extrairFinishReason($data),
        ];
    }

    protected function callOpenAIWithFile(string $filePath, string $mimeType, string $prompt, ?string $systemPrompt): RespostaIA
    {
        $baseUrl = $this->config->api_url ?: 'https://api.openai.com/v1';
        $url = rtrim($baseUrl, '/') . '/chat/completions';

        $fileData = base64_encode(file_get_contents($filePath));
        $dataUrl = "data:{$mimeType};base64,{$fileData}";

        $messages = [];

        if ($systemPrompt) {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        // Para PDFs, OpenAI Vision não suporta diretamente - enviar como imagem se for imagem
        if (str_starts_with($mimeType, 'image/')) {
            $messages[] = [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => $dataUrl, 'detail' => 'high']],
                ],
            ];
        } else {
            // PDF: enviar como file input (suportado pelo gpt-4o)
            $messages[] = [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'file', 'file' => ['filename' => basename($filePath), 'file_data' => $dataUrl]],
                ],
            ];
        }

        $maxRetries = 3;
        $response = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $response = Http::timeout(180)
                ->withoutVerifying()
                ->withToken($this->config->api_key)
                ->post($url, array_merge([
                    'model' => $this->config->model,
                    'messages' => $messages,
                    // 0.1 fixo (nao o da config): determinismo na leitura do
                    // arquivo (OCR/analise) importa mais aqui do que em texto
                    // livre. So vale para modelo tradicional -- de raciocinio
                    // nao aceita `temperature`, ver parametrosDeGeracao().
                ], $this->parametrosDeGeracao(0.1)));

            if ($response->successful() || $response->status() < 500) {
                break;
            }

            Log::warning("OpenAI API tentativa {$attempt}/{$maxRetries} falhou (file)", ['status' => $response->status()]);
            if ($attempt < $maxRetries) {
                sleep($attempt * 2);
            }
        }

        if (!$response->successful()) {
            Log::error('OpenAI API error (file analysis)', ['status' => $response->status(), 'body' => $response->body()]);
            $this->lancarFalhaOpenAi($response);
        }

        $data = $response->json();
        $texto = $data['choices'][0]['message']['content'] ?? '';
        $usage = $data['usage'] ?? null;

        $temUso = isset($usage['prompt_tokens'], $usage['completion_tokens']);

        // Quando o provedor nao manda `usage`, a estimativa abaixo conta so o
        // prompt textual — o arquivo em base64 embutido na mensagem (que pode
        // ser a maior parte do custo real) fica de fora. Isso deixa a
        // estimativa muito abaixo do real quando `$temUso` for false; nao
        // tentamos corrigir isso aqui (ver Tarefa 3 / relatorio de linhas
        // estimadas), so garantimos que `medicaoDoProvedor` reflita a origem.
        return new RespostaIA(
            texto: $texto,
            tokensEntrada: $temUso ? (int) $usage['prompt_tokens'] : (int) ceil(mb_strlen($prompt . $systemPrompt) / 4),
            tokensSaida: $temUso ? (int) $usage['completion_tokens'] : max(1, (int) ceil(mb_strlen($texto) / 4)),
            modelo: $data['model'] ?? $this->config->model,
            medicaoDoProvedor: $temUso,
            truncada: $this->extrairTruncamento($data),
            tokensCacheEntrada: $this->extrairCacheEntrada($usage),
            tokensRaciocinio: $this->extrairRaciocinio($usage),
            finishReason: $this->extrairFinishReason($data),
        );
    }
}
