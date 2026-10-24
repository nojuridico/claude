<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Pasta;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\Ferramentas\BuscarEmDocumentosFerramenta;
use App\Services\Ia\Ferramentas\IaFerramentaRegistro;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ferramenta 4 do chat de IA (Camada 2, spec `2026-09-22-ia-busca-em-documentos.md`,
 * parte D): busca por palavra-chave em `documento_textos` (MATCH() AGAINST()).
 *
 * ## Por que `DatabaseTruncation`, e não `RefreshDatabase`, nesta classe
 *
 * O índice FULLTEXT do InnoDB só é atualizado no COMMIT da transação que
 * insere a linha. `RefreshDatabase` embrulha CADA teste numa transação que
 * nunca commita de verdade (dá ROLLBACK no fim) -- então qualquer
 * `MATCH(texto) AGAINST(...)` sobre uma linha inserida DENTRO do próprio
 * teste simplesmente não encontraria nada, e os testes desta classe
 * passariam "vazios" pelo motivo ERRADO (índice desatualizado), não porque a
 * busca de fato funciona. `DatabaseTruncation` migra uma vez e trunca as
 * tabelas entre testes SEM embrulhar nada em transação -- os INSERTs desta
 * classe commitam de verdade, o InnoDB atualiza o índice, e o MATCH() passa
 * a encontrar as linhas pelos motivos certos.
 */
class FerramentaBuscarEmDocumentosTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Lista BRANCA (nao lista negra) das tabelas truncadas entre os testes
     * desta classe -- so as que os helpers abaixo de fato povoam. Sem isto,
     * `DatabaseTruncation` trunca TODA tabela do banco a cada teste,
     * incluindo tabelas de catalogo que MIGRATIONS (nao seeders) povoam uma
     * unica vez (`habilidades`, por exemplo, em
     * `2026_08_27_100001_sincronizar_catalogo_de_habilidades.php`) -- e
     * quando isso e truncado, essa mesma execucao do PHPUnit fica sem esses
     * dados para o resto da suite (o truncamento aqui e um COMMIT de
     * verdade, ao contrario do `RefreshDatabase` de outros testes, que
     * protege esses dados iniciais dentro da transacao revertida). Foi
     * assim que a primeira versao desta classe quebrou
     * `CatalogoPermissoesTest`/`BackfillRiscosTest`/etc. quando rodada junto
     * do resto da suite.
     */
    protected array $tablesToTruncate = [
        'empresas', 'planos', 'item_planos', 'assinaturas',
        'users', 'grupos', 'grupo_habilidades', 'user_empresas',
        'pastas', 'documentos', 'documento_textos',
        'ai_configs', 'ia_conversas', 'ia_mensagens', 'ia_consumos',
    ];

    /**
     * `PastaAcessoService` cacheia bloqueios em propriedades estaticas por
     * `"{userId}:{empresaId}"`, limpas só quando alguém edita acesso de
     * pasta (ver PastaController) -- em produção isso nunca importa (cada
     * requisição HTTP real é um processo PHP novo), mas `DatabaseTruncation`
     * faz TRUNCATE entre os testes desta classe, e TRUNCATE reinicia o
     * AUTO_INCREMENT do MySQL/InnoDB: o id de usuário/empresa do teste N+1
     * pode ser IGUAL ao de um teste anterior, reusando por engano a entrada
     * de cache estática dele. Limpar no início de cada teste evita esse
     * vazamento entre testes que só existe por causa do truncamento.
     */
    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();
    }

    /**
     * Trunca de novo DEPOIS de cada teste (a trait só trunca ANTES). Sem
     * isto, o que o ÚLTIMO teste desta classe insere nas tabelas da lista
     * branca acima (`$tablesToTruncate`) fica committado de verdade e
     * "escapa" para os testes de QUALQUER outro arquivo que rode depois no
     * mesmo processo do PHPUnit -- foi exatamente isso que fez
     * `ModeloHibridoTest`/`TrocarModeloIaDaPlataformaMigrationTest`
     * (que dependem de não haver nenhum `ai_configs` de plataforma residual)
     * falharem quando esta classe rodava antes deles na suíte inteira.
     */
    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections();
        parent::tearDown();
    }

    private int $seq = 0;

    private function empresaComPlano(): Empresa
    {
        $this->seq++;

        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Busca {$this->seq}",
            'cnpj' => sprintf('8%d.000.000/0001-00', $this->seq),
            'email' => "busca{$this->seq}@exemplo.test",
        ]);

        $plano = Plano::create([
            'nome' => 'Plano Busca ' . $this->seq, 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $empresa;
    }

    /** Usuario NAO-owner (owner ignora sigilo de pasta) com as habilidades dadas via grupo. */
    private function usuarioComHabilidades(Empresa $empresa, array $habilidades): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);

        $grupoId = null;
        if ($habilidades !== []) {
            $grupo = Grupo::forceCreate(['nome' => 'Grupo Teste', 'empresa_id' => $empresa->id, 'ativo' => true]);
            foreach ($habilidades as $nome) {
                $h = Habilidade::firstOrCreate(['nome' => $nome]);
                $grupo->habilidades()->attach($h->id);
            }
            $grupoId = $grupo->id;
        }

        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $user;
    }

    private function owner(Empresa $empresa): User
    {
        $owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $owner->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        return $owner;
    }

    /** Documento com texto extraído já `pronto` -- o estado que a busca considera. */
    private function documentoComTexto(
        Empresa $empresa,
        string $texto,
        array $atributosDocumento = [],
        string $status = DocumentoTexto::STATUS_PRONTO
    ): Documento {
        $documento = Documento::forceCreate(array_merge([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento de teste',
            'status' => Documento::STATUS_RASCUNHO,
        ], $atributosDocumento));

        DocumentoTexto::create([
            'documento_id' => $documento->id,
            'empresa_id' => $empresa->id,
            'texto' => $texto,
            'metodo' => DocumentoTexto::METODO_HTML,
            'status' => $status,
            'paginas' => null,
            'tokens_estimados' => (int) ceil(mb_strlen($texto) / 4),
        ]);

        return $documento;
    }

    // -------------------------------------------------------- FULLTEXT básico

    public function test_encontra_por_termo_simples_com_trecho_de_contexto(): void
    {
        $empresa = $this->empresaComPlano();
        $documento = $this->documentoComTexto(
            $empresa,
            'Cláusula décima segunda. Este contrato possui cláusula de não concorrência aplicável por dois anos após o término.',
            ['titulo' => 'Contrato com não concorrência']
        );

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => 'concorrência',
        ]);

        $this->assertSame(1, $resultado['total_candidatos']);
        $this->assertSame($documento->id, $resultado['candidatos'][0]['documento_id']);
        $this->assertSame('Contrato com não concorrência', $resultado['candidatos'][0]['titulo']);
        $this->assertStringContainsString('concorrência', $resultado['candidatos'][0]['trecho']);
    }

    public function test_acento_funciona_nos_dois_sentidos(): void
    {
        $empresa = $this->empresaComPlano();
        $comAcento = $this->documentoComTexto($empresa, 'Este contrato tem uma cláusula de confidencialidade rígida.', ['titulo' => 'Doc acentuado']);
        $semAcento = $this->documentoComTexto($empresa, 'Este outro contrato tem uma clausula de confidencialidade tambem.', ['titulo' => 'Doc sem acento']);

        // Busca SEM acento encontra texto COM acento (collation utf8mb4_unicode_ci
        // do projeto -- confirmado aqui, não só assumido).
        $r1 = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), ['termos' => 'clausula']);
        $idsEncontrados1 = array_column($r1['candidatos'], 'documento_id');
        $this->assertContains($comAcento->id, $idsEncontrados1);
        $this->assertContains($semAcento->id, $idsEncontrados1);

        // Busca COM acento encontra texto SEM acento.
        $r2 = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), ['termos' => 'cláusula']);
        $idsEncontrados2 = array_column($r2['candidatos'], 'documento_id');
        $this->assertContains($comAcento->id, $idsEncontrados2);
        $this->assertContains($semAcento->id, $idsEncontrados2);
    }

    public function test_cnpj_com_pontuacao_usa_fallback_por_like_e_encontra(): void
    {
        $empresa = $this->empresaComPlano();
        $documento = $this->documentoComTexto(
            $empresa,
            'Contrato firmado com a empresa inscrita no CNPJ 18.130.445/0001-51, doravante CONTRATADA.',
            ['titulo' => 'Contrato com CNPJ']
        );
        // Decoy: mesmos dígitos, pontuação diferente -- não deve casar por LIKE literal.
        $this->documentoComTexto($empresa, 'Outro documento menciona 18130445000151 sem pontuação nenhuma.', ['titulo' => 'Decoy sem pontuação']);

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => '18.130.445/0001-51',
        ]);

        $this->assertSame('numero_com_pontuacao_like', $resultado['estrategia_de_busca']);
        $this->assertSame(1, $resultado['total_candidatos']);
        $this->assertSame($documento->id, $resultado['candidatos'][0]['documento_id']);
    }

    public function test_frase_exata_entre_aspas_exige_adjacencia(): void
    {
        $empresa = $this->empresaComPlano();
        $comAFrase = $this->documentoComTexto(
            $empresa,
            'Em caso de rompimento, haverá multa por rescisão antecipada equivalente a dez por cento do valor.',
            ['titulo' => 'Contrato com a frase exata']
        );
        // Tem as mesmas palavras, mas NÃO adjacentes na ordem exata da frase.
        $this->documentoComTexto(
            $empresa,
            'A rescisão deste contrato ocorre normalmente ao fim do prazo; há multa aplicada só em caso de atraso de pagamento.',
            ['titulo' => 'Contrato sem a frase exata']
        );

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => '"multa por rescisão"',
        ]);

        $ids = array_column($resultado['candidatos'], 'documento_id');
        $this->assertContains($comAFrase->id, $ids);
        $this->assertCount(1, $ids);
    }

    // -------------------------------------------------------- isolamento e status

    public function test_nao_devolve_documento_de_outra_empresa(): void
    {
        $empresaA = $this->empresaComPlano();
        $empresaB = $this->empresaComPlano();
        $this->documentoComTexto($empresaB, 'Este documento da empresa B fala sobre abacaxizinho.', ['titulo' => 'Doc de B']);

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresaA->id, $this->usuarioComHabilidades($empresaA, []), [
            'termos' => 'abacaxizinho',
        ]);

        $this->assertSame(0, $resultado['total_candidatos']);
    }

    public function test_so_considera_documento_textos_com_status_pronto(): void
    {
        $empresa = $this->empresaComPlano();
        $this->documentoComTexto($empresa, 'Este texto fala sobre morangoexclusivo em status falhou.', ['titulo' => 'Falhou'], DocumentoTexto::STATUS_FALHOU);
        $pronto = $this->documentoComTexto($empresa, 'Este texto tambem fala sobre morangoexclusivo, mas está pronto.', ['titulo' => 'Pronto'], DocumentoTexto::STATUS_PRONTO);

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => 'morangoexclusivo',
        ]);

        $this->assertSame(1, $resultado['total_candidatos']);
        $this->assertSame($pronto->id, $resultado['candidatos'][0]['documento_id']);
    }

    // -------------------------------------------------------- limites

    public function test_limite_de_candidatos_e_respeitado(): void
    {
        $empresa = $this->empresaComPlano();
        for ($i = 0; $i < 10; $i++) {
            $this->documentoComTexto($empresa, "Documento numero {$i} fala sobre jabuticabaverde em todo lugar.", ['titulo' => "Doc {$i}"]);
        }

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => 'jabuticabaverde',
        ]);

        // 10 documentos batem, mas LIMITE_CANDIDATOS (8) corta a lista.
        $this->assertSame(8, $resultado['total_candidatos']);
        $this->assertCount(8, $resultado['candidatos']);
    }

    public function test_trecho_de_contexto_e_limitado_mesmo_em_texto_gigante(): void
    {
        $empresa = $this->empresaComPlano();
        $antes = str_repeat('parágrafo de enchimento sem relevância nenhuma. ', 200); // ~9800 caracteres
        $depois = str_repeat('outro parágrafo de enchimento depois do termo. ', 200);
        $texto = $antes . 'AQUI ESTA O TERMO RARISSIMO xilofoneazul no meio do documento. ' . $depois;

        $this->documentoComTexto($empresa, $texto, ['titulo' => 'Documento gigante']);

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => 'xilofoneazul',
        ]);

        $this->assertSame(1, $resultado['total_candidatos']);
        $trecho = $resultado['candidatos'][0]['trecho'];
        $this->assertLessThan(600, mb_strlen($trecho), 'O trecho devolvido deve ser um RECORTE, não o documento inteiro.');
        $this->assertStringContainsString('xilofoneazul', $trecho);
        $this->assertLessThan(mb_strlen($texto), mb_strlen($trecho));
    }

    // -------------------------------------------------------- não encontrar nada é honesto

    public function test_nenhum_candidato_avisa_sem_afirmar_ausencia(): void
    {
        $empresa = $this->empresaComPlano();
        $this->documentoComTexto($empresa, 'Documento qualquer, sem relação com a busca.', ['titulo' => 'Doc qualquer']);

        $resultado = (new BuscarEmDocumentosFerramenta())->executar($empresa->id, $this->usuarioComHabilidades($empresa, []), [
            'termos' => 'termoInexistenteNoAcervo',
        ]);

        // A observação instrui a dizer que NÃO ENCONTROU (busca por palavra,
        // sem prova nenhuma) -- nunca a afirmar que a informação "não
        // existe" de forma absoluta (a frase até MENCIONA essa expressão,
        // mas só para dizer ao modelo que ele NÃO deve usá-la).
        $this->assertSame(0, $resultado['total_candidatos']);
        $this->assertStringContainsString('NÃO significa que a informação não existe', $resultado['observacao']);
        $this->assertStringContainsString('não encontrou', $resultado['observacao']);
    }

    // -------------------------------------------------------- permissão

    public function test_ferramenta_so_e_oferecida_a_quem_tem_arquivos_visualizar(): void
    {
        $empresa = $this->empresaComPlano();
        $comHabilidade = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        $semHabilidade = $this->usuarioComHabilidades($empresa, []);

        $nomes = fn (User $u) => array_map(fn ($f) => $f->nome(), IaFerramentaRegistro::disponiveisPara($empresa->id, $u));

        $this->assertContains('buscar_em_documentos', $nomes($comHabilidade));
        $this->assertNotContains('buscar_em_documentos', $nomes($semHabilidade));
    }

    // -------------------------------------------------------- sigilo de pasta (fim-a-fim, via chat)
    //
    // Depende do request() autenticado da requisição HTTP em curso (mesmo
    // motivo documentado em ChatComFerramentasTest) -- por isso os dois
    // testes abaixo passam pelo endpoint de chat de verdade, não chamam
    // executar() direto.

    private function criarAiConfigPlataforma(): void
    {
        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
    }

    private function h(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function fakeChamadaDeFerramenta(string $ferramenta, string $textoFinal, array $argumentos = []): void
    {
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push([
                'id' => 'chatcmpl-1', 'model' => 'gpt-4o',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                        'id' => 'call_1', 'type' => 'function',
                        'function' => ['name' => $ferramenta, 'arguments' => json_encode($argumentos)],
                    ]]],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 20],
            ])
            ->push([
                'id' => 'chatcmpl-2', 'model' => 'gpt-4o',
                'choices' => [['message' => ['role' => 'assistant', 'content' => $textoFinal]]],
                'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 15],
            ]),
        ]);
    }

    private function conteudoDaMensagemFerramenta(): array
    {
        $encontrado = null;
        Http::assertSent(function ($request) use (&$encontrado) {
            $mensagemFerramenta = collect($request->data()['messages'] ?? [])->firstWhere('role', 'tool');
            if (!$mensagemFerramenta) {
                return false;
            }
            $encontrado = json_decode((string) $mensagemFerramenta['content'], true);

            return true;
        });
        $this->assertNotNull($encontrado);

        return $encontrado;
    }

    public function test_usuario_sem_acesso_a_pasta_sigilosa_nao_ve_documento_na_busca(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        $this->documentoComTexto($empresa, 'Este contrato sigiloso tem cláusula de melancialidade rara.', [
            'titulo' => 'Contrato sigiloso', 'pasta_id' => $pastaSigilosa->id,
        ]);
        $this->documentoComTexto($empresa, 'Este contrato visível também tem cláusula de melancialidade rara.', ['titulo' => 'Contrato visível']);

        $this->fakeChamadaDeFerramenta('buscar_em_documentos', 'Encontrei 1 contrato.', ['termos' => 'melancialidade']);

        $conversaId = $this->postJson('/api/empresa/ia/conversas', [], $this->h($empresa))->json('conversa.id');
        $this->postJson("/api/empresa/ia/conversas/{$conversaId}/mensagens", [
            'conteudo' => 'Quais contratos têm cláusula de melancialidade?',
        ], $this->h($empresa))->assertSuccessful();

        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertSame(1, $conteudo['total_candidatos']);
        $this->assertSame('Contrato visível', $conteudo['candidatos'][0]['titulo']);
    }

    public function test_owner_ve_documento_de_pasta_sigilosa_na_busca(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $owner = $this->owner($empresa);
        Sanctum::actingAs($owner);

        $pastaSigilosa = Pasta::forceCreate(['empresa_id' => $empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true]);
        $this->documentoComTexto($empresa, 'Este contrato sigiloso tem cláusula de melancialidade rara.', [
            'titulo' => 'Contrato sigiloso', 'pasta_id' => $pastaSigilosa->id,
        ]);

        $this->fakeChamadaDeFerramenta('buscar_em_documentos', 'Encontrei 1 contrato.', ['termos' => 'melancialidade']);

        $conversaId = $this->postJson('/api/empresa/ia/conversas', [], $this->h($empresa))->json('conversa.id');
        $this->postJson("/api/empresa/ia/conversas/{$conversaId}/mensagens", [
            'conteudo' => 'Quais contratos têm cláusula de melancialidade?',
        ], $this->h($empresa))->assertSuccessful();

        $conteudo = $this->conteudoDaMensagemFerramenta();
        $this->assertSame(1, $conteudo['total_candidatos']);
        $this->assertSame('Contrato sigiloso', $conteudo['candidatos'][0]['titulo']);
    }

    /**
     * `fontes_documentos` (ver IaChatController::enviarMensagem e
     * AiAssistantPanel): metadado id+título dos documentos que a ferramenta
     * referenciou, persistido na mensagem para o frontend poder linkar
     * direto para o documento (`/arquivos?documento=<id>`).
     */
    public function test_resposta_grava_fontes_documentos_com_id_e_titulo(): void
    {
        $this->criarAiConfigPlataforma();
        $empresa = $this->empresaComPlano();
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);
        Sanctum::actingAs($user);

        $documento = $this->documentoComTexto($empresa, 'Este contrato tem cláusula de melancialidade rara.', ['titulo' => 'Contrato visível']);

        $this->fakeChamadaDeFerramenta('buscar_em_documentos', 'Encontrei 1 contrato.', ['termos' => 'melancialidade']);

        $conversaId = $this->postJson('/api/empresa/ia/conversas', [], $this->h($empresa))->json('conversa.id');
        $r = $this->postJson("/api/empresa/ia/conversas/{$conversaId}/mensagens", [
            'conteudo' => 'Quais contratos têm cláusula de melancialidade?',
        ], $this->h($empresa));

        $r->assertSuccessful();
        $this->assertSame(
            [['id' => $documento->id, 'titulo' => 'Contrato visível']],
            $r->json('mensagem_assistente.fontes_documentos')
        );
    }
}
