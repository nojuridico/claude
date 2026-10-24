<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /**
     * Google OAuth (Socialite). Os valores reais vem do banco (ConfiguracaoSaas)
     * e sao injetados em runtime no GoogleAuthController. Este array existe so para
     * o Socialite achar o driver — os valores aqui sao fallback do .env (opcional).
     */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    /**
     * Stripe — fallback do .env. ConfiguracaoSaas tem prioridade no StripeService.
     */
    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],

    /**
     * OnlyOffice Document Server
     */
    'onlyoffice' => [
        // S22: `env('X', 'default')` só usa o default quando a chave está
        // AUSENTE do .env — se ONLYOFFICE_SERVER_URL existir mas vazia
        // (`ONLYOFFICE_SERVER_URL=`), env() devolve '' mesmo assim. Isso faz
        // o front montar uma URL relativa (`/web-apps/apps/api/...`) que
        // resolve pra própria origem do SPA — e como o SPA tem fallback de
        // rota (serve index.html pra qualquer caminho não reconhecido), o
        // app acaba se auto-embutindo dentro do próprio editor/visualizador
        // OnlyOffice. O `?:` cobre tanto a chave ausente quanto vazia.
        'server_url'  => env('ONLYOFFICE_SERVER_URL') ?: 'http://localhost:8080',
        'backend_url' => env('ONLYOFFICE_BACKEND_URL', ''),
        'jwt_secret'  => env('ONLYOFFICE_JWT_SECRET', ''),
        'jwt_enabled' => env('ONLYOFFICE_JWT_ENABLED', 'true'),
    ],

];
