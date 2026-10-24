<?php

namespace App\Services\Documentos;

use App\Exceptions\CreditosIaEsgotadosException;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Camada 0 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): garante que todo `Documento` tem
 * o texto do seu arquivo ATUAL extraido, guardado em `documento_textos` e
 * marcado com um `status` que diz a verdade -- nunca `pronto` para um texto
 * em que a extracao nao confia.
 *
 * Ordem de origem, na ordem em que a spec pede: `conteudo_html` (documento
 * editado no editor da casa) -> DOCX -> PDF com camada de texto confiavel ->
 * OCR, so quando nao ha texto confiavel nenhum.
 *
 * OCR tem dois motores, escolhidos por `config('documentos.ocr.motor')`:
 * `local` (padrao -- PP-OCRv6/PaddlePaddle rodando no proprio servidor,
 * `extrairComOcrLocal()`, custo zero e o documento nunca sai da maquina) ou
 * `ia` (plano B pelo proprio modelo/Luna, `extrairComOcrIa()`, o caminho que
 * existia antes desta fatia).
 *
 * NUNCA roda dentro de uma requisicao HTTP -- producao nao tem worker de
 * fila (`docs/DEPLOY.md`, "Sem worker de fila"). Quem chama `extrair()` de
 * verdade e so o comando `documentos:extrair-textos`, agendado. Os pontos de
 * upload/edicao (DocumentoController, OnlyOfficeController) chamam so
 * `marcarPendente()`, que e uma UPDATE barata.
 *
 * DUAS FILAS independentes, cada uma sua propria chamada de `extrair()`
 * pelo comando agendado (ver `ExtrairTextosDosDocumentos`):
 *   - NATIVA (`permitirOcr: false`): html/docx/PDF com texto confiavel --
 *     sempre rapida. Quando um PDF nao tem texto confiavel, NAO aciona OCR
 *     e NAO marca `sem_texto` -- classifica (`precisa_ocr = true`, coluna
 *     de `documento_textos`) e devolve `pendente` para a fila de OCR
 *     pegar depois (`extrairDePdf()`/`marcarPrecisaOcr()`).
 *   - OCR (`permitirOcr: true`): só os já classificados com `precisa_ocr =
 *     true`, poucos por execução (custo de RAM/CPU do OCR local).
 * A classificacao e persistida e feita UMA vez (dentro da propria tentativa
 * de extracao nativa) -- substitui o antigo `precisaOcr()`, que reparseava
 * o PDF a CADA execucao do comando so para decidir a mesma coisa de novo, e
 * nunca persistia nada (por isso os mesmos escaneados voltavam a ser
 * reclassificados a cada minuto, mesmo sem nenhuma chance de serem
 * processados dentro do limite da execucao).
 */
class TextoDocumentoService
{
    /** Mesmo disco que `DocumentoController` usa para `arquivo_path`. */
    private const DISCO = 'public';

    private const PROMPT_OCR = <<<'PROMPT'
Transcreva TODO o texto deste documento, na ordem em que aparece, de forma FIEL -- sem resumir, sem corrigir ortografia ou gramática, sem comentar e sem interpretar o conteúdo.

Antes do texto de cada página, escreva exatamente o marcador [[PÁGINA n]] (com o número real da página, em algarismos).

Devolva só o texto transcrito, nada além disso -- sem introdução, sem explicação, sem markdown.
PROMPT;

    private const SYSTEM_PROMPT_OCR = 'Você é um transcritor de documentos. Sua única tarefa é converter a imagem do documento em texto, palavra por palavra, preservando os marcadores de página informados. Nunca resuma, nunca corrija, nunca opine, nunca acrescente texto que não esteja no documento.';

    private ExtratorDeTexto $extrator;

    /**
     * `$extrator` opcional -- `ExtratorDeTexto` nao tem dependencia nenhuma,
     * entao criar uma instancia propria aqui e tao barato quanto injetar (e
     * deixa quem so quer `new TextoDocumentoService()` -- o comando, os
     * testes -- sem precisar resolver nada pelo container).
     */
    public function __construct(?ExtratorDeTexto $extrator = null)
    {
        $this->extrator = $extrator ?? new ExtratorDeTexto();
    }

