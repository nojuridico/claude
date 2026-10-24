<?php

namespace App\Services;

use App\Models\ConfiguracaoSaas;
use Illuminate\Support\Facades\Config;

class MailConfigService
{
    /**
     * Configura o mailer dinamicamente com as configurações do banco de dados
     * 
     * @return bool Retorna true se as configurações foram aplicadas com sucesso
     */
    public static function configurar(): bool
    {
        $config = ConfiguracaoSaas::getConfig();

        if (!$config || !$config->mail_host || !$config->mail_from_address) {
            return false;
        }

        // Configurar mailer dinamicamente
        Config::set('mail.default', 'smtp');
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
        Config::set('mail.from.name', $config->mail_from_name ?? $config->nome_sistema ?? 'NoJurídico');

        // Limpar cache do mailer para aplicar novas configurações
        app()->forgetInstance('mail.manager');

        return true;
    }
}
