<?php

namespace App\Services;

use App\Mail\ObrigacaoCadastradaMail;
use App\Models\Obrigacao;
use App\Services\PastaAcessoService;
use App\Services\PermissaoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O aviso de obrigacao recem-cadastrada.
 *
 * Quem recebe e decidido aqui (habilidade propria + sigilo da pasta); a entrega
 * nos dois canais — sino e e-mail — e de `AvisoService`. Antes daqui so saia
 * e-mail: o sino so via a obrigacao depois, e apenas pelo cron de VENCIMENTO,
 * nunca no cadastro.
 */
class ObrigacaoEmailService
{
    /** O tipo que o sino e o digest usam para reconhecer este aviso. */
    public const TIPO = 'obrigacao_cadastrada';

    public static function enviarCadastroDocumento(Obrigacao $obrigacao): void
    {
        $obrigacao->loadMissing(['empresa.usuarios', 'documento']);

        if (!$obrigacao->empresa || !$obrigacao->documento) {
            return;
        }

        $empresa = $obrigacao->empresa;
        $nomeEmpresa = $empresa->nome_fantasia
            ?? $empresa->razao_social
            ?? $empresa->nome_completo
            ?? 'Sua empresa';
        $frontendUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $urlDocumento = $frontendUrl . '/login?redirect=' . urlencode('/arquivos?documento=' . $obrigacao->documento->id);

        // Pasta do documento. Consulta crua porque o scope de sigilo esconderia
        // justamente a linha que precisamos ler para decidir quem pode saber.
        $pastaId = DB::table('documentos')->where('id', $obrigacao->documento_id)->value('pasta_id');
        $pastaId = $pastaId === null ? null : (int) $pastaId;

        $comEmail = collect($empresa->usuarios ?? [])
            ->filter(fn ($usuario) => !empty($usuario->email))
            ->filter(fn ($usuario) => $usuario->anonimizado_em === null);

        // Antes isto ia para TODOS os usuarios da empresa, mais o e-mail
        // institucional dela, sem filtro nenhum — enquanto o digest diario ja
        // respeitava `notificacoes.receber`. Agora vale a habilidade propria
        // `obrigacoes.receber_aviso`, que permite querer o aviso imediato sem
        // querer o resumo diario.
        $comHabilidade = $comEmail
            ->filter(fn ($usuario) => PermissaoService::pode($usuario, $empresa->id, 'obrigacoes.receber_aviso'));

        // O aviso repete o titulo do documento, entao o sigilo corta depois da
        // habilidade: quem quer o aviso mas nao alcanca a pasta nao recebe.
        $escolhidos = $comHabilidade
            ->filter(fn ($usuario) => PastaAcessoService::podeAcessarPastaId($usuario, $empresa->id, $pastaId));

        // Fallback so quando foi o sigilo que zerou a lista — havia gente
        // querendo o aviso e todos foram cortados pela pasta. Se ninguem tinha
        // a habilidade, o silencio e a escolha da empresa e continua valendo.
        if ($escolhidos->isEmpty() && $comHabilidade->isNotEmpty()) {
            $escolhidos = $comEmail
                ->filter(fn ($usuario) => PastaAcessoService::podeAcessarPastaId($usuario, $empresa->id, $pastaId));

            Log::info('Obrigacao sigilosa: ninguem com a habilidade alcanca a pasta, caindo para a lista de acesso', [
                'obrigacao_id' => $obrigacao->id,
                'pasta_id' => $pastaId,
                'destinatarios' => $escolhidos->count(),
            ]);
        }

        $destinatarios = $escolhidos->map(fn ($usuario) => [
            'email' => $usuario->email,
            'nome' => $usuario->name ?? $usuario->email,
        ])->values();

        // Destinatarios escolhidos a dedo no cadastro da obrigacao. Somam-se a
        // quem tem a habilidade; o e-mail institucional da empresa so entra se
        // for escolhido aqui, em vez de ser copiado sempre.
        //
        // Estes nao passam pelo filtro de sigilo: sao enderecos digitados por
        // alguem que ja tinha acesso ao documento, para esta obrigacao. E um
        // compartilhamento deliberado, como encaminhar o e-mail.
        foreach ((array) ($obrigacao->destinatarios_extras ?? []) as $extra) {
            $email = is_array($extra) ? ($extra['email'] ?? null) : $extra;
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $destinatarios->push([
                'email' => $email,
                'nome' => is_array($extra) ? ($extra['nome'] ?? $email) : $email,
            ]);
        }

        $destinatarios = $destinatarios
            ->unique(fn ($destinatario) => strtolower($destinatario['email']))
            ->values();

        if ($destinatarios->isEmpty() && $escolhidos->isEmpty()) {
            Log::info('Obrigacao sem destinatario com obrigacoes.receber_aviso', [
                'obrigacao_id' => $obrigacao->id,
                'empresa_id' => $empresa->id,
            ]);

            return;
        }

        $vencimento = $obrigacao->data_validade
            ? ' Vence em ' . $obrigacao->data_validade->format('d/m/Y') . '.'
            : '';

        AvisoService::despachar(
            tipo: self::TIPO,
            titulo: "Nova obrigação: {$obrigacao->descricao}",
            mensagem: "Uma obrigação foi cadastrada no documento \"{$obrigacao->documento->titulo}\".{$vencimento}",
            empresaId: (int) $empresa->id,
            vinculo: ['obrigacao_id' => $obrigacao->id],
            // O sino vai so para os USUARIOS escolhidos: os enderecos digitados
            // a mao no cadastro nao tem conta para abrir o sino. A lista ja
            // passou pelo sigilo da pasta, e o crivo de `notificacoes.receber`
            // ainda se aplica dentro do `despachar` — quem quer o aviso
            // imediato mas nao quer o sino continua recebendo so o e-mail.
            sino: $escolhidos->values(),
            email: $destinatarios->map(fn (array $destinatario) => [
                'email' => $destinatario['email'],
                'mailable' => new ObrigacaoCadastradaMail(
                    obrigacao: $obrigacao,
                    nomeEmpresa: $nomeEmpresa,
                    nomeUsuario: $destinatario['nome'],
                    urlDocumento: $urlDocumento,
                ),
            ])->all(),
        );
    }
}