    /**
     * Marca a linha como `pendente` -- barato (um UPDATE/INSERT, nenhuma
     * leitura de arquivo, nenhuma IA). Chamado sempre que o arquivo ou o
     * `conteudo_html` de um documento muda: upload, geracao a partir de
     * modelo, nova versao/troca de arquivo, edicao de conteudo, retorno do
     * OnlyOffice. Quem de fato extrai e o comando agendado.
     */
    public function marcarPendente(Documento $documento): void
    {
        DocumentoTexto::updateOrCreate(
            ['documento_id' => $documento->id],
            [
                // empresa_id sempre do documento -- nunca de outra fonte,
                // nem confiavel a partir do que o registro ja tinha.
                'empresa_id' => $documento->empresa_id,
                'status' => DocumentoTexto::STATUS_PENDENTE,
                // O CONTEUDO mudou (novo arquivo/versao/edicao) -- a
                // classificacao antiga (precisava ou nao de OCR) e sobre o
                // arquivo ANTERIOR e nao vale mais nada para este. Sem isto,
                // um documento que passou a precisar de OCR ficaria preso
                // fora da fila nativa (que so olha precisa_ocr=false) para
                // sempre, mesmo depois de trocado por um arquivo com texto
                // nativo -- a fila nativa e quem reclassifica de novo.
                'precisa_ocr' => false,
            ]
        );
    }

    /**
     * Extrai (ou reaproveita) o texto do arquivo/conteudo ATUAL do
     * documento. Idempotente pelo `hash_origem`: se a origem que seria usada
     * agora tem o MESMO hash do que already esta gravado com `status =
     * pronto`, devolve o registro como esta -- sem reler o arquivo, sem
     * acionar OCR de novo (o que re-cobraria, mesmo que o custo hoje seja
     * zero).
     *
     * `sem_texto`/`falhou` NAO ficam presos ao hash: o proximo `extrair()`
     * tenta de novo (arquivo/conteudo iguais). Isso e seguro porque nenhum
     * credito e debitado numa chamada que falha ou e recusada -- o debito em
     * `IaExecutor::executar()` so acontece DEPOIS de `$chamada()` ter tido
     * sucesso.
     */
    public function extrair(Documento $documento, bool $permitirOcr = true): DocumentoTexto
    {
        $registro = DocumentoTexto::firstOrNew(['documento_id' => $documento->id]);
        $registro->empresa_id = $documento->empresa_id;

        $conteudoHtml = trim((string) $documento->conteudo_html);
        $temHtml = $conteudoHtml !== '';

        $absoluto = null;
        $extensao = null;

        if (!$temHtml && $documento->arquivo_path) {
            $disco = Storage::disk(self::DISCO);

            if ($disco->exists($documento->arquivo_path)) {
                $absoluto = $disco->path($documento->arquivo_path);
                $extensao = strtolower((string) pathinfo($documento->arquivo_path, PATHINFO_EXTENSION));
            }
        }

        $hashAtual = match (true) {
            $temHtml => hash('sha256', $conteudoHtml),
            $absoluto !== null => hash_file('sha256', $absoluto),
            default => null,
        };

        if ($registro->exists
            && $registro->status === DocumentoTexto::STATUS_PRONTO
            && $hashAtual !== null
            && $registro->hash_origem === $hashAtual
        ) {
            return $registro;
        }

        $registro->hash_origem = $hashAtual;

        if ($temHtml) {
            $this->extrairDeHtml($registro, $conteudoHtml);
        } elseif ($absoluto !== null) {
            $this->extrairDeArquivo($registro, $documento, $absoluto, $extensao, $permitirOcr);
        } else {
            $this->marcarSemTexto($registro, $documento->arquivo_path
                ? 'Arquivo do documento não foi encontrado no armazenamento.'
                : 'Documento sem conteúdo nem arquivo para extrair texto.');
        }

        $registro->save();

        return $registro;
    }

    /** Só devolve o registro quando `status = pronto` -- nunca um texto em que a extração não confia. */
    public function pronto(Documento $documento): ?DocumentoTexto
    {
        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();

        return $registro && $registro->status === DocumentoTexto::STATUS_PRONTO ? $registro : null;
    }

