<?php

namespace App\Services;

use App\Models\Notificacao;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * O ponto unico por onde um aviso de negocio sai para os DOIS canais: a linha
 * em `notificacoes` (o sino, que tambem alimenta o digest diario) e o e-mail
 * imediato.
 *
 * O defeito que este servico corrige: os dois canais nunca se falaram. O sino
 * sempre existiu e funciona; os e-mails imediatos foram escritos direto no
 * controller com `Mail::to(...)->send(...)`, sem passar pela tabela. O cliente
 * descreveu exatamente isso -- "alguns avisos vao para o e-mail mas nao
 * informam na plataforma".
 *
 * Por que UM ponto e nao `Mail::to(...)` + `Notificacao::create(...)` repetidos:
 * o crivo de quem recebe aviso (vinculo ativo, `notificacoes_ativas`,
 * `notificacoes.receber`, conta nao anonimizada) e uma regra so, e ela tem que
 * valer igual para o quinto caso que aparecer daqui a tres meses. Replicada em
 * quatro lugares, ela envelheceria diferente em quatro lugares.
 *
 * ORDEM IMPORTA: o sino e gravado ANTES do e-mail. SMTP mal configurado deixava
 * de gravar o aviso tambem, porque o `return` da checagem de e-mail ficava
 * antes de tudo. O sino nao depende de SMTP e nao deve morrer com ele.
 *
 * O aviso e sempre efeito colateral: nada daqui sobe para o chamador. Falhar o
 * cadastro da parte porque o aviso nao pode ser gravado seria trocar um
 * problema por um pior.
 */
class AvisoService
{
    /**
     * Grava o aviso no sino para cada destinatario que passa no crivo e manda
     * os e-mails da lista. Devolve quantos e-mails de fato sairam -- o unico
     * numero que algum chamador precisa (a resposta do cadastro externo diz ao
     * visitante se o escritorio foi avisado por e-mail).
     *
     * `$sino` e `$email` sao listas SEPARADAS de proposito: elas de fato
     * divergem. O e-mail de parte cadastrada vai para o endereco institucional
     * da empresa, que nao e usuario nenhum; o de obrigacao pode ir para um
     * endereco digitado a mao no cadastro; o de boas-vindas vai para quem
     * acabou de ser criado. O sino e sempre por usuario. Forcar as duas a
     * serem a mesma lista quebraria um dos dois canais.
     *
     * @param  array<string, int|null>  $vinculo  Colunas de dominio da notificacao
     *                                            (`parte_id`, `obrigacao_id`,
     *                                            `user_empresa_id`...), que sao o
     *                                            que `getDeepLinkAttribute` usa
     *                                            para resolver o destino do clique.
     * @param  iterable<int, User>  $sino  Candidatos; o crivo e aplicado aqui dentro.
     * @param  iterable<int, array{email: string, mailable: Mailable}>  $email
     */
    public static function despachar(
        string $tipo,
        string $titulo,
        string $mensagem,
        ?int $empresaId = null,
        array $vinculo = [],
        iterable $sino = [],
        iterable $email = [],
        bool $admin = false,
    ): int {
        self::gravarNoSino($tipo, $titulo, $mensagem, $empresaId, $vinculo, $sino, $admin);

        return self::enviarEmails($tipo, $email);
    }

    /**
     * O mesmo crivo do digest diario: vinculo ativo, avisos ligados no perfil,
     * `notificacoes.receber` (owner passa direto) e conta nao anonimizada.
     *
     * Era copia byte a byte em `NotificacaoExtrajudicialAvisoService` e em
     * `Societario\ObrigacaoAvisoService`; agora os dois chamam esta.
     */
    public static function recebeAvisos(User $usuario, int $empresaId): bool
    {
        if ($usuario->anonimizado_em !== null) {
            return false;
        }

        $vinculo = PermissaoService::vinculoAtivo($usuario, $empresaId);

        if (! $vinculo) {
            return false;
        }

        if (! ($vinculo->notificacoes_ativas ?? true)) {
            return false;
        }

        if ($vinculo->is_owner) {
            return true;
        }

        return PermissaoService::temHabilidade($usuario, $empresaId, 'notificacoes.receber');
    }

