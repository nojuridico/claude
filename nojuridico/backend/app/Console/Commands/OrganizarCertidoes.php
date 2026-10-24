<?php

namespace App\Console\Commands;

use App\Models\Certidao;
use App\Models\CertidaoCategoria;
use App\Services\Certidoes\CatalogoTipos;
use App\Services\Certidoes\ClassificadorTipo;
use App\Services\Certidoes\ExtratorDocumentoTitular;
use App\Services\Certidoes\ResultadoDocumento;
use App\Services\Certidoes\TitularResolver;
use App\Services\Certidoes\VigenciaCertidoes;
use App\Services\Documentos\ExtratorDeTexto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * "Organizacao do legado" da spec de certidoes v3: para cada empresa (a) que
 * ainda nao tem tipo -- semeia o catalogo; (b) classifica `categoria_id` por
 * palavras-chave do NOME e, quando ha anexo em PDF, refina/preenche pelo
 * TEXTO do documento (ver `ClassificadorTipo`) -- o que nao casar fica sem
 * tipo, uma pendencia de organizacao pra resolver na tela; (c) aplica o
 * `resultado` legado (C2) onde ainda esta no default; (d) reconstroi a
 * cadeia vigente/substituida (C3) a partir da data de emissao.
 *
 * Idempotente -- pode rodar de novo sem duplicar nem desfazer nada (so
 * RECALCULA, de forma deterministica, a partir do estado atual). Mesmo
 * padrao de `--dry-run` do `certidoes:vincular-titulares`: grava DENTRO de
 * uma transacao e desfaz com ROLLBACK no final, pra o preview de uma
 * empresa poder depender do catalogo/classificacao de uma anterior no mesmo
 * dry-run.
 *
 * `--reclassificar`: por padrao so classifica certidao SEM tipo (categoria_id
 * nulo) -- reclassificar quem ja tem tipo poderia sobrescrever uma correcao
 * manual feita na tela. Mas o legado real ja rodou `certidoes:organizar` uma
 * vez SEM o texto do PDF (so pelo nome), e por isso classificou errado
 * certidoes de 1º/2º grau (e criminais) que compartilham o mesmo nome
 * generico -- `--reclassificar` existe para CORRIGIR esse passado: reroda a
 * classificacao (agora com o texto) em toda certidao, mesmo as ja
 * classificadas, e depois reconstroi C3 do zero, desfazendo substituicoes
 * que so existiam por causa do erro de classificacao.
 *
 * `--revalidar-titular`: outro defeito real do legado -- a IA antiga vinculou
 * certidoes de empresas DIFERENTES (nome parecido, mesmo tipo) ao MESMO
 * titular. Pra cada certidao com texto de PDF, extrai o documento do TITULAR
 * direto do texto (`ExtratorDocumentoTitular`) e, se ele apontar pra uma
 * Parte diferente da atual, reatribui -- ANTES da reconstrucao do C3 (v.
 * `organizarEmpresa`), pra a cadeia vigente/substituida ja considerar o
 * titular certo.
 */
class OrganizarCertidoes extends Command
{
    protected $signature = 'certidoes:organizar
        {--empresa= : Roda so para esta empresa (id) -- sem a opcao, roda para todas as que tem certidoes}
        {--reclassificar : Reclassifica tambem certidoes que ja tem tipo atribuido (usa o texto do PDF para corrigir classificacoes antigas, so pelo nome)}
        {--revalidar-titular : Reconfere o titular de cada certidao com PDF pelo documento lido no PROPRIO texto, corrigindo vinculos errados do legado}
        {--dry-run : So mostra o que faria, sem gravar nada}';

    protected $description = 'Organiza o legado de certidoes: semeia o catalogo, classifica por palavras-chave (nome + texto do PDF), revalida titular (opcional), aplica o resultado legado e reconstroi vigente/substituida (C3)';

    private ExtratorDeTexto $extrator;

    private ExtratorDocumentoTitular $extratorDocumentoTitular;

    private TitularResolver $titularResolver;

    private ResultadoDocumento $resultadoDocumento;

