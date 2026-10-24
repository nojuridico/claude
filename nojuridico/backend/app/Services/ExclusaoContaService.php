<?php

namespace App\Services;

use App\Mail\ExclusaoContaAvisoOwnerMail;
use App\Mail\ExclusaoContaCodigoMail;
use App\Mail\ExclusaoContaConcluidaMail;
use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\ExclusaoConta;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Confirmação em duas etapas da exclusão de conta.
 *
 * Senha **e** código por e-mail: com só a sessão, quem sequestrasse o acesso de
 * alguém poderia apagar a conta. Exigindo o código, o atacante precisaria
 * também da caixa de e-mail. Conta criada por Google não tem senha — para ela,
 * o código sozinho é o segundo fator possível, e é o que vale.
 */
class ExclusaoContaService
{
    /** O tipo que o sino e o digest usam para reconhecer o aviso ao responsavel. */
    public const TIPO_CONTA_EXCLUIDA = 'conta_excluida';

    public const MINUTOS_EXPIRACAO = 15;
    public const MAX_TENTATIVAS = 5;

    /**
     * Registra o pedido e envia o código. Devolve false se o e-mail não saiu —
     * sem código entregue, não há como confirmar, e insistir seria enganoso.
     */
    public static function solicitar(User $user, ?string $ip = null): bool
    {
        $codigo = (string) random_int(100000, 999999);

        ExclusaoConta::where('user_id', $user->id)->whereNull('executado_em')->delete();

        $pedido = ExclusaoConta::create([
            'user_id' => $user->id,
            'solicitado_em' => now(),
            'ip_address' => $ip,
            'origem' => 'autoatendimento',
            'codigo' => Hash::make($codigo),
            'codigo_expira_em' => now()->addMinutes(self::MINUTOS_EXPIRACAO),
            'tentativas' => 0,
        ]);

        // Se o codigo nao sai, o pedido tambem nao fica: dizer "nao conseguimos
        // enviar" e deixar um codigo valido no banco descreveria errado o que
        // aconteceu, e o codigo pendente nao serve para ninguem mesmo.
        if (!MailConfigService::configurar()) {
            Log::warning('Exclusao de conta: SMTP nao configurado, codigo nao enviado', ['user_id' => $user->id]);
            $pedido->delete();

            return false;
        }

        try {
            Mail::to($user->email)->send(new ExclusaoContaCodigoMail(
                $user->name,
                $user->email,
                $codigo,
                self::MINUTOS_EXPIRACAO,
                self::nomeSistema(),
            ));

            return true;
        } catch (\Throwable $e) {
            Log::error('Exclusao de conta: falha ao enviar o codigo', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            $pedido->delete();

            return false;
        }
    }

    /**
     * Valida o código e executa a exclusão.
     *
     * @return array{ok: bool, erro?: string}
     */
    public static function confirmar(User $user, string $codigo, ?string $ip = null): array
    {
        $pedido = ExclusaoConta::where('user_id', $user->id)
            ->whereNull('executado_em')
            ->latest('id')
            ->first();

        if (!$pedido || $pedido->codigoExpirou()) {
            return ['ok' => false, 'erro' => 'Código expirado. Peça um novo para continuar.'];
        }

        if (!Hash::check($codigo, (string) $pedido->codigo)) {
            $pedido->increment('tentativas');

            if ($pedido->fresh()->tentativas >= self::MAX_TENTATIVAS) {
                // Queima o pedido em vez de deixar tentar ate acertar 6 digitos.
                $pedido->delete();

                return ['ok' => false, 'erro' => 'Código incorreto muitas vezes. Peça um novo para continuar.'];
            }

            return ['ok' => false, 'erro' => 'Código incorreto.'];
        }

        // A regra de bloqueio e reavaliada aqui: entre pedir e confirmar, alguem
        // pode ter entrado na empresa ou uma assinatura pode ter sido criada.
        if ($motivo = AnonimizacaoService::motivoDeBloqueio($user)) {
            return ['ok' => false, 'erro' => $motivo];
        }

        // Dados coletados antes: depois da anonimizacao nao existe mais nome nem
        // e-mail para escrever nos avisos.
        $nomeOriginal = $user->name;
        $emailOriginal = $user->email;
        $empresas = self::empresasDoUsuario($user);
        $owners = self::ownersAvisaveis($user, $empresas);
        $dataHora = now()->format('d/m/Y \à\s H:i');

        // O aviso ao titular sai antes: depois, o endereco nao existe mais.
        self::avisarTitular($nomeOriginal, $emailOriginal, $dataHora);

        $pedido->delete();
        AnonimizacaoService::anonimizar($user, $ip);

        self::avisarOwners($owners, $nomeOriginal, $dataHora);

        return ['ok' => true];
    }

    private static function avisarTitular(string $nome, string $email, string $dataHora): void
    {
        try {
            if (MailConfigService::configurar()) {
                Mail::to($email)->send(new ExclusaoContaConcluidaMail(
                    $nome, $email, $dataHora, self::nomeSistema()
                ));
            }
        } catch (\Throwable $e) {
            // A exclusao e o que o titular pediu; falhar o aviso nao pode impedi-la.
            Log::warning('Exclusao de conta: falha ao avisar o titular', ['error' => $e->getMessage()]);
        }
    }

    /**
     * O aviso ao responsavel — o caso mais classico de sino que existe: uma
     * acao de TERCEIRO sobre a equipe dele. Ate aqui saia so por e-mail.
     *
     * O deep link aponta para o VINCULO do usuario que saiu, que a anonimizacao
     * deixa de pe (apenas inativo): a tela de usuarios continua abrindo por ele,
     * e e exatamente ali que o responsavel confere o que mudou.
     *
     * @param  array<int, array{
     *     owner: User, nome: string, email: string, empresa: string,
     *     empresa_id: int, vinculo_id: int|null
     * }>  $owners
     */
    private static function avisarOwners(array $owners, string $nomeUsuario, string $dataHora): void
    {
        if ($owners === []) {
            return;
        }

        $url = rtrim((string) config('app.frontend_url', config('app.url')), '/');

        foreach ($owners as $owner) {
            AvisoService::despachar(
                tipo: self::TIPO_CONTA_EXCLUIDA,
                titulo: "Conta excluída: {$nomeUsuario}",
                mensagem: "{$nomeUsuario} excluiu a própria conta em {$dataHora} e não tem mais acesso "
                    . "à empresa {$owner['empresa']}.",
                empresaId: $owner['empresa_id'],
                vinculo: ['user_empresa_id' => $owner['vinculo_id']],
                sino: [$owner['owner']],
                email: [[
                    'email' => $owner['email'],
                    'mailable' => new ExclusaoContaAvisoOwnerMail(
                        $owner['nome'], $nomeUsuario, $owner['empresa'], $dataHora, $url, self::nomeSistema()
                    ),
                ]],
            );
        }
    }

    /** @return \Illuminate\Support\Collection<int, Empresa> */
    private static function empresasDoUsuario(User $user): \Illuminate\Support\Collection
    {
        $ids = UserEmpresa::where('user_id', $user->id)->where('ativo', true)->pluck('empresa_id');

        return Empresa::whereIn('id', $ids)->get();
    }

    /**
     * Responsáveis das empresas do usuário, menos ele próprio e menos contas já
     * anonimizadas — que não têm mais endereço para onde escrever.
     *
     * Carrega também os ids que o aviso no sino precisa: a empresa e o VÍNCULO
     * do usuário que está saindo, que é para onde o clique leva.
     *
     * @return array<int, array{
     *     owner: User, nome: string, email: string, empresa: string,
     *     empresa_id: int, vinculo_id: int|null
     * }>
     */
    private static function ownersAvisaveis(User $user, \Illuminate\Support\Collection $empresas): array
    {
        if ($empresas->isEmpty()) {
            return [];
        }

        $vinculos = UserEmpresa::whereIn('empresa_id', $empresas->pluck('id'))
            ->where('is_owner', true)
            ->where('ativo', true)
            ->where('user_id', '!=', $user->id)
            ->get();

        $usuarios = User::whereIn('id', $vinculos->pluck('user_id'))
            ->whereNull('anonimizado_em')
            ->whereNotNull('email')
            ->get()
            ->keyBy('id');

        // O vinculo do usuario que esta saindo, por empresa: e o registro que o
        // deep link do aviso abre. Lido AGORA, antes da anonimizacao, porque
        // depois dela ele fica inativo e a leitura ficaria mais fragil.
        $vinculosDoTitular = UserEmpresa::where('user_id', $user->id)
            ->whereIn('empresa_id', $empresas->pluck('id'))
            ->get()
            ->keyBy('empresa_id');

        $nomes = $empresas->keyBy('id');
        $avisos = [];

        foreach ($vinculos as $vinculo) {
            $dono = $usuarios[$vinculo->user_id] ?? null;

            if (!$dono) {
                continue;
            }

            $empresa = $nomes[$vinculo->empresa_id] ?? null;

            $avisos[] = [
                'owner' => $dono,
                'nome' => $dono->name ?? $dono->email,
                'email' => $dono->email,
                'empresa' => $empresa?->nome_fantasia ?? $empresa?->razao_social ?? 'sua empresa',
                'empresa_id' => (int) $vinculo->empresa_id,
                'vinculo_id' => $vinculosDoTitular[$vinculo->empresa_id]->id ?? null,
            ];
        }

        return $avisos;
    }

    private static function nomeSistema(): string
    {
        return ConfiguracaoSaas::getConfig()?->nome_sistema ?? 'NoJurídico';
    }
}
