<?php

namespace App\Console\Commands;

use App\Mail\DigestDiarioMail;
use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\Notificacao;
use App\Models\UserEmpresa;
use App\Services\NotificacaoSigiloService;
use App\Services\PermissaoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Agrupa todas as notificacoes pendentes (email_enviado=false) de cada empresa
 * num unico email diario por usuario com permissao de receber. Inclui link
 * direto pra cada item via /login?redirect=...
 */
class EnviarDigestDiarioNotificacoes extends Command
{
    protected $signature = 'notificacoes:enviar-digest-diario';
    protected $description = 'Envia um email consolidado por empresa/usuario com todas as notificacoes pendentes do dia.';

    public function handle(): int
    {
        $this->info('Montando digest diario de notificacoes...');

        $config = ConfiguracaoSaas::getConfig();
        if (!$config->mail_host || !$config->mail_from_address) {
            $this->warn('Configuracoes de email nao definidas — abortando digest.');
            return Command::FAILURE;
        }

        $this->configurarMailer($config);

        $frontendUrl = (string) config('app.frontend_url', config('app.url', 'http://localhost:3000'));

        // Notificacoes pendentes por empresa (somente notificacoes de empresa, nao admin)
        $pendentesPorEmpresa = Notificacao::where('email_enviado', false)
            ->where('admin', false)
            ->whereNotNull('empresa_id')
            ->with(['empresa', 'certidao', 'procuracao', 'obrigacao', 'obrigacaoSocietaria', 'ticket'])
            ->orderBy('empresa_id')
            ->orderBy('created_at')
            ->get()
            ->groupBy('empresa_id');

        $this->info("Empresas com pendencias: {$pendentesPorEmpresa->count()}");

        $totalEnviados = 0;

        foreach ($pendentesPorEmpresa as $empresaId => $todasNotificacoes) {
            /** @var Empresa|null $empresa */
            $empresa = $todasNotificacoes->first()->empresa;
            if (!$empresa) continue;

            // Filtra notificacoes por modulo do plano ativo (rede de seguranca para
            // empresas que trocaram de plano apos as notificacoes serem criadas).
            // As que nao se encaixam ainda sao marcadas como enviadas (sem mandar
            // email) para nao acumularem reaparecendo no digest do dia seguinte.
            $modulosPlano = PermissaoService::getModulosPlano($empresaId);
            $notificacoes = $todasNotificacoes;
            if (!empty($modulosPlano)) {
                $notificacoes = $todasNotificacoes->filter(function ($n) use ($modulosPlano) {
                    return $this->notificacaoEstaNoPlano($n, $modulosPlano);
                })->values();

                if ($notificacoes->isEmpty()) {
                    $this->info("  Empresa #{$empresaId}: nenhuma notificacao se encaixa nos modulos do plano");
                    // Marca todas como enviadas (sem mandar) p/ nao reaparecerem amanha
                    Notificacao::whereIn('id', $todasNotificacoes->pluck('id'))->update([
                        'email_enviado' => true,
                        'email_enviado_em' => now(),
                    ]);
                    continue;
                }
            }

            // Conta anonimizada tem endereco @anonimizado.invalid: mandar
            // e-mail para ela e so gerar bounce.
            $usuarios = $empresa->usuarios()
                ->whereNotNull('email')
                ->naoAnonimizados()
                ->get()
                ->filter(function ($usuario) use ($empresa) {
                    $userEmpresa = UserEmpresa::where('user_id', $usuario->id)
                        ->where('empresa_id', $empresa->id)
                        ->first();

                    if (!($userEmpresa?->notificacoes_ativas ?? true)) {
                        return false;
                    }

                    if ($userEmpresa && $userEmpresa->is_owner) {
                        return true;
                    }

                    return PermissaoService::temHabilidade($usuario, $empresa->id, 'notificacoes.receber');
                });

            if ($usuarios->isEmpty()) {
                $this->warn("  Empresa #{$empresaId}: nenhum usuario com permissao notificacoes.receber");
                continue;
            }

            // A lista e montada por usuario, nao por empresa: notificacao de
            // obrigacao carrega o titulo do documento, e documento em pasta
            // sigilosa so pode aparecer no digest de quem alcanca a pasta.
            foreach ($usuarios as $usuario) {
                // Notificacao ENDERECADA (`user_id` preenchido -- o caso das
                // obrigacoes societarias, que criam uma linha por destinatario)
                // so entra no digest de quem ela nomeia. Sem isto, tres
                // destinatarios virariam tres itens iguais no e-mail de cada
                // um dos tres. Notificacao sem `user_id` continua sendo da
                // empresa inteira, como sempre foi.
                $doUsuario = $notificacoes->filter(
                    fn ($n) => $n->user_id === null || (int) $n->user_id === (int) $usuario->id
                );

                $itens = NotificacaoSigiloService::filtrarPara($doUsuario, $usuario, (int) $empresaId)
                    ->map(fn ($n) => $this->montarItem($n))
                    ->values()
                    ->all();

                if ($itens === []) {
                    $this->line("  - {$usuario->email}: nada enderecado a ele nem visivel apos o filtro de sigilo");
                    continue;
                }

                try {
                    Mail::to($usuario->email)->send(new DigestDiarioMail(
                        nomeUsuario: $usuario->name ?? $usuario->email,
                        nomeEmpresa: $empresa->nome_fantasia ?? $empresa->razao_social ?? 'Sua empresa',
                        nomeSistema: $config->nome_sistema ?? 'NoJurídico',
                        frontendUrl: $frontendUrl,
                        itens: $itens,
                    ));
                    $totalEnviados++;
                    $this->info("  📧 Digest enviado para {$usuario->email} (empresa #{$empresaId}, " . count($itens) . " itens)");
                } catch (\Throwable $e) {
                    Log::error('Digest diario: erro ao enviar', [
                        'empresa_id' => $empresaId,
                        'user_id' => $usuario->id,
                        'error' => $e->getMessage(),
                    ]);
                    $this->error("  ✗ Erro ao enviar para {$usuario->email}: " . $e->getMessage());
                }
            }

            // Marca TODAS as notificacoes (enviadas + as filtradas por plano) como
            // ja processadas — evita que as filtradas reaparecam no digest do dia
            // seguinte caso o plano mude.
            Notificacao::whereIn('id', $todasNotificacoes->pluck('id'))->update([
                'email_enviado' => true,
                'email_enviado_em' => now(),
            ]);
        }

        $this->info("Digest concluido. {$totalEnviados} emails enviados.");
        return Command::SUCCESS;
    }

