<?php

/*
|--------------------------------------------------------------------------
| OCR de documentos escaneados (Camada 0 da IA que le e busca em
| documentos, spec `docs/superpowers/specs/2026-09-22-ia-busca-em-documentos.md`)
|--------------------------------------------------------------------------
|
| Arquivo PROPRIO, e nao uma secao dentro de config/ia.php: o motor `local`
| (o padrao, decisao do dono do produto) NAO e uma chamada de IA -- e um
| processo Python rodando no proprio servidor (PP-OCRv6, PaddlePaddle,
| pesos do Hugging Face), sem token de provedor, sem custo por pagina e,
| principalmente, sem o documento do cliente sair do servidor para ser
| lido. Misturar essas chaves com credito/modelo/prompt de config/ia.php
| juntaria duas infraestruturas que so coincidem em servir o mesmo caso de
| uso (texto de PDF sem camada de texto confiavel) -- e
| `TextoDocumentoService` decide qual delas usar ANTES de tocar em
| config/ia.php.
*/

return [
    'ocr' => [
        /*
         * 'local' (padrao): roda scripts/ocr/ocr_pdf.py no proprio servidor
         * via `Process`, custo zero por pagina, documento nunca sai da
         * maquina.
         *
         * 'ia': plano B -- manda o PDF para o modelo (Luna) via
         * `IaExecutor`/`AiService::analisarDocumento`, o caminho que
         * existia antes desta fatia e que CONTINUA funcionando. Trocavel
         * por env, sem deploy de codigo nem reinicio alem do
         * `config:clear` (esta app nunca roda com config cacheada -- ver
         * docs/DEPLOY.md): e o botao de emergencia para o dia em que o OCR
         * local falhar em producao (venv corrompido, disco sem espaco para
         * os pesos do modelo etc.) e for preciso continuar operando
         * enquanto se investiga, sem esperar um deploy.
         */
        'motor' => env('OCR_MOTOR', 'local'),

        // Python do venv ISOLADO que tem paddleocr/onnxruntime instalados --
        // nunca o `php`/`python3` do sistema nem o venv de outro projeto
        // (ver docs/DEPLOY.md, secao "OCR local (PP-OCRv6)", para o passo a
        // passo de instalacao e a lista de versoes fixadas).
        'python' => env('OCR_PYTHON_BIN', '/opt/nojuridico-ocr/venv/bin/python'),

        // Script que de fato roda o OCR. Caminho absoluto por padrao
        // (dentro do proprio repositorio) -- so existe como env para
        // desenvolvimento/teste fora do layout padrao do projeto.
        'script' => env('OCR_SCRIPT_PATH', base_path('scripts/ocr/ocr_pdf.py')),

        /*
         * Modelo do PP-OCRv6 passado como `--modelo` para o script
         * (`tiny|small|medium`).
         *
         * `small`, medido no PROPRIO servidor de producao (2 vCPUs, sem
         * GPU) contra o texto nativo de um contrato como gabarito: 99,6%
         * das palavras e 10/10 numeros criticos (CPF, CNPJ, valores)
         * corretos, a 5 s/pagina e ~1,5 GB de RAM por processo. O `medium`
         * a 150 dpi ganha so 0 pontos percentuais de acerto de palavras
         * (mesmos 99,6%) e ainda troca um digito de CEP -- 3x mais lento e
         * 60% mais RAM sem ficar mais confiavel. `small` e o ponto medido
         * onde velocidade e memoria caem muito sem perder confiabilidade
         * nos numeros que importam num contrato.
         */
        'modelo' => env('OCR_MODELO', 'small'),

        /*
         * Resolucao (DPI) do rasterizador de PDF->imagem antes do OCR,
         * passada como `--dpi` para o script.
         *
         * 150, mesma medicao do `modelo` acima: a combinacao small+150dpi e
         * a que bateu 99,6%/10-de-10 SEM subir para os 16 s/pagina do
         * medium+150dpi nem os 36 s/pagina do medium+200dpi -- dpi mais
         * alto so ajudaria fonte muito pequena, que nao e o caso dos
         * contratos medidos.
         */
        'dpi' => (int) env('OCR_DPI', 150),

        /*
         * Threads para OMP_NUM_THREADS/OPENBLAS_NUM_THREADS/MKL_NUM_THREADS
         * (ver `TextoDocumentoService::extrairComOcrLocal()`).
         *
         * 2 (nao 1): medido no proprio servidor de producao (2 vCPUs) --
         * com 1 thread o MESMO documento leva ~2x mais tempo (contencao de
         * CPU sobra sem uso, o servidor tem exatamente 2 vCPUs para dar).
         * `nice -n 19` (mantido, prioridade minima) e quem garante que a
         * producao continua com precedencia de CPU mesmo com as 2 threads
         * do OCR competindo -- o `nice` resolve a PRIORIDADE, as threads
         * resolvem o PARALELISMO; sao problemas diferentes.
         */
        'threads' => (int) env('OCR_THREADS', 2),

        /*
         * Timeout de UMA execucao do script, agora PROPORCIONAL as paginas
         * do PDF -- substitui a antiga chave fixa `timeout_segundos`
         * (600s), que quebrava SEMPRE os PDFs grandes: no hardware medido
         * (2 vCPUs, sem GPU, small/150dpi/2 threads = ~5 s/pagina), um
         * documento de 111 paginas (o maior do backlog de producao) leva
         * ~10-18 min so de OCR, alem da primeira carga do modelo em
         * memoria -- sempre mais que 600s, sempre `falhou`, em TODA
         * tentativa (nunca so uma vez).
         *
         * `timeout_minimo_segundos`: piso para documentos pequenos e para
         * absorver a carga do primeiro processo (modelo ainda nao aquecido
         * em memoria) -- sem piso, um PDF de 1 pagina teria um timeout de
         * so `timeout_segundos_por_pagina` segundos, curto demais para
         * cobrir esse custo fixo.
         *
         * `timeout_segundos_por_pagina` = 20: 4x os 5 s/pagina medidos.
         * Essa folga de ~4x cobre paginas mais densas que o contrato usado
         * no benchmark (mais texto por pagina = mais caixas para o
         * detector) e o servidor sob carga real (producao e staging na
         * MESMA maquina, `nice -n 19` reduz mas nao zera a disputa por
         * CPU) -- sem folga geraria o mesmo problema que motivou esta
         * mudanca, so com um teto maior.
         */
        'timeout_minimo_segundos' => (int) env('OCR_TIMEOUT_MINIMO_SEGUNDOS', 120),
        'timeout_segundos_por_pagina' => (int) env('OCR_TIMEOUT_SEGUNDOS_POR_PAGINA', 20),

        /*
         * Paginas assumidas quando o numero de paginas do PDF e desconhecido
         * (`ExtratorDeTexto::paginasDoPdf()` nao conseguiu ler, ex.: PDF com
         * cabecalho corrompido mas ainda assim rasterizavel) -- usa o maior
         * documento CONHECIDO do backlog de producao (111 paginas) como
         * teto seguro, em vez de arriscar um timeout curto demais para um
         * documento que pode ser tao grande quanto o maior ja visto.
         */
        'paginas_padrao_quando_desconhecidas' => (int) env('OCR_PAGINAS_PADRAO_QUANDO_DESCONHECIDAS', 111),
    ],
];