    // --------------------------------------------------------- por origem

    private function extrairDeHtml(DocumentoTexto $registro, string $conteudoHtml): void
    {
        $texto = $this->normalizar($this->extrator->textoDeHtml($conteudoHtml));

        if ($texto === '') {
            $this->marcarSemTexto($registro, 'Documento sem conteúdo de texto.');

            return;
        }

        $this->marcarPronto($registro, $texto, DocumentoTexto::METODO_HTML, null);
    }

    private function extrairDeArquivo(
        DocumentoTexto $registro,
        Documento $documento,
        string $absoluto,
        string $extensao,
        bool $permitirOcr
    ): void {
        if (in_array($extensao, ['docx', 'doc'], true)) {
            $this->extrairDeDocx($registro, $absoluto);

            return;
        }

        if ($extensao === 'pdf') {
            $this->extrairDePdf($registro, $documento, $absoluto, $permitirOcr);

            return;
        }

        $this->marcarSemTexto($registro, "Tipo de arquivo não suportado para extração de texto ({$extensao}).");
    }

    private function extrairDeDocx(DocumentoTexto $registro, string $absoluto): void
    {
        $textoBruto = $this->extrator->textoDeDocx($absoluto);

        if ($textoBruto === null) {
            $this->marcarFalhou($registro, 'Não foi possível ler o arquivo Word.');

            return;
        }

        $texto = $this->normalizar($textoBruto);

        if ($texto === '') {
            $this->marcarSemTexto($registro, 'Documento Word sem texto (arquivo vazio).');

            return;
        }

        $this->marcarPronto($registro, $texto, DocumentoTexto::METODO_DOCX, null);
    }

    private function extrairDePdf(DocumentoTexto $registro, Documento $documento, string $absoluto, bool $permitirOcr): void
    {
        $paginas = $this->extrator->paginasDoPdf($absoluto);
        $textoBruto = $this->extrator->textoDePdf($absoluto, comMarcadoresDePagina: true);

        if ($textoBruto !== null) {
            $texto = $this->normalizar($textoBruto);

            if ($texto !== '') {
                $this->marcarPronto($registro, $texto, DocumentoTexto::METODO_PDF_TEXTO, $paginas);

                return;
            }
        }

        // Sem camada de texto confiavel (PDF digitalizado, ou fonte Type0/CID
        // sem /ToUnicode -- ver ExtratorDeTexto::textoDePdf()): so o proprio
        // modelo, via OCR, pode ler este arquivo.
        //
        // `$permitirOcr = false` e sempre a fila NATIVA do comando agendado
        // (nunca uma chamada de fora com a intencao de "nao fazer OCR para
        // sempre"). Por isso, desde a fatia que separou as duas filas, NAO
        // marca `sem_texto` aqui (isso escondia o documento como "concluido
        // sem texto" quando na verdade ele so ainda nao tinha passado pelo
        // OCR) -- grava a CLASSIFICACAO (`precisa_ocr = true`) e devolve
        // `pendente`, para a fila de OCR pegar depois. Isso substitui o
        // antigo `precisaOcr()`, que reparseava o PDF a CADA execucao do
        // comando so para descobrir de novo o que aqui e decidido e
        // persistido UMA unica vez -- o documento marcado sai da fila
        // nativa (que so olha `precisa_ocr = false`) e nunca mais e
        // reparseado por ela.
        if (!$permitirOcr) {
            $this->marcarPrecisaOcr($registro, $paginas);

            return;
        }

        $this->extrairComOcr($registro, $documento, $absoluto, $paginas);
    }

    /**
     * Escolhe o motor de OCR (`config/documentos.php`, `ocr.motor`):
     * `local` (padrao, decisao do dono do produto -- custo zero por pagina
     * e o documento do cliente nunca sai do servidor) ou `ia` (plano B pelo
     * proprio modelo, o caminho que existia antes desta fatia, mantido para
     * o dia em que o OCR local falhar em producao).
     */
    private function extrairComOcr(DocumentoTexto $registro, Documento $documento, string $absoluto, ?int $paginas): void
    {
        if (config('documentos.ocr.motor') === 'ia') {
            $this->extrairComOcrIa($registro, $documento, $absoluto, $paginas);

            return;
        }

        $this->extrairComOcrLocal($registro, $absoluto, $paginas);
    }

