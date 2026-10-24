<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\ExclusaoConta;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Exclusão de conta pelo próprio titular (LGPD).
 *
 * A conta é anonimizada, não apagada. Apagar a linha de `users` levaria junto,
 * por cascade, horas lançadas e faturáveis, tickets e o vínculo com a empresa —
 * e apagaria a autoria de documentos jurídicos, que é obrigação da empresa
 * manter e não é dado pessoal no sentido que a lei manda eliminar. A LGPD
 * admite a conservação (art. 16) e tira o dado anonimizado do seu escopo
 * (art. 12).
 *
 * A operação é definitiva: não há como desfazer pela aplicação.
 */
class AnonimizacaoService
{
    public const EMAIL_DOMINIO = '@anonimizado.invalid';
    public const NOME_ANONIMO = 'Usuário removido';

    /**
     * Por que esta conta não pode ser excluída agora, ou null se pode.
     *
     * Único owner de empresa que tem assinatura ativa ou outros usuários fica
     * bloqueado: excluir deixaria a empresa sem administrador, com cobrança
     * correndo e ninguém para cancelar. Empresa vazia e sem assinatura não
     * bloqueia — ela é inativada durante a exclusão.
     */
    public static function motivoDeBloqueio(User $user): ?string
    {
        foreach (self::empresasOndeEhUnicoOwner($user) as $empresa) {
            if (self::temAssinaturaAtiva($empresa->id)) {
                return "Você é o único responsável por {$empresa->razao_social}, que tem uma "
                    . 'assinatura ativa. Transfira a titularidade ou cancele a assinatura antes de excluir a conta.';
            }

            if (self::outrosUsuariosAtivos($empresa->id, $user->id) > 0) {
                return "Você é o único responsável por {$empresa->razao_social}, que ainda tem "
                    . 'outros usuários. Transfira a titularidade para outra pessoa antes de excluir a conta.';
            }
        }

        return null;
    }

    /**
     * Anonimiza a conta e tudo que é do titular, preservando o que é da empresa.
     *
     * @throws \RuntimeException quando ha motivo de bloqueio
     */
    public static function anonimizar(User $user, ?string $ip = null, string $origem = 'autoatendimento'): void
    {
        if ($motivo = self::motivoDeBloqueio($user)) {
            throw new \RuntimeException($motivo);
        }

        $agora = now();
        $emailOriginal = $user->email;

        DB::transaction(function () use ($user, $ip, $origem, $agora) {
            ExclusaoConta::create([
                'user_id' => $user->id,
                'solicitado_em' => $agora,
                'executado_em' => $agora,
                'ip_address' => $ip,
                'origem' => $origem,
            ]);

            // Trilha de auditoria fica; IP e user-agent, que sao dado pessoal,
            // saem. A acao e a data continuam.
            DB::table('activity_logs')
                ->where('user_id', $user->id)
                ->update(['ip_address' => null, 'user_agent' => null]);

            // Do titular e sem valor para a empresa.
            DB::table('notificacoes')->where('user_id', $user->id)->delete();
            DB::table('email_verificacoes')->where('user_id', $user->id)->delete();

            // Historico de chat com a IA (Tarefa 7): e do titular, nao da
            // empresa — diferente de ia_consumos, que sustenta a fatura e
            // fica. A linha de users continua existindo (anonimizada, nao
            // apagada), entao o FK cascadeOnDelete de ia_conversas.user_id
            // nunca dispara sozinho aqui; a delete explicita e o que garante
            // que o chat some junto com a conta.
            DB::table('ia_conversas')->where('user_id', $user->id)->delete();

            // Empresa que fica sem nenhum responsavel e inativada, nao apagada:
            // documentos, modelos e partes continuam existindo. Partes sao dados
            // de terceiros, dos quais a empresa e a controladora — apaga-las
            // aqui seria decidir por quem nao pediu nada.
            foreach (self::empresasOndeEhUnicoOwner($user) as $empresa) {
                Empresa::whereKey($empresa->id)->update(['ativo' => false]);

                Log::info('Empresa inativada por exclusao de conta do unico responsavel', [
                    'empresa_id' => $empresa->id,
                    'user_id' => $user->id,
                ]);
            }

            // Vinculo fica, inativo: sem ele o documento perde o contexto de
            // qual empresa ele pertencia.
            UserEmpresa::where('user_id', $user->id)->update(['ativo' => false]);

            $user->forceFill([
                'name' => self::NOME_ANONIMO,
                'email' => 'removido+' . Str::uuid()->toString() . self::EMAIL_DOMINIO,
                'password' => Str::random(64),
                'google_id' => null,
                'avatar' => null,
                'ativo' => false,
                'email_verified_at' => null,
                'remember_token' => null,
                'anonimizado_em' => $agora,
                'tentativas_login_falhas' => 0,
                'bloqueado_ate' => null,
                'ultima_tentativa_falha' => null,
            ])->save();

            $user->tokens()->delete();
        });

        Log::info('Conta anonimizada', [
            'user_id' => $user->id,
            'origem' => $origem,
            // Sem o e-mail: registrar aqui recriaria o dado que se acabou de eliminar.
            'dominio_original' => Str::after($emailOriginal, '@'),
        ]);
    }

    /**
     * Empresas em que o usuário é o único responsável ativo.
     *
     * @return \Illuminate\Support\Collection<int, Empresa>
     */
    private static function empresasOndeEhUnicoOwner(User $user): \Illuminate\Support\Collection
    {
        $empresaIds = UserEmpresa::where('user_id', $user->id)
            ->where('is_owner', true)
            ->where('ativo', true)
            ->pluck('empresa_id');

        if ($empresaIds->isEmpty()) {
            return collect();
        }

        $comOutroOwner = UserEmpresa::whereIn('empresa_id', $empresaIds)
            ->where('user_id', '!=', $user->id)
            ->where('is_owner', true)
            ->where('ativo', true)
            ->pluck('empresa_id')
            ->unique();

        return Empresa::whereIn('id', $empresaIds->diff($comOutroOwner))->get();
    }

    private static function temAssinaturaAtiva(int $empresaId): bool
    {
        // `data_fim` e NOT NULL no schema, entao nao ha caso de assinatura sem
        // termino: ativa e a que esta marcada ativa e ainda nao venceu.
        return DB::table('assinaturas')
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->whereDate('data_fim', '>=', now()->toDateString())
            ->exists();
    }

    private static function outrosUsuariosAtivos(int $empresaId, int $exceto): int
    {
        return UserEmpresa::where('empresa_id', $empresaId)
            ->where('user_id', '!=', $exceto)
            ->where('ativo', true)
            ->count();
    }
}
