<?php

namespace Tests\Feature\Permissoes;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Rede de seguranca do catalogo.
 *
 * O defeito que estes testes impedem de voltar: o codigo checava
 * `partes.criar` enquanto o banco so tinha `partes.cadastrar`, entao a
 * permissao nunca podia ser concedida e a acao ficava negada para sempre a
 * quem nao fosse owner — com a tela de grupos mostrando a caixa marcada.
 */
class CatalogoPermissoesTest extends TestCase
{
    use RefreshDatabase;

    /** Todas as permissoes do catalogo, no formato modulo.acao. */
    private function catalogo(): array
    {
        $todas = [];
        foreach (config('permissoes.modulos') as $modulo => $dados) {
            foreach ($dados['acoes'] as $acao) {
                $todas[] = "{$modulo}.{$acao}";
            }
        }

        return $todas;
    }

    /** Strings passadas a pode()/temHabilidade()/temAlgumaHabilidade() no codigo. */
    private function checadasNoCodigo(): array
    {
        $encontradas = [];
        $padrao = '/(?:pode|temHabilidade|temAlgumaHabilidade|temTodasHabilidades|verificarPermissao|negarSemPermissao)\s*\((?:[^;()]|\([^()]*\))*?\'([a-z_]+\.[a-z_]+)\'/';

        foreach ([app_path()] as $raiz) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz));
            foreach ($it as $arquivo) {
                if ($arquivo->getExtension() !== 'php') {
                    continue;
                }
                if (preg_match_all($padrao, file_get_contents($arquivo->getPathname()), $m)) {
                    foreach ($m[1] as $hab) {
                        $encontradas[$hab] = true;
                    }
                }
            }
        }

        return array_keys($encontradas);
    }

    public function test_toda_habilidade_checada_no_codigo_existe_no_catalogo(): void
    {
        $fora = array_values(array_diff($this->checadasNoCodigo(), $this->catalogo()));

        $this->assertSame([], $fora, 'Habilidades checadas no código que não existem em config/permissoes.php');
    }

    public function test_a_migration_deixa_o_banco_igual_ao_catalogo(): void
    {
        $noBanco = DB::table('habilidades')->pluck('nome')->all();
        $faltando = array_values(array_diff($this->catalogo(), $noBanco));

        $this->assertSame([], $faltando, 'Permissões do catálogo ausentes na tabela habilidades');
    }

    public function test_a_lista_de_decorativas_nao_cresce_sem_intencao(): void
    {
        // Permissao que existe no catalogo mas nao e checada em lugar nenhum e
        // caixa de selecao sem efeito. As conhecidas estao declaradas em
        // `ainda_nao_aplicadas` e a Fase 4 vai liga-las; o que este teste
        // impede e alguem acrescentar UMA NOVA sem perceber.
        $decorativas = array_values(array_diff($this->catalogo(), $this->checadasNoCodigo()));
        $conhecidas = config('permissoes.ainda_nao_aplicadas');

        sort($decorativas);
        $novas = array_values(array_diff($decorativas, $conhecidas));

        $this->assertSame([], $novas, 'Permissões decorativas novas — ligue no controller ou declare em ainda_nao_aplicadas');
    }

    public function test_nenhuma_decorativa_declarada_ja_foi_ligada_sem_limpar_a_lista(): void
    {
        // O inverso: quando a Fase 4 ligar uma permissao, ela precisa sair da
        // lista — senao a lista para de refletir a divida real.
        $checadas = $this->checadasNoCodigo();
        $jaLigadas = array_values(array_intersect(config('permissoes.ainda_nao_aplicadas'), $checadas));

        $this->assertSame([], $jaLigadas, 'Já são checadas: remova de ainda_nao_aplicadas');
    }
}