    /**
     * OCR LOCAL, no proprio servidor -- PP-OCRv6 (PaddlePaddle, pesos do
     * Hugging Face), rodado por `scripts/ocr/ocr_pdf.py` num venv isolado
     * (`ocr.python`/`ocr.script`, ver docs/DEPLOY.md). NÃO passa pelo
     * `IaExecutor` e NÃO gera linha em `ia_consumos`: não é chamada de
     * IA nenhuma, é um processo Python local.
     *
     * `nice -n 19`: o mesmo servidor roda a produção (usuários reais
     * agora) e este comando agendado -- OCR não pode disputar CPU com
     * quem está usando o sistema. `OMP_NUM_THREADS`/`OPENBLAS_NUM_THREADS`/
     * `MKL_NUM_THREADS` em `ocr.threads` (padrão 2, não 1): medido no
     * próprio servidor de produção que com 1 thread o mesmo documento leva
     * ~2x mais -- o `nice` já garante que a produção tem PRECEDÊNCIA de
     * CPU mesmo com as 2 threads do OCR competindo, então não há motivo
     * para desperdiçar a segunda vCPU do servidor.
     *
     * `--modelo`/`--dpi` vêm de `ocr.modelo`/`ocr.dpi` (padrão `small`/150,
     * a combinação medida em produção com 99,6% das palavras e 10/10
     * números críticos certos -- ver comentários em config/documentos.php
     * e no cabeçalho de `scripts/ocr/ocr_pdf.py`).
     *
     * Timeout PROPORCIONAL às páginas (`timeoutOcr()`), não mais fixo: um
     * teto fixo (o antigo `timeout_segundos` = 600s) quebrava SEMPRE os
     * PDFs grandes do backlog de produção (o maior tem 111 páginas, ~10-18
     * min de OCR no hardware medido) -- nunca dava tempo de terminar, em
     * NENHUMA tentativa.
     */
    private function extrairComOcrLocal(DocumentoTexto $registro, string $absoluto, ?int $paginas): void
    {
        $python = (string) config('documentos.ocr.python');
        $script = (string) config('documentos.ocr.script');

        // Checagem ANTES de tentar rodar: servidor novo sem o venv
        // provisionado (docs/DEPLOY.md, "OCR local (PP-OCRv6)") não pode
        // derrubar o lote -- vira `sem_texto` com um motivo que quem opera
        // entende de cara, em vez de um "No such file or directory" cru
        // vindo do sistema operacional.
        if (!is_file($python) || !is_file($script)) {
            $this->marcarSemTexto($registro, 'OCR local não instalado no servidor.', $paginas);

            return;
        }

        $timeout = $this->timeoutOcr($paginas);
        $threads = (string) config('documentos.ocr.threads');
        $modelo = (string) config('documentos.ocr.modelo');
        $dpi = (string) config('documentos.ocr.dpi');

        try {
            $resultado = Process::timeout($timeout)
                ->env([
                    'OMP_NUM_THREADS' => $threads,
                    'OPENBLAS_NUM_THREADS' => $threads,
                    'MKL_NUM_THREADS' => $threads,
                ])
                ->run(['nice', '-n', '19', $python, $script, $absoluto, '--modelo', $modelo, '--dpi', $dpi]);
        } catch (ProcessTimedOutException $e) {
            $this->marcarFalhou(
                $registro,
                "Timeout ao transcrever o PDF por OCR local (excedeu {$timeout}s).",
                $paginas
            );

            return;
        } catch (\Throwable $e) {
            // Falha ao INICIAR o processo (binario sem permissao de
            // execucao, venv corrompido) -- diferente do pre-check acima
            // (arquivo ausente) e diferente de "rodou e saiu != 0" (tratado
            // abaixo via successful()).
            $this->marcarFalhou($registro, 'Falha ao iniciar o processo de OCR local: ' . $e->getMessage(), $paginas);

            return;
        }

        if (!$resultado->successful()) {
            $this->marcarFalhou(
                $registro,
                'Falha ao transcrever o PDF por OCR local: ' . trim($resultado->errorOutput()),
                $paginas
            );

            return;
        }

        $texto = trim($resultado->output());

        if ($texto === '') {
            $this->marcarSemTexto($registro, 'OCR local não retornou texto para este documento.', $paginas);

            return;
        }

        $this->marcarPronto($registro, $texto, DocumentoTexto::METODO_OCR_LOCAL, $paginas);
    }