    private function configurarMailer(ConfiguracaoSaas $config): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp.host', $config->mail_host);
        Config::set('mail.mailers.smtp.port', $config->mail_port ?? 587);
        Config::set('mail.mailers.smtp.username', $config->mail_username);
        Config::set('mail.mailers.smtp.password', $config->mail_password);
        Config::set('mail.mailers.smtp.encryption', $config->mail_encryption ?: 'tls');
        if ($config->mail_encryption === 'ssl') {
            Config::set('mail.mailers.smtp.scheme', 'smtps');
        }
        Config::set('mail.from.address', $config->mail_from_address);
        Config::set('mail.from.name', $config->mail_from_name ?? $config->nome_sistema);

        app()->forgetInstance('mail.manager');
    }

    /**
     * Decide se a notificacao corresponde a um modulo presente no plano da empresa.
     * Notificacoes "atemporais" (ticket, etc.) sempre passam.
     */
    private function notificacaoEstaNoPlano(Notificacao $n, array $modulosPlano): bool
    {
        if ($n->certidao_id) {
            return in_array('certidoes', $modulosPlano, true);
        }
        if ($n->procuracao_id) {
            return in_array('procuracoes', $modulosPlano, true);
        }
        if ($n->obrigacao_id) {
            return in_array('contratos', $modulosPlano, true);
        }
        // Obrigacao SOCIETARIA: outro modulo, vendido a parte. A checagem e
        // pela coluna, nao pelo tipo, pelo mesmo motivo das de cima.
        if ($n->obrigacao_societaria_id) {
            return in_array('societario', $modulosPlano, true);
        }
        // Notificacao extrajudicial: vendida dentro do GreenSign (o mesmo
        // mapeamento de PermissaoService::MAPA_MODULO_PLANO).
        if ($n->notificacao_extrajudicial_id) {
            return in_array('greensign', $modulosPlano, true);
        }
        // Tickets, mensagens admin, etc. — nao sao tipos com modulo no plano
        return true;
    }

    private function montarItem(Notificacao $n): array
    {
        $categoria = match ($n->tipo) {
            'certidao_vencendo' => 'Certidão',
            'procuracao_vencendo' => 'Procuração',
            'obrigacao_vencendo' => 'Obrigação',
            'societario_obrigacao' => 'Obrigação societária',
            'ticket_resposta_admin' => 'Ticket',
            // Os tipos `notif_extra_*` (entrega, abertura, erro, laudo, prazo,
            // retorno, cumprimento, responsavel) sao todos do mesmo modulo:
            // um prefixo em vez de oito linhas que envelheceriam separadas.
            default => str_starts_with((string) $n->tipo, 'notif_extra_')
                ? 'Notificação extrajudicial'
                : 'Aviso',
        };

        $vencimento = null;
        $detalhes = $n->mensagem;
        if ($n->certidao) {
            $vencimento = $n->certidao->data_vencimento?->format('d/m/Y');
        } elseif ($n->procuracao) {
            $vencimento = $n->procuracao->data_validade?->format('d/m/Y');
        } elseif ($n->obrigacao) {
            $vencimento = $n->obrigacao->data_validade?->format('d/m/Y');
        } elseif ($n->obrigacaoSocietaria) {
            $vencimento = $n->obrigacaoSocietaria->data_limite?->format('d/m/Y');
        }

        return [
            'categoria' => $categoria,
            'titulo' => $n->titulo,
            'detalhes' => $detalhes,
            'dias' => $n->dias_antes_vencimento,
            'vencimento' => $vencimento,
            'deep_link' => $n->deep_link ?? '/',
        ];
    }
}
