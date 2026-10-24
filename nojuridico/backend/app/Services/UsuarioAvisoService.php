<?php

namespace App\Services;

use App\Mail\UsuarioCriadoMail;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * O aviso de que alguem passou a ter acesso a empresa.
 *
 * Existe para que as TRES portas que criam usuario (admin criando a empresa,
 * admin criando o usuario, a propria empresa criando o seu) digam a mesma
 * coisa, para as mesmas pessoas, por uma linha so. Antes cada uma repetia o
 * `Mail::to(...)->send(new UsuarioCriadoMail(...))` e nenhuma tocava no sino.
 *
 * QUEM RECEBE O SINO: quem administra usuarios na empresa -- e NAO o recem
 * criado. O e-mail dele carrega a senha em claro: e a entrega de credencial de
 * um usuario que ainda esta deslogado, o mesmo tipo de transacional de
 * autenticacao (recuperacao de senha, confirmacao de e-mail) que deliberadamente
 * nao ganha sino. Para a equipe, ao contrario, "fulano agora tem acesso" e um
 * fato sobre o acesso aos dados da empresa que hoje nao aparece em lugar nenhum
 * da plataforma.
 */
class UsuarioAvisoService
{
    /** O tipo que o sino e o digest usam para reconhecer este aviso. */
    public const TIPO = 'usuario_criado';

    /**
     * Manda as boas-vindas (com a senha) e avisa a equipe no sino, um aviso por
     * vinculo criado.
     *
     * `$vinculos` null significa "descubra": os vinculos que o usuario tem
     * agora. Empresa nenhuma (usuario de admin sem vinculo) ainda manda o
     * e-mail -- ele e o que entrega a senha.
     *
     * @param  iterable<int, UserEmpresa>|null  $vinculos
     */
    public static function avisarCriacao(
        User $novo,
        string $senhaEmClaro,
        ?string $nomeEmpresa = null,
        ?iterable $vinculos = null,
    ): void {
        try {
            $lista = $vinculos === null
                ? UserEmpresa::where('user_id', $novo->id)->get()
                : collect($vinculos);

            $email = [[
                'email' => $novo->email,
                'mailable' => new UsuarioCriadoMail(
                    $novo->name,
                    $novo->email,
                    $senhaEmClaro,
                    $nomeEmpresa,
                ),
            ]];

            if (collect($lista)->isEmpty()) {
                AvisoService::despachar(
                    tipo: self::TIPO,
                    titulo: "Novo usuário: {$novo->name}",
                    mensagem: "{$novo->name} ({$novo->email}) foi cadastrado.",
                    email: $email,
                );

                return;
            }

            foreach ($lista as $vinculo) {
                AvisoService::despachar(
                    tipo: self::TIPO,
                    titulo: "Novo usuário: {$novo->name}",
                    mensagem: "{$novo->name} ({$novo->email}) passou a ter acesso à empresa.",
                    empresaId: (int) $vinculo->empresa_id,
                    vinculo: ['user_empresa_id' => $vinculo->id],
                    sino: self::administradoresDeUsuarios((int) $vinculo->empresa_id, $novo),
                    // A senha sai UMA vez, no primeiro vinculo: o e-mail e do
                    // usuario, nao da empresa.
                    email: $email,
                );

                $email = [];
            }
        } catch (Throwable $e) {
            // Criar o usuario e o que foi pedido; falhar o aviso nao pode
            // desfazer isso.
            Log::warning('Usuario criado: falha ao avisar', [
                'user_id' => $novo->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Quem administra usuarios na empresa, menos o proprio recem-criado (que
     * pode ser owner e, portanto, entrar na lista por cima da habilidade).
     *
     * @return Collection<int, User>
     */
    private static function administradoresDeUsuarios(int $empresaId, User $novo): Collection
    {
        return AvisoService::equipeQuePode($empresaId, 'usuarios.visualizar')
            ->reject(fn (User $user) => (int) $user->id === (int) $novo->id)
            ->values();
    }
}
