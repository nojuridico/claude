<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Assinatura;
use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\NotificacaoExtrajudicial;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L2 -- permissoes do modulo de notificacao extrajudicial.
 *
 * O defeito que estes testes eliminam: o controller inteiro nao checava
 * habilidade nenhuma. Quem tivesse vinculo ativo na empresa -- estagiario,
 * financeiro, qualquer grupo -- registrava cumprimento, reenviava e encerrava
 * notificacao alheia. O unico portao era o modulo `greensign` do plano, que e
 * da empresa toda, nao do usuario.
 *
 * A matriz abaixo e por ROTA: para cada uma, o usuario que tem TODAS as outras
 * habilidades do modulo menos a exigida leva 403. E o teste que pega a rota
 * esquecida e a rota gateada com a habilidade errada.
 */
class PermissoesTest extends TestCase
{
    use RefreshDatabase;

    private const VISUALIZAR = 'notificacoes_extrajudiciais.visualizar';

    private const EDITAR = 'notificacoes_extrajudiciais.editar';

    private const GERENCIAR = 'notificacoes_extrajudiciais.gerenciar';

    /** Todas as habilidades que as rotas deste modulo podem exigir. */
    private const TODAS = [self::VISUALIZAR, self::EDITAR, self::GERENCIAR, 'arquivos.visualizar'];

    private int $seq = 0;

