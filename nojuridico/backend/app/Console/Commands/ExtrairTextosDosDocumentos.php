<?php

namespace App\Console\Commands;

use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Services\Documentos\TextoDocumentoService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Camada 0 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): a UNICA linha que de fato le
 * arquivo/aciona OCR e extrai texto. Produção **não tem worker de fila**
 * (ver "Sem worker de fila" em `docs/DEPLOY.md`), então nenhuma extração
 * pode acontecer dentro de uma requisição HTTP -- os pontos de
 * upload/edição (DocumentoController, OnlyOfficeController) só chamam
 * `TextoDocumentoService::marcarPendente()`, barato, e é este comando
 * agendado quem de fato processa.
 *
 * DUAS FILAS INDEPENDENTES (`--fila=nativa|ocr|todas`, padrão `todas`), cada
 * uma com sua PRÓPRIA entrada no agendamento (`routes/console.php`) e seu
 * próprio mutex de `withoutOverlapping()` -- ver o comentário lá para a
 * prova de que opções diferentes (`--fila=nativa` x `--fila=ocr`) geram
 * mutexes diferentes:
 *
 * 1. NATIVA (`documentosDaFilaNativa()`): pendentes com `precisa_ocr =
 *    false` + backfill (documento sem linha em `documento_textos`), até
 *    `--limite`. Roda `extrair($doc, permitirOcr: false)` -- html/docx/PDF
 *    com texto nativo confiável ficam `pronto`; um PDF sem texto confiável
 *    NÃO aciona OCR aqui, só classifica (`precisa_ocr = true`) e sai da
 *    fila nativa.
 * 2. OCR (`documentosDaFilaOcr()`): só os já classificados com `precisa_ocr
 *    = true`, em ordem de id, até `--limite-ocr` (padrão 1 -- ver a
 *    justificativa em `LIMITE_OCR_PADRAO`). Roda `extrair($doc, permitirOcr:
 *    true)`.
 *
 * Por que DUAS filas com colunas persistidas, em vez do antigo "um lote,
 * `precisaOcr()` particiona em memória": `precisaOcr()` reparseava o PDF
 * inteiro A CADA EXECUÇÃO (a cada minuto) só para classificar, e nunca
 * gravava a decisão -- então (a) o mesmo PDF escaneado era reparseado
 * indefinidamente enquanto esperava a vez, gastando minutos de CPU medidos
 * em produção; (b) escaneados que excediam `--limite-ocr` continuavam
 * pendentes NA FRENTE do lote (ordenado por id) e a execução seguinte
 * pegava os MESMOS de novo -- com um acervo de escaneados maior que o
 * limite, documentos de id maior nunca eram alcançados; (c) as duas ondas
 * rodavam dentro do MESMO processo/mutex, então um OCR longo segurava a
 * extração nativa de um upload novo por até o timeout inteiro do OCR.
 * Persistir `precisa_ocr` (gravado uma única vez, como efeito da própria
 * tentativa de extração nativa) resolve (a) e (b); mutexes separados por
 * `--fila` resolvem (c).
 *
 * `--fila=todas` (útil para rodar à mão e para backfill manual, ex.:
 * limpar o acervo depois de importar documentos antigos) processa a
 * NATIVA primeiro, depois a de OCR -- mesma ordem de prioridade de sempre:
 * um upload rápido não fica atrás de um lote de escaneados.
 *
 * Falha em UM documento não pode derrubar o lote: fica registrada no próprio
 * documento (`status = falhou`, `erro`) e no log, e o comando segue para o
 * próximo -- uma sociedade/documento com dado esquisito não pode deixar
 * centenas de outros sem texto.
 */
class ExtrairTextosDosDocumentos extends Command
{
    /**
     * Cada processo de OCR local usa ~1,5 GB de RAM medidos em produção
     * (modelo `small`, 150 dpi, 2 threads) -- o servidor de produção tem
     * 7,8 GB e roda produção E staging na mesma máquina, então dois
     * processos de OCR ao mesmo tempo já é um risco real de OOM. Com o
     * agendamento a cada minuto (`routes/console.php`), processar 1 por
     * execução já esvazia um backlog de dezenas de documentos em poucos
     * minutos -- não há motivo para arriscar mais de um por vez.
     */
    private const LIMITE_OCR_PADRAO = 1;

    private const FILAS_VALIDAS = ['nativa', 'ocr', 'todas'];

    protected $signature = 'documentos:extrair-textos
        {--limite=20 : Quantos documentos considerar na fila NATIVA nesta execução}
        {--limite-ocr=' . self::LIMITE_OCR_PADRAO . ' : Quantos documentos considerar na fila de OCR nesta execução}
        {--fila=todas : Qual fila processar nesta execução: nativa, ocr ou todas}';

    protected $description = 'Extrai (ou classifica) o texto de documentos pendentes -- fila nativa (rápida) e fila de OCR (limitada), separadas por --fila';

