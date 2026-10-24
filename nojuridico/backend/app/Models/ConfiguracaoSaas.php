<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ConfiguracaoSaas extends Model
{
    use HasFactory;

    protected $table = 'configuracoes_saas';

    protected $fillable = [
        'nome_sistema',
        'email',
        'telefone',
        'cnpj',
        'valor_hora',
        'selo_ab2l',
        'logo',
        'logo_relatorio',
        // Configurações de e-mail
        'mail_host',
        'mail_port',
        'mail_username',
        'mail_password',
        'mail_encryption',
        'mail_from_address',
        'mail_from_name',
        // Termos e Políticas
        'termos_uso',
        'politicas_gerais',
        'politicas_privacidade',
        // Mercado Pago (PIX)
        'mp_access_token',
        'mp_public_key',
        'mp_webhook_secret',
        'mp_sandbox',
        // Stripe (cartao)
        'stripe_secret_key',
        'stripe_publishable_key',
        'stripe_webhook_secret',
        'stripe_sandbox',
        // Google OAuth
        'google_client_id',
        'google_client_secret',
        'google_redirect_uri',
        // Catalogo de creditos de IA (override de config/ia.php)
        'ia_catalogo',
    ];

    protected $casts = [
        'mp_sandbox' => 'boolean',
        'stripe_sandbox' => 'boolean',
        'ia_catalogo' => 'array',
    ];

    protected $hidden = [
        'mail_password',
        'mp_access_token',
        'mp_webhook_secret',
        'stripe_secret_key',
        'stripe_webhook_secret',
        'google_client_secret',
    ];

    /**
     * Retorna a configuração ativa (singleton)
     */
    public static function getConfig(): self
    {
        return self::first() ?? self::create(['nome_sistema' => 'NoJurídico']);
    }
}