    /**
     * Timeout (segundos) de UMA execucao do OCR local, proporcional as
     * paginas do documento -- `max(minimo, paginas x segundos_por_pagina)`.
     * Justificativa dos padroes em `config/documentos.php` (`ocr.timeout_*`).
     *
     * Quando `$paginas` e desconhecido (ex.: `paginasDoPdf()` nao conseguiu
     * ler um PDF com cabecalho corrompido, mas ainda assim rasterizavel),
     * assume o maior documento CONHECIDO do backlog de producao
     * (`ocr.paginas_padrao_quando_desconhecidas`) em vez de arriscar um
     * timeout curto demais.
     */
    private function timeoutOcr(?int $paginas): int
    {
        $paginasParaCalculo = $paginas ?? (int) config('documentos.ocr.paginas_padrao_quando_desconhecidas');
        $porPagina = (int) config('documentos.ocr.timeout_segundos_por_pagina');
        $minimo = (int) config('documentos.ocr.timeout_minimo_segundos');

        return max($minimo, $paginasParaCalculo * $porPagina);
    }

    /**
     * OCR pelo proprio modelo (plano B, `ocr.motor = ia`): reaproveita
     * exatamente o caminho que `analisar_arquivo` ja usa para mandar PDF ao
     * modelo como `file` input (`AiService::analisarDocumento` ->
     * `callOpenAIWithFile`), passando pelo `IaExecutor` -- so troca a acao
     * para `ocr_documento` (0 credito, catalogada pela parte A) e o usuario
     * por `null`: este comando roda sem ninguem logado, e
     * `IaExecutor::executar()` aceita usuario nulo (so usa pra registrar
     * `user_id` no ledger). A empresa vem do PROPRIO documento -- nunca de
     * sessao ou request, que nao existem aqui.
     *
     * Se o plano da empresa nao tiver o modulo de IA (ou, transitoriamente,
     * nao tiver credito para uma acao ainda sem custo zero configurado),
     * `IaExecutor` recusa com `CreditosIaEsgotadosException` ANTES de
     * chamar o provedor -- tratado aqui como `sem_texto` com o motivo,
     * nunca deixado subir e derrubar o comando.
     */
    private function extrairComOcrIa(DocumentoTexto $registro, Documento $documento, string $absoluto, ?int $paginas): void
    {
        try {
            $texto = IaExecutor::executar(
                $documento->empresa_id,
                null,
                'ocr_documento',
                fn (AiService $s) => $s->analisarDocumento($absoluto, 'application/pdf', self::PROMPT_OCR, self::SYSTEM_PROMPT_OCR)
            )->texto;
        } catch (CreditosIaEsgotadosException $e) {
            $this->marcarSemTexto(
                $registro,
                $e->planoSemIa
                    ? 'PDF digitalizado sem camada de texto e OCR indisponível para o plano.'
                    : 'PDF digitalizado sem camada de texto e sem créditos de IA disponíveis para o OCR.',
                $paginas
            );

            return;
        } catch (\Throwable $e) {
            $this->marcarFalhou($registro, 'Falha ao transcrever o PDF por OCR: ' . $e->getMessage(), $paginas);

            return;
        }

        $texto = trim((string) $texto);

        if ($texto === '') {
            $this->marcarSemTexto($registro, 'OCR não retornou texto para este documento.', $paginas);

            return;
        }

        $this->marcarPronto($registro, $texto, DocumentoTexto::METODO_OCR_IA, $paginas);
    }

    // -------------------------------------------------------- transicoes

