<?php

namespace App\Services;

/**
 * Validacao de endereco de e-mail feita localmente, sem servico externo:
 * sintaxe RFC, dominio descartavel, existencia real do dominio (MX/A) e
 * sugestao de correcao de digitacao.
 */
class EmailValidatorService
{
    /**
     * Permite stub em teste. Recebe o dominio e devolve se ele resolve.
     * Em producao fica null e o servico usa checkdnsrr().
     */
    public static ?\Closure $resolvedorDns = null;

    private const DESCARTAVEIS = [
        'mailinator.com', 'tempmail.com', '10minutemail.com', 'guerrillamail.com',
        'yopmail.com', 'throwawaymail.com', 'temp-mail.org', 'sharklasers.com',
        'getnada.com', 'trashmail.com', 'fakeinbox.com', 'maildrop.cc',
        'dispostable.com', 'mytemp.email',
    ];

    private const COMUNS = [
        'gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com.br', 'yahoo.com',
        'icloud.com', 'bol.com.br', 'uol.com.br', 'terra.com.br', 'live.com',
        'globo.com',
    ];

    /**
     * @return array{valido: bool, motivo: ?string, sugestao: ?string}
     */
    public static function validar(string $email): array
    {
        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::resultado(false, 'Endereço de e-mail inválido.');
        }

        $posArroba = strrchr($email, '@');
        if ($posArroba === false) {
            return self::resultado(false, 'Endereço de e-mail inválido.');
        }
        $dominio = strtolower(substr($posArroba, 1));

        if (in_array($dominio, self::DESCARTAVEIS, true)) {
            return self::resultado(false, 'Não aceitamos e-mails temporários. Use um endereço permanente.');
        }

        $sugestao = self::sugerir($email, $dominio);

        if (!self::dominioResolve($dominio)) {
            $motivo = $sugestao !== null
                ? 'Não encontramos o domínio deste e-mail. Verifique se não houve erro de digitação.'
                : 'O domínio deste e-mail não existe ou não recebe mensagens.';

            return self::resultado(false, $motivo, $sugestao);
        }

        // Dominio existe de verdade: aceita. A sugestao (se houver) volta
        // como dica nao-bloqueante para o frontend oferecer a correcao.
        return self::resultado(true, null, $sugestao);
    }

    private static function sugerir(string $email, string $dominio): ?string
    {
        if (in_array($dominio, self::COMUNS, true)) {
            return null;
        }

        foreach (self::COMUNS as $comum) {
            if (levenshtein($dominio, $comum) <= 2) {
                $local = substr($email, 0, strrpos($email, '@'));

                return $local . '@' . $comum;
            }
        }

        return null;
    }

    private static function dominioResolve(string $dominio): bool
    {
        try {
            if (self::$resolvedorDns !== null) {
                return (bool) (self::$resolvedorDns)($dominio);
            }

            if (!function_exists('checkdnsrr')) {
                return true;
            }

            return checkdnsrr($dominio, 'MX') || checkdnsrr($dominio, 'A');
        } catch (\Throwable) {
            // DNS fora do ar nao pode impedir alguem de se cadastrar.
            return true;
        }
    }

    /**
     * @return array{valido: bool, motivo: ?string, sugestao: ?string}
     */
    private static function resultado(bool $valido, ?string $motivo = null, ?string $sugestao = null): array
    {
        return ['valido' => $valido, 'motivo' => $motivo, 'sugestao' => $sugestao];
    }
}
