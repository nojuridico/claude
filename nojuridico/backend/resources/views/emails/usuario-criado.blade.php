<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Seu acesso foi criado</title>
</head>

<body
    style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f5f5; margin: 0; padding: 20px;">
    <div
        style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1); overflow: hidden;">

        <!-- Header -->
        <div
            style="background-color: #0A05A1; background-image: linear-gradient(135deg, #0A05A1 0%, #453efe 100%); color: white; padding: 30px; text-align: center;">
            <h1 style="margin: 0; font-size: 24px; font-weight: 700;">✨ Bem-vindo ao NoJurídico!</h1>
        </div>

        <!-- Conteúdo -->
        <div style="padding: 30px;">
            <h2 style="color: #1f2937; margin-top: 0; font-size: 20px;">Olá, {{ $nomeUsuario }}!</h2>

            @if($nomeEmpresa)
                <p style="color: #4b5563; line-height: 1.6; font-size: 15px;">
                    Seu acesso ao sistema foi criado com sucesso para a empresa <strong
                        style="color: #0A05A1;">{{ $nomeEmpresa }}</strong>.
                </p>
            @else
                <p style="color: #4b5563; line-height: 1.6; font-size: 15px;">
                    Seu acesso ao sistema foi criado com sucesso.
                </p>
            @endif

            <p style="color: #4b5563; line-height: 1.6; font-size: 15px;">Utilize as credenciais abaixo para acessar o
                sistema:</p>

            <!-- Caixa de credenciais -->
            <div
                style="background-color: #f3f4f6; border-radius: 8px; padding: 20px; margin: 20px 0; border-left: 4px solid #0A05A1;">
                <table style="width: 100%;">
                    <tr>
                        <td style="padding: 8px 0; color: #6b7280; font-size: 14px; width: 80px;">
                            <strong>E-mail:</strong>
                        </td>
                        <td style="padding: 8px 0;">
                            <span
                                style="font-family: monospace; background-color: #e5e7eb; padding: 4px 10px; border-radius: 4px; color: #374151; font-size: 14px;">{{ $email }}</span>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 8px 0; color: #6b7280; font-size: 14px;"><strong>Senha:</strong></td>
                        <td style="padding: 8px 0;">
                            <span
                                style="font-family: monospace; background-color: #e5e7eb; padding: 4px 10px; border-radius: 4px; color: #374151; font-size: 14px;">{{ $senha }}</span>
                        </td>
                    </tr>
                </table>
            </div>

            <!-- Aviso de segurança -->
            <div
                style="background-color: #fff7ed; border-left: 4px solid #f97316; padding: 15px; margin: 20px 0; border-radius: 0 8px 8px 0;">
                <p style="color: #9a3412; margin: 0; font-size: 14px;">
                    <strong>⚠️ Importante:</strong> Por questões de segurança, recomendamos que você altere sua senha no
                    primeiro acesso.
                </p>
            </div>

            <p style="color: #4b5563; line-height: 1.6; font-size: 15px;">Clique no botão abaixo para acessar o sistema:
            </p>

            <!-- Botão de acesso -->
            <div style="text-align: center; margin-top: 25px;">
                <a href="{{ config('app.url') }}"
                    style="display: inline-block; background-color: #0A05A1; background-image: linear-gradient(135deg, #0A05A1 0%, #453efe 100%); color: white; text-decoration: none; padding: 14px 35px; border-radius: 8px; font-weight: 600; font-size: 15px;">
                    Acessar o Sistema
                </a>
            </div>
        </div>

        <!-- Footer -->
        <div style="background-color: #f9fafb; padding: 20px; text-align: center; border-top: 1px solid #e5e7eb;">
            <p style="color: #9ca3af; font-size: 12px; margin: 0;">Este é um e-mail automático. Por favor, não responda.
            </p>
            <p style="color: #9ca3af; font-size: 12px; margin: 5px 0 0 0;">&copy; {{ date('Y') }} NoJurídico. Todos os
                direitos reservados.</p>
        </div>
    </div>
</body>

</html>