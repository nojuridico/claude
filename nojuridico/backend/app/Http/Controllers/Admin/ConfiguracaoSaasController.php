<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracaoSaas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ConfiguracaoSaasController extends Controller
{
    /**
     * Retorna as configurações atuais
     */
    public function show()
    {
        $config = ConfiguracaoSaas::getConfig();

        return response()->json([
            'id' => $config->id,
            'nome_sistema' => $config->nome_sistema,
            'email' => $config->email,
            'telefone' => $config->telefone,
            'cnpj' => $config->cnpj,
            'valor_hora' => $config->valor_hora,
            'logo' => $config->logo,
            'logo_url' => $config->logo ? asset('storage/' . $config->logo) : null,
            'logo_relatorio' => $config->logo_relatorio,
            'logo_relatorio_url' => $config->logo_relatorio ? asset('storage/' . $config->logo_relatorio) : null,
            // Configurações de e-mail
            'mail_host' => $config->mail_host,
            'mail_port' => $config->mail_port,
            'mail_username' => $config->mail_username,
            'mail_password' => $config->mail_password ? '********' : null, // Mascarar senha
            'mail_encryption' => $config->mail_encryption,
            'mail_from_address' => $config->mail_from_address,
            'mail_from_name' => $config->mail_from_name,
            // Termos de uso
            'termos_uso' => $config->termos_uso,
            'termos_uso_url' => $config->termos_uso ? asset('storage/' . $config->termos_uso) : null,
            // Selo AB2L
            'selo_ab2l' => $config->selo_ab2l,
            'selo_ab2l_url' => $config->selo_ab2l ? asset('storage/' . $config->selo_ab2l) : null,
            // Políticas
            'politicas_gerais' => $config->politicas_gerais,
            'politicas_gerais_url' => $config->politicas_gerais ? asset('storage/' . $config->politicas_gerais) : null,
            'politicas_privacidade' => $config->politicas_privacidade,
            'politicas_privacidade_url' => $config->politicas_privacidade ? asset('storage/' . $config->politicas_privacidade) : null,
            // Mercado Pago (PIX)
            'mp_access_token' => $config->mp_access_token ? '********' : null,
            'mp_public_key' => $config->mp_public_key,
            'mp_webhook_secret' => $config->mp_webhook_secret ? '********' : null,
            'mp_sandbox' => (bool) $config->mp_sandbox,
            // Stripe (cartao)
            'stripe_secret_key' => $config->stripe_secret_key ? '********' : null,
            'stripe_publishable_key' => $config->stripe_publishable_key,
            'stripe_webhook_secret' => $config->stripe_webhook_secret ? '********' : null,
            'stripe_sandbox' => (bool) $config->stripe_sandbox,
            // Google OAuth
            'google_client_id' => $config->google_client_id,
            'google_client_secret' => $config->google_client_secret ? '********' : null,
            'google_redirect_uri' => $config->google_redirect_uri,
        ]);
    }

    /**
     * Atualiza as configurações
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'nome_sistema' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'cnpj' => 'nullable|string|max:20',
            'valor_hora' => 'nullable|numeric|min:0',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:409600', // 400MB
            'logo_relatorio' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:409600', // 400MB
            // Configurações de e-mail
            'mail_host' => 'nullable|string|max:255',
            'mail_port' => 'nullable|integer|min:1|max:65535',
            'mail_username' => 'nullable|string|max:255',
            'mail_password' => 'nullable|string|max:255',
            'mail_encryption' => 'nullable|string|in:tls,ssl,null',
            'mail_from_address' => 'nullable|email|max:255',
            'mail_from_name' => 'nullable|string|max:255',
            // Termos de uso
            'termos_uso' => 'nullable|file|mimes:pdf|max:409600', // 400MB
            // Selo AB2L
            'selo_ab2l' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:409600', // 400MB
            // Políticas
            'politicas_gerais' => 'nullable|file|mimes:pdf|max:409600', // 400MB
            'politicas_privacidade' => 'nullable|file|mimes:pdf|max:409600', // 400MB
            // Mercado Pago (PIX)
            'mp_access_token' => 'nullable|string|max:255',
            'mp_public_key' => 'nullable|string|max:255',
            'mp_webhook_secret' => 'nullable|string|max:255',
            'mp_sandbox' => 'nullable|boolean',
            // Stripe (cartao)
            'stripe_secret_key' => 'nullable|string|max:500',
            'stripe_publishable_key' => 'nullable|string|max:255',
            'stripe_webhook_secret' => 'nullable|string|max:255',
            'stripe_sandbox' => 'nullable|boolean',
            // Google OAuth
            'google_client_id' => 'nullable|string|max:255',
            'google_client_secret' => 'nullable|string|max:500',
            'google_redirect_uri' => 'nullable|string|max:500',
        ]);

        $config = ConfiguracaoSaas::getConfig();

        // Upload de logo se enviada
        if ($request->hasFile('logo')) {
            // Remover logo antiga
            if ($config->logo && Storage::disk('public')->exists($config->logo)) {
                Storage::disk('public')->delete($config->logo);
            }

            $logoPath = $request->file('logo')->store('logos', 'public');
            $config->logo = $logoPath;
        }

        // Upload de termos de uso se enviado
        if ($request->hasFile('termos_uso')) {
            // Remover arquivo antigo
            if ($config->termos_uso && Storage::disk('public')->exists($config->termos_uso)) {
                Storage::disk('public')->delete($config->termos_uso);
            }

            $termosPath = $request->file('termos_uso')->store('termos', 'public');
            $config->termos_uso = $termosPath;
        }

        // Upload de selo AB2L se enviado
        if ($request->hasFile('selo_ab2l')) {
            if ($config->selo_ab2l && Storage::disk('public')->exists($config->selo_ab2l)) {
                Storage::disk('public')->delete($config->selo_ab2l);
            }
            $seloPath = $request->file('selo_ab2l')->store('selos', 'public');
            $config->selo_ab2l = $seloPath;
        }

        // Upload de logo relatório se enviada
        if ($request->hasFile('logo_relatorio')) {
            if ($config->logo_relatorio && Storage::disk('public')->exists($config->logo_relatorio)) {
                Storage::disk('public')->delete($config->logo_relatorio);
            }
            $config->logo_relatorio = $request->file('logo_relatorio')->store('logos', 'public');
        }

        // Upload de políticas gerais
        if ($request->hasFile('politicas_gerais')) {
            if ($config->politicas_gerais && Storage::disk('public')->exists($config->politicas_gerais)) {
                Storage::disk('public')->delete($config->politicas_gerais);
            }
            $config->politicas_gerais = $request->file('politicas_gerais')->store('politicas', 'public');
        }

        // Upload de políticas de privacidade
        if ($request->hasFile('politicas_privacidade')) {
            if ($config->politicas_privacidade && Storage::disk('public')->exists($config->politicas_privacidade)) {
                Storage::disk('public')->delete($config->politicas_privacidade);
            }
            $config->politicas_privacidade = $request->file('politicas_privacidade')->store('politicas', 'public');
        }

        $config->nome_sistema = $validated['nome_sistema'];
        $config->email = $validated['email'] ?? $config->email;
        $config->telefone = $validated['telefone'] ?? $config->telefone;
        $config->cnpj = $validated['cnpj'] ?? $config->cnpj;
        if (isset($validated['valor_hora'])) {
            $config->valor_hora = $validated['valor_hora'];
        }

        // Configurações de e-mail
        $config->mail_host = $validated['mail_host'] ?? $config->mail_host;
        $config->mail_port = $validated['mail_port'] ?? $config->mail_port;
        $config->mail_username = $validated['mail_username'] ?? $config->mail_username;
        // Só atualiza senha se fornecida e não for a máscara
        if (isset($validated['mail_password']) && $validated['mail_password'] !== '********') {
            $config->mail_password = $validated['mail_password'];
        }
        $config->mail_encryption = $validated['mail_encryption'] ?? $config->mail_encryption;
        $config->mail_from_address = $validated['mail_from_address'] ?? $config->mail_from_address;
        $config->mail_from_name = $validated['mail_from_name'] ?? $config->mail_from_name;

        // Mercado Pago (PIX)
        if (isset($validated['mp_access_token']) && $validated['mp_access_token'] !== '********') {
            $config->mp_access_token = $validated['mp_access_token'];
        }
        $config->mp_public_key = $validated['mp_public_key'] ?? $config->mp_public_key;
        if (isset($validated['mp_webhook_secret']) && $validated['mp_webhook_secret'] !== '********') {
            $config->mp_webhook_secret = $validated['mp_webhook_secret'];
        }
        if (isset($validated['mp_sandbox'])) {
            $config->mp_sandbox = $validated['mp_sandbox'];
        }

        // Stripe (cartao)
        if (isset($validated['stripe_secret_key']) && $validated['stripe_secret_key'] !== '********') {
            $config->stripe_secret_key = $validated['stripe_secret_key'];
        }
        $config->stripe_publishable_key = $validated['stripe_publishable_key'] ?? $config->stripe_publishable_key;
        if (isset($validated['stripe_webhook_secret']) && $validated['stripe_webhook_secret'] !== '********') {
            $config->stripe_webhook_secret = $validated['stripe_webhook_secret'];
        }
        if (isset($validated['stripe_sandbox'])) {
            $config->stripe_sandbox = $validated['stripe_sandbox'];
        }

        // Google OAuth
        $config->google_client_id = $validated['google_client_id'] ?? $config->google_client_id;
        if (isset($validated['google_client_secret']) && $validated['google_client_secret'] !== '********') {
            $config->google_client_secret = $validated['google_client_secret'];
        }
        $config->google_redirect_uri = $validated['google_redirect_uri'] ?? $config->google_redirect_uri;

        $config->save();

        return response()->json([
            'message' => 'Configurações atualizadas com sucesso',
            'data' => [
                'id' => $config->id,
                'nome_sistema' => $config->nome_sistema,
                'email' => $config->email,
                'telefone' => $config->telefone,
                'cnpj' => $config->cnpj,
                'valor_hora' => $config->valor_hora,
                'logo' => $config->logo,
                'logo_url' => $config->logo ? asset('storage/' . $config->logo) : null,
                'logo_relatorio' => $config->logo_relatorio,
                'logo_relatorio_url' => $config->logo_relatorio ? asset('storage/' . $config->logo_relatorio) : null,
                'mail_host' => $config->mail_host,
                'mail_port' => $config->mail_port,
                'mail_username' => $config->mail_username,
                'mail_encryption' => $config->mail_encryption,
                'mail_from_address' => $config->mail_from_address,
                'mail_from_name' => $config->mail_from_name,
                'termos_uso' => $config->termos_uso,
                'termos_uso_url' => $config->termos_uso ? asset('storage/' . $config->termos_uso) : null,
                'selo_ab2l' => $config->selo_ab2l,
                'selo_ab2l_url' => $config->selo_ab2l ? asset('storage/' . $config->selo_ab2l) : null,
                'politicas_gerais' => $config->politicas_gerais,
                'politicas_gerais_url' => $config->politicas_gerais ? asset('storage/' . $config->politicas_gerais) : null,
                'politicas_privacidade' => $config->politicas_privacidade,
                'politicas_privacidade_url' => $config->politicas_privacidade ? asset('storage/' . $config->politicas_privacidade) : null,
                // Mercado Pago
                'mp_access_token' => $config->mp_access_token ? '********' : null,
                'mp_public_key' => $config->mp_public_key,
                'mp_webhook_secret' => $config->mp_webhook_secret ? '********' : null,
                'mp_sandbox' => (bool) $config->mp_sandbox,
            ],
        ]);
    }

    /**
     * Remove a logo
     */
    public function removeLogo()
    {
        $config = ConfiguracaoSaas::getConfig();

        if ($config->logo && Storage::disk('public')->exists($config->logo)) {
            Storage::disk('public')->delete($config->logo);
        }

        $config->logo = null;
        $config->save();

        return response()->json(['message' => 'Logo removida com sucesso']);
    }

    /**
     * Remove os termos de uso
     */
    public function removeTermos()
    {
        $config = ConfiguracaoSaas::getConfig();

        if ($config->termos_uso && Storage::disk('public')->exists($config->termos_uso)) {
            Storage::disk('public')->delete($config->termos_uso);
        }

        $config->termos_uso = null;
        $config->save();

        return response()->json(['message' => 'Termos de uso removidos com sucesso']);
    }

    /**
     * Remove o selo AB2L
     */
    public function removeSelo()
    {
        $config = ConfiguracaoSaas::getConfig();

        if ($config->selo_ab2l && Storage::disk('public')->exists($config->selo_ab2l)) {
            Storage::disk('public')->delete($config->selo_ab2l);
        }

        $config->selo_ab2l = null;
        $config->save();

        return response()->json(['message' => 'Selo AB2L removido com sucesso']);
    }

    /**
     * Remove as políticas gerais
     */
    public function removePoliticasGerais()
    {
        $config = ConfiguracaoSaas::getConfig();
        if ($config->politicas_gerais && Storage::disk('public')->exists($config->politicas_gerais)) {
            Storage::disk('public')->delete($config->politicas_gerais);
        }
        $config->politicas_gerais = null;
        $config->save();
        return response()->json(['message' => 'Políticas gerais removidas com sucesso']);
    }

    /**
     * Remove as políticas de privacidade
     */
    public function removePoliticasPrivacidade()
    {
        $config = ConfiguracaoSaas::getConfig();
        if ($config->politicas_privacidade && Storage::disk('public')->exists($config->politicas_privacidade)) {
            Storage::disk('public')->delete($config->politicas_privacidade);
        }
        $config->politicas_privacidade = null;
        $config->save();
        return response()->json(['message' => 'Políticas de privacidade removidas com sucesso']);
    }

    /**
     * Remove o logo de relatório
     */
    public function removeLogoRelatorio()
    {
        $config = ConfiguracaoSaas::getConfig();
        if ($config->logo_relatorio && Storage::disk('public')->exists($config->logo_relatorio)) {
            Storage::disk('public')->delete($config->logo_relatorio);
        }
        $config->logo_relatorio = null;
        $config->save();
        return response()->json(['message' => 'Logo de relatório removida com sucesso']);
    }
}
