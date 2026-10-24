<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Models\ConfiguracaoSaas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use App\Mail\RecuperacaoSenhaMail;
use App\Services\EmailValidatorService;
use App\Services\EmailVerificacaoService;
use App\Services\LoginThrottleService;

class AuthController extends Controller
{
    /**
     * Cadastro simplificado: nome, email, senha. Empresa eh criada no checkout
     * (a partir do documento informado naquele momento).
     */
    public function cadastroEmpresa(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'senha' => 'required|string|min:6',
        ]);

        $checagem = EmailValidatorService::validar($validated['email']);

        if (!$checagem['valido']) {
            return response()->json([
                'message' => $checagem['motivo'],
                'errors' => ['email' => [$checagem['motivo']]],
                'sugestao_email' => $checagem['sugestao'],
            ], 422);
        }

        $user = User::create([
            'name' => $validated['nome'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['senha']),
            'tipo' => 'empresa',
            'ativo' => true, // ativa imediatamente; empresa eh criada no checkout
            'email_verified_at' => null,
        ]);

        try {
            EmailVerificacaoService::enviar($user);
        } catch (\Throwable $e) {
            Log::warning('Cadastro criado mas verificacao nao enviada: ' . $e->getMessage());
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'message' => 'Cadastro realizado. Escolha um plano para continuar.',
            'user' => $user,
            'token' => $token,
            'redirect_to' => '/checkout',
            'sugestao_email' => $checagem['sugestao'],
        ], 201);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if ($user) {
            $minutos = LoginThrottleService::minutosRestantes($user);
            if ($minutos !== null) {
                return response()->json([
                    'message' => "Muitas tentativas de login. Tente novamente em {$minutos} minuto(s).",
                    'codigo' => 'conta_bloqueada',
                    'minutos_restantes' => $minutos,
                ], 429);
            }
        }

        if (!$user || !Hash::check($request->password, $user->password)) {
            if ($user) {
                LoginThrottleService::registrarFalha($user, $request);
            }

            throw ValidationException::withMessages([
                'email' => ['Credenciais inválidas.'],
            ]);
        }

        if (!$user->ativo) {
            throw ValidationException::withMessages([
                'email' => ['Usuário inativo. Entre em contato com o administrador.'],
            ]);
        }

        LoginThrottleService::limpar($user);

        $token = $user->createToken('auth-token')->plainTextToken;

        $redirectTo = match ($user->tipo) {
            'admin' => '/admin',
            'empresa' => '/empresa',
            default => '/',
        };

        // Para usuários do tipo empresa, carregar empresas vinculadas com assinaturas
        $empresas = [];
        $temEmpresaValida = false;
        $precisaCheckout = false;
        $checkoutUrl = null;

        if ($user->tipo === 'empresa') {
            // Carregar empresas com assinaturas para validar vencimento/atividade
            $user->load([
                'empresas' => function ($query) {
                    $query->with([
                        'assinaturas' => function ($q) {
                            $q->orderByDesc('data_fim');
                        }
                    ]);
                }
            ]);

            foreach ($user->empresas as $empresa) {
                $assinaturaValida = $empresa->assinaturas
                    ->first(function ($assinatura) {
                        $dataFim = $assinatura->data_fim ? Carbon::parse($assinatura->data_fim) : null;

                        return (bool) $assinatura->ativo &&
                            $dataFim &&
                            ($dataFim->isFuture() || $dataFim->isToday());
                    });

                $assinaturaVencida = $empresa->assinaturas
                    ->first(function ($assinatura) {
                        $dataFim = $assinatura->data_fim ? Carbon::parse($assinatura->data_fim) : null;

                        return (bool) $assinatura->ativo &&
                            $dataFim &&
                            $dataFim->isPast() &&
                            !$dataFim->isToday();
                    });

                $temAssinaturaAtiva = !is_null($assinaturaValida);
                $empresaAtiva = $empresa->ativo;
                $valida = $empresaAtiva && $temAssinaturaAtiva;

                // Determinar motivo do bloqueio
                $motivoBloqueio = null;
                if (!$empresaAtiva) {
                    $motivoBloqueio = 'Empresa inativa';
                } elseif (!$temAssinaturaAtiva) {
                    $motivoBloqueio = 'Sem assinatura ativa';
                }

                if ($valida) {
                    $temEmpresaValida = true;
                }

                $empresas[] = [
                    'id' => $empresa->id,
                    'razao_social' => $empresa->razao_social,
                    'cnpj' => $empresa->cnpj,
                    'cpf' => $empresa->cpf,
                    'email' => $empresa->email,
                    'nome_fantasia' => $empresa->nome_fantasia,
                    'ativo' => $empresaAtiva,
                    'tem_assinatura_ativa' => $temAssinaturaAtiva,
                    'assinatura_vencida' => !is_null($assinaturaVencida),
                    'bloqueada' => !$valida,
                    'motivo_bloqueio' => $motivoBloqueio,
                ];
            }

            // Se nao ha empresa valida, manda pro checkout
            if (!$temEmpresaValida) {
                $precisaCheckout = true;

                if (empty($empresas)) {
                    // Usuario novo (cadastro/Google) — sem empresa ainda
                    $checkoutUrl = '/checkout';
                } else {
                    // Usuario com empresa, mas sem assinatura valida (renovacao)
                    $empresaParaCheckout = collect($empresas)->firstWhere('ativo', true) ?? $empresas[0];
                    $checkoutUrl = '/checkout?modo=renovacao&empresa_id=' . $empresaParaCheckout['id'];
                }
                $redirectTo = $checkoutUrl;
            }
        }

        return response()->json([
            'user' => $user,
            'token' => $token,
            'redirect_to' => $redirectTo,
            'empresas' => $empresas, // Retorna TODAS as empresas (válidas e bloqueadas)
            'precisa_checkout' => $precisaCheckout,
            'checkout_url' => $checkoutUrl,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logout realizado com sucesso.']);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $data = ['user' => $user];

        if ($user->tipo === 'empresa') {
            $user->load([
                'empresas' => function ($query) {
                    $query->with([
                        'assinaturas' => function ($q) {
                            $q->orderByDesc('data_fim');
                        }
                    ]);
                }
            ]);

            $empresas = [];
            foreach ($user->empresas as $empresa) {
                $assinaturaValida = $empresa->assinaturas
                    ->first(function ($assinatura) {
                        $dataFim = $assinatura->data_fim ? \Carbon\Carbon::parse($assinatura->data_fim) : null;
                        return (bool) $assinatura->ativo && $dataFim && ($dataFim->isFuture() || $dataFim->isToday());
                    });

                $temAssinaturaAtiva = !is_null($assinaturaValida);
                $empresaAtiva = $empresa->ativo;
                $valida = $empresaAtiva && $temAssinaturaAtiva;

                $empresas[] = [
                    'id' => $empresa->id,
                    'razao_social' => $empresa->razao_social,
                    'cnpj' => $empresa->cnpj,
                    'cpf' => $empresa->cpf,
                    'email' => $empresa->email,
                    'nome_fantasia' => $empresa->nome_fantasia,
                    'ativo' => $empresaAtiva,
                    'tem_assinatura_ativa' => $temAssinaturaAtiva,
                    'bloqueada' => !$valida,
                ];
            }

            $data['empresas'] = $empresas;
        }

        return response()->json($data);
    }

    /**
     * Recuperação de senha - gera senha temporária e envia por email
     */
    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            // Retornar sucesso mesmo se não encontrar (segurança)
            return response()->json([
                'message' => 'Se o email estiver cadastrado, você receberá uma senha temporária.',
            ]);
        }

        // Gerar senha temporária de 8 caracteres
        $tempPassword = Str::random(8);

        // Atualizar senha do usuário
        $user->password = Hash::make($tempPassword);
        $user->save();

        // Configurar email dinamicamente
        $config = ConfiguracaoSaas::getConfig();

        if (!$config->mail_host || !$config->mail_from_address) {
            return response()->json([
                'message' => 'Configurações de email não definidas. Entre em contato com o administrador.',
            ], 500);
        }

        // Configurar mailer dinamicamente
        Config::set('mail.default', 'smtp'); // Forçar uso do SMTP
        Config::set('mail.mailers.smtp.host', $config->mail_host);
        Config::set('mail.mailers.smtp.port', $config->mail_port ?? 587);
        Config::set('mail.mailers.smtp.username', $config->mail_username);
        Config::set('mail.mailers.smtp.password', $config->mail_password);
        Config::set('mail.mailers.smtp.encryption', $config->mail_encryption ?: 'tls');
        // Para SSL na porta 465, precisamos do scheme
        if ($config->mail_encryption === 'ssl') {
            Config::set('mail.mailers.smtp.scheme', 'smtps');
        }
        Config::set('mail.from.address', $config->mail_from_address);
        Config::set('mail.from.name', $config->mail_from_name ?? $config->nome_sistema);

        // Limpar cache do mailer para aplicar novas configurações
        app()->forgetInstance('mail.manager');

        try {
            Mail::to($user->email)->send(new RecuperacaoSenhaMail(
                $user->name,
                $user->email,
                $tempPassword,
                $config->nome_sistema ?? 'NoJurídico'
            ));

            return response()->json([
                'message' => 'Uma nova senha foi enviada para seu email.',
            ]);
        } catch (\Exception $e) {
            \Log::error('Erro ao enviar email de recuperação: ' . $e->getMessage());

            return response()->json([
                'message' => 'Erro ao enviar email. Verifique as configurações SMTP.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}

