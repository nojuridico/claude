<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'NoJurídico')</title>
</head>

<body
    style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f5f5; margin: 0; padding: 20px;">
    <div
        style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1); overflow: hidden;">

        <!-- Header com gradiente roxo/índigo -->
        <div
            style="background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); color: white; padding: 30px; text-align: center;">
            <h1 style="margin: 0; font-size: 24px; font-weight: 700;">@yield('header', '📧 NoJurídico')</h1>
        </div>

        <!-- Conteúdo -->
        <div style="padding: 30px;">
            @yield('content')
        </div>

        <!-- Footer -->
        <div style="background-color: #f9fafb; padding: 20px; text-align: center; border-top: 1px solid #e5e7eb;">
            <p style="color: #9ca3af; font-size: 12px; margin: 0;">Este é um e-mail automático. Por favor, não responda.
            </p>
            <p style="color: #9ca3af; font-size: 12px; margin: 5px 0 0 0;">&copy; {{ date('Y') }}
                {{ $nomeSistema ?? 'NoJurídico' }}. Todos os direitos reservados.</p>
        </div>
    </div>
</body>

</html>