    /**
     * Usuarios com vinculo ativo na empresa que tem ALGUMA das habilidades
     * pedidas -- a pergunta "quem cuida disto aqui?", que e quase sempre a
     * resposta para "quem precisa saber disto?".
     *
     * `PermissaoService::pode()` resolve o owner (e o modulo do plano) por cima
     * da habilidade: por isso "editores + gestores + owners" e uma consulta so,
     * e nao tres listas costuradas.
     *
     * Conta anonimizada (LGPD) e conta desativada ficam de fora: nenhuma das
     * duas representa alguem a quem cobrar uma providencia.
     *
     * A lista sai SEM o crivo de `recebeAvisos` -- ela tambem alimenta os
     * seletores de responsavel das telas, que nao tem nada com preferencia de
     * notificacao. Quem despacha aviso passa por `despachar`, que filtra.
     *
     * @return Collection<int, User>
     */
    public static function equipeQuePode(int $empresaId, string ...$habilidades): Collection
    {
        $ids = UserEmpresa::where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->where('ativo', true)->orWhereNull('ativo'))
            ->pluck('user_id');

        if ($ids->isEmpty() || $habilidades === []) {
            return collect();
        }

        return User::whereIn('id', $ids)
            ->naoAnonimizados()
            ->where(fn ($q) => $q->where('ativo', true)->orWhereNull('ativo'))
            ->orderBy('id')
            ->get()
            ->filter(function (User $user) use ($empresaId, $habilidades) {
                foreach ($habilidades as $habilidade) {
                    if (PermissaoService::pode($user, $empresaId, $habilidade)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    // ------------------------------------------------------------- internos

    /**
     * @param  array<string, int|null>  $vinculo
     * @param  iterable<int, User>  $sino
     */
    private static function gravarNoSino(
        string $tipo,
        string $titulo,
        string $mensagem,
        ?int $empresaId,
        array $vinculo,
        iterable $sino,
        bool $admin,
    ): void {
        $destinatarios = collect($sino)
            ->filter(fn ($u) => $u instanceof User)
            ->filter(fn (User $u) => $empresaId === null || self::recebeAvisos($u, $empresaId))
            ->unique('id')
            ->values();

        foreach ($destinatarios as $usuario) {
            try {
                Notificacao::create(array_merge($vinculo, [
                    'empresa_id' => $empresaId,
                    'user_id' => $usuario->id,
                    'admin' => $admin,
                    'tipo' => $tipo,
                    'titulo' => mb_substr($titulo, 0, 255),
                    'mensagem' => $mensagem,
                    'lida' => false,
                ]));
            } catch (Throwable $e) {
                // Item a item, como os avisos de obrigacao e de notificacao
                // extrajudicial: quem vem depois na fila nao paga pelo erro de
                // quem veio antes.
                self::registrarFalha('gravar o aviso no sino', $tipo, $empresaId, (int) $usuario->id, $e);
            }
        }
    }

    /**
     * @param  iterable<int, array{email: string, mailable: Mailable}>  $email
     */
    private static function enviarEmails(string $tipo, iterable $email): int
    {
        $lista = collect($email)->filter(
            fn ($d) => is_array($d)
                && ! empty($d['email'])
                && ($d['mailable'] ?? null) instanceof Mailable
        )->unique(fn (array $d) => mb_strtolower((string) $d['email']))->values();

        if ($lista->isEmpty()) {
            return 0;
        }

        try {
            if (! MailConfigService::configurar()) {
                Log::warning('Aviso: SMTP nao configurado, so o sino foi gravado', ['tipo' => $tipo]);

                return 0;
            }
        } catch (Throwable $e) {
            self::registrarFalha('configurar o e-mail do aviso', $tipo, null, null, $e);

            return 0;
        }

        $enviados = 0;

        foreach ($lista as $destino) {
            try {
                Mail::to($destino['email'])->send($destino['mailable']);
                $enviados++;
            } catch (Throwable $e) {
                // Sem o endereco no log: ele e dado pessoal e o `tipo` ja
                // localiza o caso.
                self::registrarFalha('enviar o e-mail do aviso', $tipo, null, null, $e);
            }
        }

        return $enviados;
    }

    private static function registrarFalha(
        string $acao,
        string $tipo,
        ?int $empresaId,
        ?int $userId,
        Throwable $e,
    ): void {
        Log::error("Aviso: falha ao {$acao}", [
            'tipo' => $tipo,
            'empresa_id' => $empresaId,
            'user_id' => $userId,
            'excecao' => $e::class,
            'erro' => $e->getMessage(),
        ]);
    }
}
