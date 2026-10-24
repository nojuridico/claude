<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Avisos do dia — {{ $nomeEmpresa }}</title>
</head>
<body style="font-family: Arial, sans-serif; background:#f3f4f6; margin:0; padding:24px;">
    <div style="max-width:640px; margin:0 auto; background:#fff; border-radius:12px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.06);">
        {!! $corpo !!}

        @if(!empty($rodape))
            <div style="background:#f9fafb; padding:14px 24px; font-size:11px; color:#9ca3af; text-align:center;">
                {!! $rodape !!}
            </div>
        @endif
    </div>
</body>
</html>
