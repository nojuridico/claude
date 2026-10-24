<?php

namespace Tests\Feature\Avisos;

use App\Mail\ExclusaoContaAvisoOwnerMail;
use App\Mail\ExclusaoContaCodigoMail;
use App\Mail\ObrigacaoCadastradaMail;
use App\Mail\ParteCadastradaMail;
use App\Mail\UsuarioCriadoMail;
use App\Models\ConfiguracaoSaas;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\Obrigacao;
use App\Models\Parte;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\ExclusaoContaService;
use App\Services\ObrigacaoEmailService;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * O chamado do cliente (NOJUR-11): "alguns avisos vao para o e-mail mas nao
 * informam na plataforma".
 *
 * Eram dois canais que nunca se falaram. A tabela `notificacoes` (o sino)
 * alimenta o digest diario e sempre funcionou; os e-mails IMEDIATOS foram
 * escritos direto no controller com `Mail::to(...)`, sem passar pela tabela.
 *
 * Estes testes fixam as tres coisas que decidem a correcao, para os quatro
 * casos de negocio: o aviso chega ao sino, chega a quem deve (e so a ele), e o
 * clique leva ao registro -- sem que o e-mail deixe de sair. Nao e
 * substituicao, e soma.
 */
class AvisoNoSinoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        PastaAcessoService::limparCache();

        ConfiguracaoSaas::getConfig()->forceFill([
            'nome_sistema' => 'NoJurídico',
            'mail_host' => 'smtp.teste.invalid',
            'mail_port' => 587,
            'mail_from_address' => 'nao-responda@teste.invalid',
            'mail_from_name' => 'NoJurídico',
        ])->save();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Escritório Aviso',
            'cnpj' => '71.000.000/0001-00',
            'email' => 'contato@escritorio.test',
            'ativo' => true,
        ]);

        // Sem assinatura ativa o cadastro de usuario e recusado antes de
        // chegar ao aviso. `modulos` vazio libera todas as habilidades.
        $plano = Plano::create([
            'nome' => 'Completo', 'valor' => 100, 'duracao' => 30, 'modulos' => [],
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Usuario da empresa com as habilidades pedidas. `notificacoes_ativas`
     * false e o usuario que desligou os avisos no proprio perfil.
     *
     * @param  array<int, string>  $habilidades
     */
    private function usuario(array $habilidades, bool $notificacoesAtivas = true, bool $owner = false): User
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'Grupo ' . uniqid(),
            'empresa_id' => $this->empresa->id,
            'ativo' => true,
        ]);

        foreach ($habilidades as $nome) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
        }

        $user = User::factory()->create([
            'tipo' => 'empresa',
            'email_verified_at' => now(),
            'password' => 'senha-certa-123',
        ]);

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupo->id,
            'ativo' => true,
            'notificacoes_ativas' => $notificacoesAtivas,
        ]);

        return $user;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Notificacao> */
    private function avisosDe(User $user, string $tipo)
    {
        return Notificacao::where('user_id', $user->id)->where('tipo', $tipo)->get();
    }

    // ------------------------------------------------ 1. parte cadastrada

    private function parteComToken(): Parte
    {
        $parte = Parte::forceCreate([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pf',
            'nome_fantasia' => 'Fulano de Tal',
        ]);
        $parte->gerarToken(48);
        $parte->save();

        return $parte;
    }

    public function test_parte_cadastrada_avisa_quem_cuida_de_partes_no_sino_e_mantem_o_email(): void
    {
        $cuida = $this->usuario(['partes.cadastrar', 'notificacoes.receber']);
        $alheio = $this->usuario(['arquivos.visualizar', 'notificacoes.receber']);
        $parte = $this->parteComToken();

        $this->postJson("/api/cadastro-parte/{$parte->token_cadastro}", [
            'tipo' => 'pf',
            'nome_fantasia' => 'Fulano de Tal',
            'email' => 'fulano@exemplo.test',
        ])->assertOk();

        $avisos = $this->avisosDe($cuida, 'parte_cadastrada');
        $this->assertCount(1, $avisos, 'quem cuida de partes precisa ver o cadastro no sino');
        $this->assertSame($parte->id, $avisos->first()->parte_id);
        $this->assertSame("/partes/{$parte->id}", $avisos->first()->deep_link);

        $this->assertCount(0, $this->avisosDe($alheio, 'parte_cadastrada'));

        // O e-mail continua saindo para o endereco institucional, como antes.
        Mail::assertSent(ParteCadastradaMail::class, fn ($mail) => $mail->hasTo('contato@escritorio.test'));
    }

    public function test_parte_cadastrada_nao_avisa_quem_desligou_as_notificacoes(): void
    {
        $mudo = $this->usuario(['partes.cadastrar', 'notificacoes.receber'], notificacoesAtivas: false);
        $semHabilidadeDeReceber = $this->usuario(['partes.cadastrar']);
        $parte = $this->parteComToken();

        $this->postJson("/api/cadastro-parte/{$parte->token_cadastro}", [
            'tipo' => 'pf',
            'nome_fantasia' => 'Fulano de Tal',
        ])->assertOk();

        $this->assertCount(0, $this->avisosDe($mudo, 'parte_cadastrada'));
        $this->assertCount(0, $this->avisosDe($semHabilidadeDeReceber, 'parte_cadastrada'));
    }

    // --------------------------------------------- 2. obrigacao cadastrada

    private function obrigacao(): Obrigacao
    {
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato de Prestação',
            'status' => 'rascunho',
        ]);

        return Obrigacao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'documento_id' => $documento->id,
            'descricao' => 'Entregar relatório trimestral',
            'data_validade' => now()->addDays(30)->toDateString(),
            'alerta_dias' => [],
        ]);
    }

    public function test_obrigacao_cadastrada_avisa_no_sino_quem_recebe_o_email(): void
    {
        $interessado = $this->usuario(['obrigacoes.receber_aviso', 'arquivos.visualizar', 'notificacoes.receber']);
        $alheio = $this->usuario(['arquivos.visualizar', 'notificacoes.receber']);
        $obrigacao = $this->obrigacao();

        ObrigacaoEmailService::enviarCadastroDocumento($obrigacao);

        $avisos = $this->avisosDe($interessado, 'obrigacao_cadastrada');
        $this->assertCount(1, $avisos);
        $this->assertSame($obrigacao->id, $avisos->first()->obrigacao_id);
        $this->assertSame(
            "/arquivos?documento={$obrigacao->documento_id}",
            $avisos->first()->deep_link
        );

        $this->assertCount(0, $this->avisosDe($alheio, 'obrigacao_cadastrada'));
        Mail::assertSent(ObrigacaoCadastradaMail::class);
    }

    public function test_obrigacao_cadastrada_respeita_quem_desligou_o_sino_mas_ainda_manda_o_email(): void
    {
        $mudo = $this->usuario(
            ['obrigacoes.receber_aviso', 'arquivos.visualizar', 'notificacoes.receber'],
            notificacoesAtivas: false
        );

        ObrigacaoEmailService::enviarCadastroDocumento($this->obrigacao());

        $this->assertCount(0, $this->avisosDe($mudo, 'obrigacao_cadastrada'));
        Mail::assertSent(ObrigacaoCadastradaMail::class, fn ($mail) => $mail->hasTo($mudo->email));
    }

    // ------------------------------------------------- 3. usuario criado

    public function test_usuario_criado_avisa_quem_administra_usuarios_e_nao_o_recem_criado(): void
    {
        $dona = $this->usuario([], owner: true);
        Sanctum::actingAs($dona);

        $this->postJson('/api/empresa/usuarios', [
            'name' => 'Novo Estagiário',
            'email' => 'estagiario@escritorio.test',
            'password' => 'senha-forte-123',
            'empresa_id' => $this->empresa->id,
        ])->assertStatus(201);

        $novo = User::where('email', 'estagiario@escritorio.test')->firstOrFail();
        $vinculo = UserEmpresa::where('user_id', $novo->id)->firstOrFail();

        $avisos = $this->avisosDe($dona, 'usuario_criado');
        $this->assertCount(1, $avisos, 'o responsável precisa ver na plataforma que alguém ganhou acesso');
        $this->assertSame($vinculo->id, $avisos->first()->user_empresa_id);
        $this->assertSame("/usuarios/{$vinculo->id}", $avisos->first()->deep_link);

        // O recem-criado nao e avisado no sino: o e-mail dele e a entrega da
        // senha, um transacional de autenticacao, e ele esta deslogado.
        $this->assertCount(0, $this->avisosDe($novo, 'usuario_criado'));
        Mail::assertSent(UsuarioCriadoMail::class, fn ($mail) => $mail->hasTo('estagiario@escritorio.test'));
    }

    // -------------------------------------------- 4. exclusao de conta

    public function test_exclusao_de_conta_avisa_o_responsavel_no_sino(): void
    {
        $dona = $this->usuario([], owner: true);
        $quemSai = $this->usuario(['arquivos.visualizar']);
        $vinculo = UserEmpresa::where('user_id', $quemSai->id)->firstOrFail();

        $this->assertTrue(ExclusaoContaService::solicitar($quemSai));

        $codigo = null;
        Mail::assertSent(ExclusaoContaCodigoMail::class, function ($mail) use (&$codigo) {
            $codigo = $mail->codigo;

            return true;
        });

        $resultado = ExclusaoContaService::confirmar($quemSai->fresh(), (string) $codigo);
        $this->assertTrue($resultado['ok'], 'a exclusão precisa concluir para o aviso existir');

        $avisos = $this->avisosDe($dona, 'conta_excluida');
        $this->assertCount(1, $avisos);
        $this->assertSame($vinculo->id, $avisos->first()->user_empresa_id);
        $this->assertSame("/usuarios/{$vinculo->id}", $avisos->first()->deep_link);

        Mail::assertSent(ExclusaoContaAvisoOwnerMail::class, fn ($mail) => $mail->hasTo($dona->email));
    }
}
