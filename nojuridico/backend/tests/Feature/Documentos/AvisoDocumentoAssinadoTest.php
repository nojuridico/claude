<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Aviso no sino quando um documento termina de ser assinado (Ajustes 09/26,
 * slide 1). Disparado na transicao de status -- qualquer caminho que marque
 * `assinado` gera o aviso, uma vez so.
 */
class AvisoDocumentoAssinadoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $dono;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate(['razao_social' => 'Empresa Aviso Assinatura', 'cnpj' => '82.333.444/0001-55', 'email' => 'aviso-assinado@exemplo.test']);
        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate(['user_id' => $this->dono->id, 'empresa_id' => $this->empresa->id, 'is_owner' => true, 'ativo' => true]);
    }

    private function colaborador(): User
    {
        $grupo = Grupo::forceCreate(['nome' => 'Equipe ' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true]);
        foreach (['arquivos.visualizar', 'notificacoes.receber'] as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }
        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate(['user_id' => $u->id, 'empresa_id' => $this->empresa->id, 'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true]);

        return $u;
    }

    private function documento(?int $pastaId = null): Documento
    {
        return Documento::forceCreate([
            'empresa_id' => $this->empresa->id, 'titulo' => 'Contrato de Locação', 'status' => Documento::STATUS_ENVIADO_ASSINATURA,
            'pasta_id' => $pastaId, 'versao' => 1,
        ]);
    }

    public function test_avisa_no_sino_uma_vez_quando_vira_assinado(): void
    {
        $colaborador = $this->colaborador();
        $doc = $this->documento();

        $doc->update(['status' => Documento::STATUS_ASSINADO]);
        $doc->update(['titulo' => 'Contrato de Locação - assinado']);

        $avisos = Notificacao::where('documento_id', $doc->id)->get();
        $this->assertEqualsCanonicalizing([$this->dono->id, $colaborador->id], $avisos->pluck('user_id')->all());
        $this->assertSame('documento_assinado', $avisos->first()->tipo);
        $this->assertSame("/arquivos?documento={$doc->id}", $avisos->first()->deep_link);
    }

    public function test_quem_nao_ve_a_pasta_sigilosa_nao_recebe(): void
    {
        $colaborador = $this->colaborador();
        $sigilosa = Pasta::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Sigilosos', 'sigilosa' => true]);
        PastaAcesso::forceCreate(['pasta_id' => $sigilosa->id, 'user_id' => $this->dono->id]);
        PastaAcessoService::limparCache();

        $doc = $this->documento($sigilosa->id);
        $doc->update(['status' => Documento::STATUS_ASSINADO]);

        $this->assertSame([$this->dono->id], Notificacao::where('documento_id', $doc->id)->pluck('user_id')->all());
        $this->assertFalse(Notificacao::where('documento_id', $doc->id)->where('user_id', $colaborador->id)->exists());
    }
}
