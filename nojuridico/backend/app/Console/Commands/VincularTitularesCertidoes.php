<?php

namespace App\Console\Commands;

use App\Models\Certidao;
use App\Services\Certidoes\TitularResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * D8 da spec de certidoes v2 -- organiza o que já existe: liga cada certidão
 * antiga (sem `parte_id`) à Parte que `nome_envolvidos` (texto livre, bruto)
 * descreve, usando o MESMO `TitularResolver` que o fluxo novo usa.
 *
 * Não é migration de proposito -- roda por comando, primeiro em staging,
 * depois em produção com backup, e pode ser repetido sem duplicar nada
 * (idempotente: só toca certidão com `parte_id` nulo).
 */
class VincularTitularesCertidoes extends Command
{
    protected $signature = 'certidoes:vincular-titulares
        {--empresa= : Roda só para esta empresa (id) -- sem a opção, roda para todas}
        {--dry-run : Só mostra o que faria, sem gravar nada}
        {--criar-partes : Quando não casar com nenhuma Parte existente, cria uma nova}';

    protected $description = 'Vincula certidões antigas (sem titular) à Parte que nome_envolvidos descreve, e aplica o vencimento padrão (D4) onde faltar';

    private TitularResolver $resolver;

    public function handle(): int
    {
        $this->resolver = new TitularResolver();

        $dryRun = (bool) $this->option('dry-run');
        $criarPartes = (bool) $this->option('criar-partes');
        $empresaFiltro = $this->option('empresa');

        $query = Certidao::whereNull('parte_id');
        if ($empresaFiltro !== null) {
            $query->where('empresa_id', (int) $empresaFiltro);
        }

        $certidoes = $query->orderBy('empresa_id')->orderBy('id')->get();

        $this->info(
            ($dryRun ? '[dry-run] ' : '') .
            "Analisando {$certidoes->count()} certidão(ões) sem titular" .
            ($empresaFiltro !== null ? " da empresa #{$empresaFiltro}" : '') . '...'
        );

        // Resumo por empresa -- D8: "imprime resumo por empresa (vinculadas
        // por critério, partes criadas, sem titular)".
        $resumoPorEmpresa = [];

        // O --dry-run PRECISA gravar de verdade, DENTRO da transação, pra
        // "a parte criada pra uma raiz é reaproveitada pelas próximas
        // certidões dessa raiz" valer também na simulação -- senão a
        // certidão #2 da mesma raiz não encontra a parte que a #1 "criaria"
        // (nunca persistida) e o preview mostra uma parte nova por
        // certidão, em vez do agrupamento real. No fim, se for --dry-run,
        // desfaz tudo com um ROLLBACK -- nada chega a ficar no banco.
        DB::beginTransaction();

        foreach ($certidoes as $certidao) {
            $resumoPorEmpresa[$certidao->empresa_id] ??= [
                'cnpj' => 0, 'raiz_cnpj' => 0, 'cpf' => 0, 'nome' => 0,
                'partes_criadas' => 0, 'documentos_atualizados' => 0,
                'sem_titular' => 0, 'vencimento_estimado_aplicado' => 0,
            ];

            [$resultadoVinculo, $documentoAtualizado] = $this->vincularUmaCertidao($certidao, $criarPartes, $dryRun);
            $resumoPorEmpresa[$certidao->empresa_id][$resultadoVinculo] =
                ($resumoPorEmpresa[$certidao->empresa_id][$resultadoVinculo] ?? 0) + 1;
            if ($documentoAtualizado) {
                $resumoPorEmpresa[$certidao->empresa_id]['documentos_atualizados']++;
            }

            // D4 no backfill: vencimento nulo + emissão preenchida -> +30
            // dias, vencimento_estimado=true. Idempotente: só quando ainda
            // não tem vencimento nenhum.
            if ($certidao->data_vencimento === null && $certidao->data_emissao !== null) {
                $dias = (int) config('certidoes.validade_padrao_dias', 30);
                $novoVencimento = $certidao->data_emissao->copy()->addDays($dias);

                $this->line(sprintf(
                    '%s[certidão #%d] vencimento estimado: %s (%s + %d dias)',
                    $dryRun ? '  [dry-run] ' : '  ',
                    $certidao->id,
                    $novoVencimento->toDateString(),
                    $certidao->data_emissao->toDateString(),
                    $dias
                ));

                $certidao->update([
                    'data_vencimento' => $novoVencimento,
                    'vencimento_estimado' => true,
                ]);

                $resumoPorEmpresa[$certidao->empresa_id]['vencimento_estimado_aplicado']++;
            }
        }

        if ($dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        $this->imprimirResumo($resumoPorEmpresa, $dryRun);

        return self::SUCCESS;
    }

    /**
     * Vincula (ou não) UMA certidão, e devolve [chave do resumo, se o
     * documento de uma parte reaproveitada foi atualizado para o completo].
     * Chave: 'cnpj'|'raiz_cnpj'|'cpf'|'nome'|'partes_criadas'|'sem_titular'.
     *
     * @return array{0: string, 1: bool}
     */
    private function vincularUmaCertidao(Certidao $certidao, bool $criarPartes, bool $dryRun): array
    {
        $primeiroSegmento = $this->primeiroSegmento($certidao->nome_envolvidos);

        if ($primeiroSegmento === null) {
            $this->line("  [certidão #{$certidao->id}] sem nome_envolvidos -- fica sem titular.");
            return ['sem_titular', false];
        }

        [$nome, $documento, $tipoSugerido] = $this->extrairNomeDocumento($primeiroSegmento);

        $resultado = $this->resolver->resolver($certidao->empresa_id, $nome, $documento, $tipoSugerido);

        if ($resultado->parte === null && $criarPartes) {
            if ($resultado->tipo === null) {
                $this->line("  [certidão #{$certidao->id}] \"{$primeiroSegmento}\" sem tipo (pf/pj) identificável -- fica sem titular.");
                return ['sem_titular', false];
            }

            $parte = $this->resolver->criarParte($certidao->empresa_id, $resultado);
            $certidao->update(['parte_id' => $parte->id]);

            $this->line(sprintf(
                '%s[certidão #%d] cria parte #%d: %s (%s) -- de "%s"',
                $dryRun ? '  [dry-run] ' : '  ',
                $certidao->id,
                $parte->id,
                $resultado->nomeLimpo !== '' ? $resultado->nomeLimpo : '(sem nome)',
                $resultado->documentoNormalizado ?? 'sem documento',
                $primeiroSegmento
            ));

            return ['partes_criadas', false];
        }

        if ($resultado->parte === null) {
            $this->line("  [certidão #{$certidao->id}] \"{$primeiroSegmento}\" não casou com nenhuma parte -- fica sem titular.");
            return ['sem_titular', false];
        }

        // Reforça o documento da parte reaproveitada: se ela só tinha a
        // raiz e esta certidão trouxe o CNPJ completo e válido da mesma
        // raiz, atualiza -- D8 (gated por --criar-partes: é o mesmo fluxo
        // que reaproveita/mantém as partes deste backfill).
        $documentoAtualizado = false;
        if ($criarPartes) {
            $documentoAtualizado = $this->resolver->atualizarDocumentoSeIncompleto($resultado->parte, $resultado);
            // A parte pode ter nascido de uma certidao que so trazia o CNPJ
            // (sem nome); a primeira certidao da mesma raiz com nome completa.
            $this->resolver->completarNomeSeVazio($resultado->parte, $resultado);
        }

        $certidao->update(['parte_id' => $resultado->parte->id]);

        $this->line(sprintf(
            '%s[certidão #%d] vincula à parte #%d (%s) por %s -- de "%s"%s',
            $dryRun ? '  [dry-run] ' : '  ',
            $certidao->id,
            $resultado->parte->id,
            $resultado->parte->nomeExibicao(),
            $resultado->criterio,
            $primeiroSegmento,
            $documentoAtualizado ? ' [documento da parte atualizado para o completo]' : ''
        ));

        return [$resultado->criterio ?? 'sem_titular', $documentoAtualizado];
    }

    /** O primeiro segmento de `nome_envolvidos` (antes de " | "), ou null se vazio. */
    private function primeiroSegmento(?string $nomeEnvolvidos): ?string
    {
        if ($nomeEnvolvidos === null || trim($nomeEnvolvidos) === '') {
            return null;
        }

        $segmentos = preg_split('/\s*\|\s*/u', trim($nomeEnvolvidos));
        $primeiro = trim((string) ($segmentos[0] ?? ''));

        return $primeiro !== '' ? $primeiro : null;
    }

    /**
     * Separa nome e documento de um segmento no formato que a IA grava
     * ("NOME CNPJ 00.000.000/0000-00", "NOME CPF 000.000.000-00", só
     * "CNPJ ..." sem nome, ou só o nome, sem documento nenhum).
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} nome, documento (com ou sem pontuação), tipo sugerido (pf|pj|null)
     */
    private function extrairNomeDocumento(string $segmento): array
    {
        $segmento = trim($segmento);

        if (preg_match('/^(?<nome>.*?)\s*\b(?<label>CNPJ|CPF)\b\s*(?<doc>[\d.\-\/]*|null)?\s*$/iu', $segmento, $m)) {
            $nome = trim($m['nome']);
            $docRaw = trim((string) ($m['doc'] ?? ''));
            $documento = ($docRaw === '' || strcasecmp($docRaw, 'null') === 0) ? null : $docRaw;
            $tipo = strcasecmp($m['label'], 'CNPJ') === 0 ? 'pj' : 'pf';

            return [$nome !== '' ? $nome : null, $documento, $tipo];
        }

        $nome = trim($segmento, " .\t\n\r\0\x0B");

        return [$nome !== '' ? $nome : null, null, null];
    }

    /** @param array<int, array<string, int>> $resumoPorEmpresa */
    private function imprimirResumo(array $resumoPorEmpresa, bool $dryRun): void
    {
        $this->newLine();
        $this->info(($dryRun ? '[dry-run] ' : '') . 'Resumo por empresa:');

        if (count($resumoPorEmpresa) === 0) {
            $this->line('  (nenhuma certidão sem titular encontrada)');
            return;
        }

        foreach ($resumoPorEmpresa as $empresaId => $resumo) {
            $this->line("  Empresa #{$empresaId}:");
            $this->line("    vinculadas por CNPJ completo: {$resumo['cnpj']}");
            $this->line("    vinculadas por raiz de CNPJ: {$resumo['raiz_cnpj']}");
            $this->line("    vinculadas por CPF: {$resumo['cpf']}");
            $this->line("    vinculadas por nome: {$resumo['nome']}");
            $this->line("    partes criadas: {$resumo['partes_criadas']}");
            $this->line("    sem titular: {$resumo['sem_titular']}");
            $this->line("    vencimento estimado aplicado (D4): {$resumo['vencimento_estimado_aplicado']}");
        }
    }
}