    /**
     * Empresa nova com documento, envio AR e notificacao, mais um usuario
     * ligado a ela. `$habilidades` vazio + `$owner` true = dono da empresa.
     *
     * `$modulosPlano` null significa empresa sem assinatura: `getModulosPlano`
     * devolve [] e a checagem de plano libera por retrocompatibilidade. Passar
     * uma lista cria plano ativo com exatamente esses modulos.
     *
     * @return array{empresa: Empresa, documento: Documento, envio: DocumentoArDigitalEnvio, notificacao: NotificacaoExtrajudicial}
     */
    private function cenario(array $habilidades, ?array $modulosPlano = null, bool $owner = false): array
    {
        $this->seq++;

        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Notificacoes {$this->seq}",
            'cnpj' => sprintf('%02d.777.777/0001-90', $this->seq),
            'email' => "notif{$this->seq}@exemplo.test",
            'ativo' => true,
        ]);

        if ($modulosPlano !== null) {
            $plano = Plano::create([
                'nome' => "Plano {$this->seq}",
                'valor' => 100,
                'duracao' => 12,
                'modulos' => $modulosPlano,
                'ativo' => true,
            ]);

            Assinatura::create([
                'plano_id' => $plano->id,
                'empresa_id' => $empresa->id,
                'data_inicio' => now()->subMonth(),
                'data_fim' => now()->addMonth(),
                'ativo' => true,
                'valor_plano' => 100,
            ]);
        }

        $grupoId = null;
        if (!$owner) {
            $grupo = Grupo::forceCreate([
                'nome' => "Grupo {$this->seq}",
                'empresa_id' => $empresa->id,
                'ativo' => true,
            ]);

            foreach ($habilidades as $nome) {
                $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
            }

            $grupoId = $grupo->id;
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupoId,
            'ativo' => true,
        ]);

        Sanctum::actingAs($user);

        $documento = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Notificacao extrajudicial',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$empresa->id}/notificacao.pdf",
        ]);

        $envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $documento->id,
            'empresa_id' => $empresa->id,
            'identificador_cliente' => "envio-perm-{$this->seq}",
            'assunto' => 'Notificacao extrajudicial',
            'corpo' => 'Segue notificacao.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [[
                'nome' => 'Fulano de Tal',
                'email' => 'destinatario@exemplo.test',
                'status' => 'enviado',
            ]],
        ]);

        $notificacao = NotificacaoExtrajudicial::create([
            'empresa_id' => $empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => 'destinatario@exemplo.test',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $user->id,
        ]);

        return compact('empresa', 'documento', 'envio', 'notificacao');
    }

    /**
     * A matriz: rota => [verbo, url, habilidade exigida, payload].
     *
     * Toda rota do NotificacaoExtrajudicialController esta aqui, mais o
     * `baixarLaudo` do GreenSignController -- que ficava sem checagem enquanto
     * os vizinhos do mesmo arquivo exigiam `arquivos.visualizar`.
     */
    private function rotas(array $c): array
    {
        $base = '/api/empresa/notificacoes-extrajudiciais';
        $id = $c['notificacao']->id;

        return [
            'index' => ['getJson', $base, self::VISUALIZAR, []],
            'dashboard' => ['getJson', "{$base}/dashboard", self::VISUALIZAR, []],
            'show' => ['getJson', "{$base}/{$id}", self::VISUALIZAR, []],
            // O seletor de responsavel e leitura da tela: mesma habilidade do
            // resto da leitura do modulo, e nao a do modulo de usuarios.
            'responsaveis' => ['getJson', "{$base}/responsaveis", self::VISUALIZAR, []],
            // Exportacao e download em lote (L7) sao LEITURA da lista: mesma
            // habilidade do index. `formato=json` mantem o portao medido aqui
            // sem pagar a renderizacao do PDF em toda a matriz.
            'exportar' => ['getJson', "{$base}/exportar-pdf?formato=json", self::VISUALIZAR, []],
            'download_lote' => ['postJson', "{$base}/download-lote", self::VISUALIZAR, ['ids' => [$id]]],
            'retorno' => ['postJson', "{$base}/{$id}/retorno", self::EDITAR, ['status_retorno' => 'recebido']],
            'cumprimento' => ['postJson', "{$base}/{$id}/cumprimento", self::EDITAR, ['status_cumprimento' => 'parcial']],
            'store' => [
                'postJson',
                "/api/empresa/documentos/{$c['documento']->id}/notificacoes-extrajudiciais",
                self::GERENCIAR,
                ['destinatarios' => [['nome' => 'Fulano', 'email' => 'destinatario@exemplo.test']]],
            ],
            'reenviar' => ['postJson', "{$base}/{$id}/reenviar", self::GERENCIAR, []],
            'encerrar' => ['postJson', "{$base}/{$id}/encerrar", self::GERENCIAR, []],
            'responsavel' => ['putJson', "{$base}/{$id}/responsavel", self::GERENCIAR, ['responsavel_id' => null]],
            // Anexos (L4): o id 1 nao existe de proposito -- a checagem de
            // permissao vem ANTES da busca, entao quem nao tem a habilidade
            // leva 403 e quem tem chega ao 404/422. O que se mede aqui e o
            // portao, nao o recurso.
            'anexar' => ['postJson', "{$base}/{$id}/anexos", self::EDITAR, []],
            'baixar_anexo' => ['getJson', "{$base}/{$id}/anexos/1/download", self::VISUALIZAR, []],
            'remover_anexo' => ['deleteJson', "{$base}/{$id}/anexos/1", self::EDITAR, []],
            'laudo' => [
                'postJson',
                "/api/empresa/greensign/documentos/{$c['documento']->id}/ar-digital/{$c['envio']->id}/laudo",
                'arquivos.visualizar',
                ['email' => 'destinatario@exemplo.test'],
            ],
        ];
    }

    private function chamar(array $rota, Empresa $empresa)
    {
        [$verbo, $url, , $payload] = $rota;
        $cabecalhos = ['X-Empresa-Id' => (string) $empresa->id];

        return match ($verbo) {
            'getJson' => $this->getJson($url, $cabecalhos),
            'deleteJson' => $this->deleteJson($url, $payload, $cabecalhos),
            'putJson' => $this->putJson($url, $payload, $cabecalhos),
            default => $this->postJson($url, $payload, $cabecalhos),
        };
    }

    public function test_cada_rota_nega_quem_nao_tem_a_habilidade_dela(): void
    {
        // Um cenario por rota: o usuario recebe TODAS as habilidades do modulo
        // menos a exigida por aquela rota. Assim `.visualizar` nao serve de
        // atalho para `.editar` nem `.editar` para `.gerenciar`.
        foreach ($this->rotas($this->cenario([])) as $nome => $modelo) {
            $exigida = $modelo[2];
            $c = $this->cenario(array_values(array_diff(self::TODAS, [$exigida])));
            $rota = $this->rotas($c)[$nome];

            $this->chamar($rota, $c['empresa'])
                ->assertStatus(403)
                ->assertJsonPath('codigo', 'sem_permissao')
                ->assertJsonPath('habilidade', $exigida);
        }
    }

    public function test_com_a_habilidade_a_rota_deixa_de_ser_403(): void
    {
        // Nao interessa o codigo de sucesso (varias rotas param depois no
        // GreenSign nao configurado, que e 400): interessa que a permissao
        // deixou de ser o obstaculo.
        $c = $this->cenario(self::TODAS);

        foreach ($this->rotas($c) as $nome => $rota) {
            $resposta = $this->chamar($rota, $c['empresa']);

            $this->assertNotSame(403, $resposta->getStatusCode(), "Rota {$nome} negou quem tem a habilidade");
        }
    }

    public function test_owner_passa_em_todas_as_rotas(): void
    {
        $c = $this->cenario([], null, true);

        foreach ($this->rotas($c) as $nome => $rota) {
            $resposta = $this->chamar($rota, $c['empresa']);

            $this->assertNotSame(403, $resposta->getStatusCode(), "Rota {$nome} negou o owner");
        }
    }

    public function test_empresa_sem_o_modulo_greensign_no_plano_recebe_403(): void
    {
        // O plano lista `contratos` (que e o modulo de `arquivos.*`) mas nao
        // `greensign`: as habilidades do modulo existem no grupo e ainda assim
        // nao valem nada. Sem o mapeamento em MAPA_MODULO_PLANO esta negacao
        // aconteceria SEMPRE, inclusive para quem tem greensign no plano.
        $c = $this->cenario(self::TODAS, ['contratos']);

        foreach ($this->rotas($c) as $nome => $rota) {
            $this->chamar($rota, $c['empresa'])
                ->assertStatus(403, "Rota {$nome} liberou empresa sem o modulo greensign");
        }
    }

    public function test_owner_de_empresa_sem_o_modulo_tambem_recebe_403(): void
    {
        // O owner curto-circuita a checagem de habilidade (PermissaoService::pode)
        // e por isso NAO passa pela checagem de modulo embutida em
        // `temHabilidade`. Quem barra o dono de empresa sem `greensign` no plano
        // e apenas o `exigeModuloGreenSign` de cada rota -- que faltava em nove
        // dos metodos do controller, deixando o dono usar um modulo que a
        // empresa nao comprou.
        $c = $this->cenario([], ['contratos'], true);

        foreach ($this->rotas($c) as $nome => $rota) {
            $this->chamar($rota, $c['empresa'])
                ->assertStatus(403, "Rota {$nome} liberou o owner de empresa sem o modulo greensign");
        }
    }

    public function test_com_greensign_no_plano_as_habilidades_voltam_a_valer(): void
    {
        // O outro lado da armadilha: o prefixo precisa resolver para
        // `greensign` de verdade, senao a habilidade fica negada em silencio
        // mesmo para a empresa que pagou pelo modulo.
        $c = $this->cenario(self::TODAS, ['contratos', 'greensign']);

        foreach ($this->rotas($c) as $nome => $rota) {
            $resposta = $this->chamar($rota, $c['empresa']);

            $this->assertNotSame(403, $resposta->getStatusCode(), "Rota {$nome} negou empresa com greensign no plano");
        }
    }
}
