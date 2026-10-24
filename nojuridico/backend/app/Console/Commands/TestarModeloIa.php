<?php

namespace App\Console\Commands;

use App\Services\AiService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Diagnostico de staging para troca de modelo de IA (ver
 * docs/superpowers/specs/2026-09-22-ia-busca-em-documentos.md, Parte A: gpt-4o
 * -> gpt-5.6-luna).
 *
 * Faz UMA chamada minima e REAL ao provedor, com a configuracao de IA DA
 * PLATAFORMA e passando pelo MESMO caminho de codigo que qualquer acao do
 * sistema usa -- `AiService::paraAcao()` monta os mesmos parametros
 * (`max_completion_tokens`, `temperature` OU `reasoning_effort`, ver
 * `AiService::parametrosDeGeracao()`) que uma chamada de verdade mandaria.
 * Nao existe uma chamada HTTP paralela e mais permissiva so para este
 * comando: isso provaria menos do que promete, porque a conta da OpenAI
 * poderia aceitar um payload "facil" e recusar o que o sistema de fato manda.
 *
 * A pergunta que este comando responde, ANTES de promover a troca para
 * producao: "a chave configurada tem acesso a este modelo, com estes
 * parametros?" Se a conta OpenAI nao tiver acesso ao Luna, ou recusar
 * `reasoning_effort`/`max_completion_tokens` por algum motivo, e aqui que
 * isso aparece -- rodando a mao em staging, com a chave real -- e nao num
 * deploy de producao com toda a IA fora do ar de uma vez.
 *
 * NAO passa pelo `IaExecutor`: nao ha empresa, nao ha credito a checar,
 * nada e debitado nem gravado no ledger (`ia_consumos`). E so a chamada nua
 * ao `AiService`, na config da plataforma (`AiService::paraAdmin()` --
 * a mesma que `AiConfig::daPlataforma()` resolve em uso real).
 */
class TestarModeloIa extends Command
{
    protected $signature = 'ia:testar-modelo
                            {--acao=chat : Nome de uma acao de config/ia.php a simular (define o teto de max_completion_tokens e o reasoning_effort usados na chamada)}
                            {--prompt= : Prompt minimo enviado ao modelo (padrao: uma pergunta trivial, barata em tokens)}';

    protected $description = 'Faz uma chamada real e minima ao provedor de IA com a config da plataforma, para validar acesso ao modelo ANTES de promover a troca para produção';

    public function handle(): int
    {
        $acao = (string) $this->option('acao');
        $prompt = (string) ($this->option('prompt') ?: 'Responda em uma unica palavra: qual e a capital do Brasil?');

        try {
            $servico = AiService::paraAdmin()->paraAcao($acao);
        } catch (Throwable $e) {
            // Config da plataforma ausente/invalida -- nem chega a tentar o
            // provedor. Mensagem completa aqui: comando de linha de comando,
            // sem risco de vazar detalhe interno para o usuario final.
            $this->error('Não foi possível montar o AiService com a configuração da plataforma: ' . $e->getMessage());

            return self::FAILURE;
        }

        $config = $servico->configAtual();

        $this->info("Modelo configurado na plataforma: {$config->model}");
        $this->line("Ação simulada (define reasoning_effort/max_completion_tokens): {$acao}");
        $this->line("Prompt enviado: {$prompt}");
        $this->newLine();

        try {
            $resposta = $servico->gerarTexto($prompt);
        } catch (Throwable $e) {
            $this->error('A chamada ao provedor falhou: ' . $e->getMessage());
            $this->line('Ver log da aplicação (canal padrão) para o corpo completo da resposta de erro.');

            return self::FAILURE;
        }

        $this->info('Chamada concluída com sucesso.');
        $this->table(['Campo', 'Valor'], [
            ['Modelo (devolvido pelo provedor)', $resposta->modelo],
            ['finish_reason', $resposta->finishReason ?? '(não informado)'],
            ['Truncada (finish_reason = length/max_tokens)', $resposta->truncada ? 'SIM' : 'não'],
            ['Medição do provedor (não estimada)', $resposta->medicaoDoProvedor ? 'sim' : 'NÃO -- provedor não mandou usage'],
            ['Tokens de entrada', $resposta->tokensEntrada],
            ['  dos quais em cache', $resposta->tokensCacheEntrada ?? '(não informado)'],
            ['Tokens de saída', $resposta->tokensSaida],
            ['  dos quais de raciocínio', $resposta->tokensRaciocinio ?? '(não informado)'],
        ]);
        $this->newLine();
        $this->line('Resposta do modelo:');
        $this->line(mb_substr($resposta->texto, 0, 500));

        return self::SUCCESS;
    }
}