    public function handle(TextoDocumentoService $servico): int
    {
        $fila = (string) $this->option('fila');

        if (!in_array($fila, self::FILAS_VALIDAS, true)) {
            $this->error("Valor inválido para --fila: \"{$fila}\". Use nativa, ocr ou todas.");

            return self::FAILURE;
        }

        $processados = 0;

        // Nessa ordem mesmo em --fila=todas: nativa (rápida) sempre antes
        // de ocr (lenta) -- ver docblock da classe.
        if ($fila === 'nativa' || $fila === 'todas') {
            $processados += $this->processarFilaNativa($servico);
        }

        if ($fila === 'ocr' || $fila === 'todas') {
            $processados += $this->processarFilaOcr($servico);
        }

        $this->info("Documentos processados: {$processados}.");

        return self::SUCCESS;
    }

    private function processarFilaNativa(TextoDocumentoService $servico): int
    {
        $limite = max(1, (int) $this->option('limite'));
        $documentos = $this->documentosDaFilaNativa($limite);

        foreach ($documentos as $documento) {
            $this->processarUm($documento, $servico, permitirOcr: false);
        }

        return $documentos->count();
    }

    private function processarFilaOcr(TextoDocumentoService $servico): int
    {
        $limiteOcr = max(0, (int) $this->option('limite-ocr'));

        if ($limiteOcr === 0) {
            return 0;
        }

        $documentos = $this->documentosDaFilaOcr($limiteOcr);

        foreach ($documentos as $documento) {
            $this->processarUm($documento, $servico, permitirOcr: true);
        }

        return $documentos->count();
    }

    /**
     * Candidatos da fila NATIVA: pendentes AINDA NÃO classificados
     * (`precisa_ocr = false` -- ou seja, nunca tentaram a extração nativa,
     * ou tentaram e o texto nativo era confiável mas algo os devolveu para
     * `pendente`) + backfill do acervo sem linha em `documento_textos`.
     * Um documento com `precisa_ocr = true` NUNCA é candidato aqui -- é
     * exatamente essa exclusão que evita o reparse repetido a cada
     * execução (ver docblock da classe).
     *
     * @return Collection<int, Documento>
     */
    private function documentosDaFilaNativa(int $limite): Collection
    {
        $idsPendentes = DocumentoTexto::where('status', DocumentoTexto::STATUS_PENDENTE)
            ->where('precisa_ocr', false)
            ->orderBy('id')
            ->limit($limite)
            ->pluck('documento_id');

        // A linha de documento_textos e cascade-delete do documento -- um
        // id aqui sem Documento correspondente so existiria numa janela de
        // corrida rara (deletado entre a query e este find). Filtrado, nao
        // e um erro de documento nenhum.
        $documentosPorId = Documento::whereIn('id', $idsPendentes)->get()->keyBy('id');
        $pendentes = $idsPendentes->map(fn ($id) => $documentosPorId->get($id))->filter()->values();

        $restante = $limite - $pendentes->count();

        $semLinha = $restante > 0
            ? Documento::whereDoesntHave('texto')->orderBy('id')->limit($restante)->get()
            : collect();

        return $pendentes->merge($semLinha->values());
    }

    /**
     * Candidatos da fila de OCR: só os JÁ CLASSIFICADOS pela fila nativa
     * (`status = pendente AND precisa_ocr = true`), em ordem de id -- os
     * de id menor (que chegaram primeiro na fila) sempre saem primeiro,
     * então nenhum documento fica preso atrás de outro para sempre.
     *
     * @return Collection<int, Documento>
     */
    private function documentosDaFilaOcr(int $limite): Collection
    {
        $ids = DocumentoTexto::where('status', DocumentoTexto::STATUS_PENDENTE)
            ->where('precisa_ocr', true)
            ->orderBy('id')
            ->limit($limite)
            ->pluck('documento_id');

        $documentosPorId = Documento::whereIn('id', $ids)->get()->keyBy('id');

        return $ids->map(fn ($id) => $documentosPorId->get($id))->filter()->values();
    }

    private function processarUm(Documento $documento, TextoDocumentoService $servico, bool $permitirOcr): void
    {
        try {
            $registro = $servico->extrair($documento, $permitirOcr);

            $this->line("  [{$documento->id}] {$registro->status}" . ($registro->erro ? " -- {$registro->erro}" : ''));
        } catch (\Throwable $e) {
            Log::error('documentos:extrair-textos: falha ao extrair texto', [
                'documento_id' => $documento->id,
                'erro' => $e->getMessage(),
            ]);

            // Defesa em profundidade: `TextoDocumentoService::extrair()` ja
            // captura os erros esperados (docx corrompido, PDF ilegivel, OCR
            // recusado) e devolve `falhou`/`sem_texto` sem lancar nada. Se
            // AINDA ASSIM algo escapar (banco fora, disco cheio), este
            // documento fica marcado como `falhou` e o lote continua --
            // nunca deixamos uma excecao aqui derrubar os demais.
            try {
                DocumentoTexto::updateOrCreate(
                    ['documento_id' => $documento->id],
                    [
                        'empresa_id' => $documento->empresa_id,
                        'status' => DocumentoTexto::STATUS_FALHOU,
                        'erro' => TextoDocumentoService::motivoGravavel($e->getMessage()),
                    ]
                );
            } catch (\Throwable $eAoMarcar) {
                // Nem marcar como `falhou` deu certo. Ainda assim o lote
                // segue: um documento nunca pode travar a fila dos outros.
                Log::error('documentos:extrair-textos: nao conseguiu marcar o documento como falhou', [
                    'documento_id' => $documento->id,
                    'erro' => $eAoMarcar->getMessage(),
                ]);
            }
        }
    }
}