    public function __construct()
    {
        parent::__construct();
        $this->extrator = new ExtratorDeTexto();
        $this->extratorDocumentoTitular = new ExtratorDocumentoTitular();
        $this->titularResolver = new TitularResolver();
        $this->resultadoDocumento = new ResultadoDocumento();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $reclassificar = (bool) $this->option('reclassificar');
        $revalidarTitular = (bool) $this->option('revalidar-titular');
        $empresaFiltro = $this->option('empresa');

        $query = Certidao::query()->select('empresa_id')->distinct();
        if ($empresaFiltro !== null) {
            $query->where('empresa_id', (int) $empresaFiltro);
        }
        $empresaIds = $query->pluck('empresa_id')->all();

        $this->info(
            ($dryRun ? '[dry-run] ' : '') .
            'Organizando certidões de ' . count($empresaIds) . ' empresa(s)...'
        );

        $resumoPorEmpresa = [];

        // Mesmo motivo do `certidoes:vincular-titulares`: o dry-run PRECISA
        // gravar de verdade dentro da transacao (pra a classificacao/C3 de
        // uma certidao poder depender do que ja foi feito antes no MESMO
        // dry-run) e desfazer tudo no final com ROLLBACK.
        DB::beginTransaction();

        foreach ($empresaIds as $empresaId) {
            $resumoPorEmpresa[$empresaId] = $this->organizarEmpresa((int) $empresaId, $dryRun, $reclassificar, $revalidarTitular);
        }

        if ($dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        $this->imprimirResumo($resumoPorEmpresa, $dryRun);

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    private function organizarEmpresa(int $empresaId, bool $dryRun, bool $reclassificar, bool $revalidarTitular = false): array
    {
        $resumo = [
            'catalogados' => 0, 'reclassificados' => 0, 'sem_tipo' => 0, 'resultado_aplicado' => 0,
            'resultado_lido_pdf' => 0, 'titulares_corrigidos' => 0, 'titulares_conferir' => 0,
            'vigentes' => 0, 'substituidas' => 0, 'refinadas_por_texto' => 0, 'empates_mesmo_dia' => 0,
            'hash_preenchido' => 0,
        ];

        (new CatalogoTipos())->garantir($empresaId);

        $classificador = new ClassificadorTipo();
        $tipos = CertidaoCategoria::where('empresa_id', $empresaId)->where('ativa', true)->get();

        $certidoes = Certidao::where('empresa_id', $empresaId)->orderBy('id')->get();

        foreach ($certidoes as $certidao) {
            $texto = null;
            $textoJaCalculado = false;

            // C3 da revisao pos-staging: `certidoes:organizar` tambem
            // preenche o `hash_arquivo` (sha256) do legado que ainda nao tem
            // -- a migration de dados ja cobre a maioria, isto pega o que
            // ficou pra tras (arquivo movido/indisponivel na hora da
            // migration e disponivel agora, por exemplo).
            if ($certidao->hash_arquivo === null && !empty($certidao->anexo)) {
                $hashArquivo = $this->hashSha256DoAnexo($certidao->anexo);
                if ($hashArquivo !== null) {
                    $certidao->update(['hash_arquivo' => $hashArquivo]);
                    $resumo['hash_preenchido']++;
                }
            }

            if ($certidao->categoria_id === null || $reclassificar) {
                $tipoAnterior = $certidao->categoria_id;
                $texto = $this->textoDoAnexo($certidao->anexo);
                $textoJaCalculado = true;

                $tipo = $classificador->classificar($certidao->nome, $tipos, $texto);

                if ($texto !== null) {
                    $tipoSoPeloNome = $classificador->classificar($certidao->nome, $tipos);
                    if ($tipoSoPeloNome?->id !== $tipo?->id) {
                        $resumo['refinadas_por_texto']++;
                    }
                }

                if ($tipo !== null && $tipo->id !== $tipoAnterior) {
                    $certidao->update(['categoria_id' => $tipo->id]);

                    if ($tipoAnterior === null) {
                        $resumo['catalogados']++;
                        $this->line(sprintf(
                            '%s[certidão #%d] "%s" classificada como "%s"',
                            $dryRun ? '  [dry-run] ' : '  ',
                            $certidao->id, $certidao->nome, $tipo->nome
                        ));
                    } else {
                        $resumo['reclassificados']++;
                        $this->line(sprintf(
                            '%s[certidão #%d] "%s" reclassificada de "%s" para "%s"',
                            $dryRun ? '  [dry-run] ' : '  ',
                            $certidao->id, $certidao->nome,
                            $tipos->firstWhere('id', $tipoAnterior)?->nome ?? "#{$tipoAnterior}",
                            $tipo->nome
                        ));
                    }
                } elseif ($tipo === null && $tipoAnterior === null) {
                    $resumo['sem_tipo']++;
                    $this->line(sprintf(
                        '%s[certidão #%d] "%s" sem tipo correspondente -- pendência de organização.',
                        $dryRun ? '  [dry-run] ' : '  ',
                        $certidao->id, $certidao->nome
                    ));
                }
            }

            // C2: resultado legado -- revisão pós-staging: a regra antiga só
            // agia quando `possui_apontamentos_pendencias`, e nunca tocava
            // numa certidão que já estava no default 'indeterminado' sem
            // esse flag (ou seja: nunca aplicava nada na maioria do legado).
            // Agora, ainda só quando o valor está no default (nunca
            // sobrescreve uma escolha explícita da tela): (1) tenta ler o
            // PRÓPRIO texto do PDF (`ResultadoDocumento`, mais confiável);
            // (2) sem texto ou sem marcador nenhum nele, cai no proxy antigo
            // (apontamento pendente -> positiva); (3) sem apontamento mas
            // com anexo, assume negativa (documento anexado, sem pendência
            // sinalizada). Tipos cadastrais (Comprovante CNPJ, Simplificada,
            // Específica) não têm noção de negativa/positiva -- ficam de
            // fora, sempre 'indeterminado' (a API/tela devem tratar isso
            // como "Não se aplica" quando a categoria for esfera=cadastral).
            $categoriaAtual = $tipos->firstWhere('id', $certidao->categoria_id);
            $esferaAtual = $categoriaAtual->esfera ?? null;

            if ($esferaAtual !== 'cadastral' && $certidao->resultado === 'indeterminado') {
                if (!$textoJaCalculado) {
                    $texto = $this->textoDoAnexo($certidao->anexo);
                    $textoJaCalculado = true;
                }

                $detectado = $this->resultadoDocumento->detectar($texto);

                if ($detectado !== null) {
                    $certidao->update(['resultado' => $detectado]);
                    $resumo['resultado_lido_pdf']++;
                } elseif ($certidao->possui_apontamentos_pendencias) {
                    $certidao->update(['resultado' => 'positiva']);
                    $resumo['resultado_aplicado']++;
                } elseif (!empty($certidao->anexo)) {
                    $certidao->update(['resultado' => 'negativa']);
                    $resumo['resultado_aplicado']++;
                }
            }

            // `--revalidar-titular`: o defeito real do legado descrito na
            // spec -- duas certidões de EMPRESAS DIFERENTES vinculadas ao
            // MESMO titular pela IA antiga. O texto do PDF é a fonte de
            // verdade: se o documento lido nele apontar pra outra Parte da
            // empresa, reatribui; se não casar com Parte nenhuma, so avisa
            // (nunca cria Parte aqui); sem documento nenhum no texto, não
            // mexe. Roda ANTES do C3, pra a cadeia vigente/substituida já
            // considerar o titular corrigido.
            if ($revalidarTitular) {
                if (!$textoJaCalculado) {
                    $texto = $this->textoDoAnexo($certidao->anexo);
                    $textoJaCalculado = true;
                }

                if ($texto !== null) {
                    $documento = $this->extratorDocumentoTitular->extrair($texto);

                    if ($documento !== null) {
                        $resultadoTitular = $this->titularResolver->resolver($empresaId, null, $documento, 'pj');

                        if ($resultadoTitular->parte !== null && $resultadoTitular->parte->id !== $certidao->parte_id) {
                            $nomeAntigo = $certidao->parte?->nomeExibicao() ?? '(sem titular)';
                            $nomeNovo = $resultadoTitular->parte->nomeExibicao();

                            $certidao->update(['parte_id' => $resultadoTitular->parte->id]);
                            $resumo['titulares_corrigidos']++;

                            $this->line(sprintf(
                                '%s[certidão #%d] titular corrigido pelo PDF: %s -> %s (documento lido)',
                                $dryRun ? '  [dry-run] ' : '  ',
                                $certidao->id, $nomeAntigo, $nomeNovo
                            ));
                        } elseif ($resultadoTitular->parte === null) {
                            $resumo['titulares_conferir']++;

                            $this->line(sprintf(
                                '%s[certidão #%d] documento lido no PDF (%s) não casa com nenhuma parte da empresa -- conferir.',
                                $dryRun ? '  [dry-run] ' : '  ',
                                $certidao->id, $this->formatarDocumento($documento)
                            ));
                        }
                    }
                }
            }
        }

        // C3: reconstroi a cadeia vigente/substituida por titular+tipo, na
        // ordem da data de emissao (nulos primeiro -- "vigente sem emissao"
        // e sempre substituida por qualquer proxima, igual a regra do
        // store/update). Reconstruida do ZERO -- inclusive quando
        // `--reclassificar` corrigiu a classificacao de uma certidao, o que
        // desfaz substituicoes que so existiam por causa do tipo errado.
        $vigencia = new VigenciaCertidoes();
        $certidoesComTipo = Certidao::where('empresa_id', $empresaId)
            ->whereNotNull('parte_id')
            ->whereNotNull('categoria_id')
            ->get()
            ->groupBy(fn (Certidao $c) => $c->parte_id . ':' . $c->categoria_id);

        $hashPorCertidao = [];

        foreach ($certidoesComTipo as $grupo) {
            $ordenado = $grupo->sortBy(fn (Certidao $c) => [$c->data_emissao?->timestamp ?? -1, $c->id])->values();

            foreach ($ordenado as $certidao) {
                if ($certidao->substituida_por_id !== null) {
                    $certidao->update(['substituida_por_id' => null]); // recalculo do zero, deterministico.
                }
            }

            // Uma UNICA varredura, sempre comparando o "vigente" corrente
            // com o proximo candidato -- e nao (como fazia antes) chamar
            // `aplicarSubstituicao` para CADA certidao contra TODAS as
            // outras ainda vigentes. A ordenacao ascendente ([emissao, id])
            // ja garante que o proximo nunca e cronologicamente anterior ao
            // vigente corrente -- exceto no EMPATE (mesma data_emissao),
            // onde os dois lados da comparacao (`gte`) sao verdadeiros: sem
            // essa varredura em UMA direcao so, as duas se substituiriam
            // mutuamente (nenhuma ficaria vigente). Com a varredura, quem
            // processa primeiro (id menor, pelo desempate do sort) e quem
            // FICA substituida -- "substitui a de id menor" da spec.
            $indiceVigente = 0;
            for ($i = 1; $i < $ordenado->count(); $i++) {
                $vigenteAtual = $ordenado[$indiceVigente];
                $proximaCandidata = $ordenado[$i];

                // Empate de data_emissao entre vizinhas do MESMO
                // titular+tipo: mesmo hash de arquivo => duplicata clara (a
                // substituicao segue normal, sem aviso); hashes diferentes
                // (ou hash indisponivel) => a substituicao ainda acontece
                // (a de id menor perde, mesma regra de sempre), mas conta
                // como pendencia pra conferir -- pode ser duas certidoes
                // emitidas no mesmo dia por engano, ou so falta de precisao
                // na data.
                if ($vigenteAtual->data_emissao !== null
                    && $proximaCandidata->data_emissao !== null
                    && $vigenteAtual->data_emissao->equalTo($proximaCandidata->data_emissao)
                ) {
                    $hashVigente = $hashPorCertidao[$vigenteAtual->id] ??= $this->hashDoAnexo($vigenteAtual->anexo);
                    $hashProxima = $hashPorCertidao[$proximaCandidata->id] ??= $this->hashDoAnexo($proximaCandidata->anexo);

                    $mesmoArquivo = $hashVigente !== null && $hashProxima !== null && $hashVigente === $hashProxima;

                    if (!$mesmoArquivo) {
                        $resumo['empates_mesmo_dia']++;
                    }
                }

                if ($vigencia->substitui($proximaCandidata, $vigenteAtual)) {
                    $vigenteAtual->update(['substituida_por_id' => $proximaCandidata->id]);
                    $indiceVigente = $i;
                }
            }

            $vigentesDoGrupo = Certidao::whereIn('id', $ordenado->pluck('id'))->whereNull('substituida_por_id')->count();
            $resumo['vigentes'] += $vigentesDoGrupo;
            $resumo['substituidas'] += $ordenado->count() - $vigentesDoGrupo;
        }

        return $resumo;
    }

    /**
     * O texto do PDF do anexo da certidao -- so quando ha anexo, o arquivo
     * de fato existe no disco `public` e e um PDF. Sem nenhuma dessas tres
     * coisas (ou se a extracao falhar/nao confiar no texto -- ver
     * `ExtratorDeTexto::textoDePdf`), volta null e o classificador segue so
     * pelo nome, como sempre fez.
     */
    private function textoDoAnexo(?string $anexoUrl): ?string
    {
        $path = $this->pathAbsolutoDoAnexo($anexoUrl);

        if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }

        return $this->extrator->textoDePdf($path);
    }

    /** O hash (md5) do arquivo do anexo -- null sem anexo, arquivo ausente, ou qualquer falha de leitura. */
    private function hashDoAnexo(?string $anexoUrl): ?string
    {
        $path = $this->pathAbsolutoDoAnexo($anexoUrl);

        if ($path === null) {
            return null;
        }

        $hash = @md5_file($path);

        return $hash === false ? null : $hash;
    }

    /**
     * O sha256 do arquivo do anexo -- para a coluna `certidoes.hash_arquivo`
     * (C3 da revisao pos-staging). Separado de `hashDoAnexo` (md5) de
     * proposito: aquele e so um detalhe interno de comparacao no empate de
     * mesmo dia (C3 original), este e o hash PERSISTIDO que a analise de IA
     * usa pra achar "arquivo ja cadastrado".
     */
    private function hashSha256DoAnexo(?string $anexoUrl): ?string
    {
        $path = $this->pathAbsolutoDoAnexo($anexoUrl);

        if ($path === null) {
            return null;
        }

        $hash = @hash_file('sha256', $path);

        return $hash === false ? null : $hash;
    }

    /**
     * O path ABSOLUTO no disco `public` a partir da URL guardada em `anexo`
     * -- mesma derivacao (e mesma protecao contra travessia de diretorio) de
     * `CertidaoController::pathRelativoDoAnexo`, so que ja resolvida pro
     * caminho no disco e confirmada a existencia do arquivo.
     */
    private function pathAbsolutoDoAnexo(?string $anexoUrl): ?string
    {
        if ($anexoUrl === null || $anexoUrl === '') {
            return null;
        }

        $posicao = strpos($anexoUrl, 'storage/');
        if ($posicao === false) {
            return null;
        }

        $relativo = ltrim(substr($anexoUrl, $posicao + strlen('storage/')), '/');

        if ($relativo === '') {
            return null;
        }

        $segmentos = explode('/', $relativo);
        if (in_array('..', $segmentos, true) || in_array('.', $segmentos, true)) {
            return null;
        }

        if (!Storage::disk('public')->exists($relativo)) {
            return null;
        }

        return Storage::disk('public')->path($relativo);
    }

    /** So pra exibir na mensagem -- 14 digitos vira CNPJ mascarado, 8 vira raiz mascarada, qualquer outra coisa fica cru. */
    private function formatarDocumento(string $digitos): string
    {
        return match (strlen($digitos)) {
            14 => TitularResolver::mascararCnpj($digitos),
            8 => TitularResolver::mascararRaiz($digitos),
            default => $digitos,
        };
    }

    /** @param array<int, array<string, int>> $resumoPorEmpresa */
    private function imprimirResumo(array $resumoPorEmpresa, bool $dryRun): void
    {
        $this->newLine();
        $this->info(($dryRun ? '[dry-run] ' : '') . 'Resumo por empresa:');

        if (count($resumoPorEmpresa) === 0) {
            $this->line('  (nenhuma empresa com certidões encontrada)');
            return;
        }

        foreach ($resumoPorEmpresa as $empresaId => $resumo) {
            $this->line("  Empresa #{$empresaId}:");
            $this->line("    classificadas por palavra-chave: {$resumo['catalogados']}");
            $this->line("    reclassificadas (--reclassificar): {$resumo['reclassificados']}");
            $this->line("    refinadas pelo texto do PDF: {$resumo['refinadas_por_texto']}");
            $this->line("    sem tipo correspondente (pendência de organização): {$resumo['sem_tipo']}");
            $this->line("    resultado lido do PDF: {$resumo['resultado_lido_pdf']}");
            $this->line("    resultado legado aplicado: {$resumo['resultado_aplicado']}");
            $this->line("    titulares corrigidos pelo PDF: {$resumo['titulares_corrigidos']}");
            $this->line("    titulares a conferir: {$resumo['titulares_conferir']}");
            $this->line("    vigentes: {$resumo['vigentes']}");
            $this->line("    substituídas: {$resumo['substituidas']}");
            $this->line("    empates de mesmo dia (conferir): {$resumo['empates_mesmo_dia']}");
            $this->line("    hash de arquivo preenchido: {$resumo['hash_preenchido']}");
        }
    }
}