    private function marcarPronto(DocumentoTexto $registro, string $texto, string $metodo, ?int $paginas): void
    {
        $texto = self::utf8Valido($texto);
        $registro->status = DocumentoTexto::STATUS_PRONTO;
        $registro->texto = $texto;
        $registro->metodo = $metodo;
        $registro->paginas = $paginas;
        $registro->tokens_estimados = (int) ceil(mb_strlen($texto) / 4);
        $registro->erro = null;
        $registro->extraido_em = now();
    }

    /**
     * Classifica o documento como "precisa de OCR" e devolve para a fila --
     * NUNCA `sem_texto` (que soaria como "terminado, sem texto para
     * sempre") nem `pronto`. Persistir isso é o que permite o comando
     * agendado montar a fila de OCR (`status = pendente AND precisa_ocr =
     * true`) sem reparsear PDF nenhum a cada execução -- só quem chama
     * `extrair($doc, permitirOcr: false)` (a fila nativa) passa por aqui, e
     * só passa UMA vez por arquivo (a próxima vez que este mesmo hash for
     * visto, o documento já não é candidato da fila nativa).
     */
    private function marcarPrecisaOcr(DocumentoTexto $registro, ?int $paginas): void
    {
        $registro->status = DocumentoTexto::STATUS_PENDENTE;
        $registro->precisa_ocr = true;
        $registro->paginas = $paginas;
        $registro->texto = null;
        $registro->metodo = null;
        $registro->tokens_estimados = null;
        $registro->erro = null;
        $registro->extraido_em = null;
    }

    private function marcarSemTexto(DocumentoTexto $registro, string $motivo, ?int $paginas = null): void
    {
        $registro->status = DocumentoTexto::STATUS_SEM_TEXTO;
        $registro->erro = self::motivoGravavel($motivo);
        $registro->texto = null;
        $registro->metodo = null;
        $registro->paginas = $paginas;
        $registro->tokens_estimados = null;
        $registro->extraido_em = null;
    }

    /**
     * Motivo de falha pronto para a coluna `erro`. Mensagens de excecao de
     * parser de PDF podem trazer bytes fora de UTF-8 (nome de fonte em
     * Latin-1, ex. `\xF4`), que o MySQL recusa -- em producao isso travou a
     * fila nativa inteira num documento. E `erro` e TEXT (64 KB): o stderr
     * do Paddle, com traceback e logs, pode passar disso. Guarda o FINAL,
     * onde o traceback diz a causa.
     */
    public static function motivoGravavel(string $motivo): string
    {
        $motivo = self::utf8Valido($motivo);

        return mb_strlen($motivo) > 4000 ? '…' . mb_substr($motivo, -4000) : $motivo;
    }

    /** Bytes invalidos viram `?`; texto ja valido passa intacto. */
    private static function utf8Valido(string $texto): string
    {
        return mb_check_encoding($texto, 'UTF-8') ? $texto : mb_scrub($texto, 'UTF-8');
    }

    private function marcarFalhou(DocumentoTexto $registro, string $motivo, ?int $paginas = null): void
    {
        $registro->status = DocumentoTexto::STATUS_FALHOU;
        $registro->erro = self::motivoGravavel($motivo);
        $registro->texto = null;
        $registro->metodo = null;
        $registro->paginas = $paginas;
        $registro->tokens_estimados = null;
        $registro->extraido_em = null;
    }

    /** Espacos colapsados, quebras preservadas, controles fora -- mesma normalizacao do societario. */
    private function normalizar(string $texto): string
    {
        // Antes dos `preg_replace` com `/u`: com UTF-8 invalido eles devolvem
        // null, e o `?? $texto` gravaria o texto cru -- que o MySQL recusa.
        $texto = self::utf8Valido($texto);
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        $texto = preg_replace('/[^\P{C}\n\t]+/u', '', $texto) ?? $texto;
        $texto = preg_replace('/[ \t\x{00A0}]+/u', ' ', $texto) ?? $texto;
        $texto = preg_replace('/ *\n */', "\n", $texto) ?? $texto;
        $texto = preg_replace('/\n{3,}/', "\n\n", $texto) ?? $texto;

        return trim($texto);
    }
}
