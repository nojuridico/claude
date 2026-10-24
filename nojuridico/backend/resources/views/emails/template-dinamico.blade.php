{{--
    Wrapper puro: card + rodape. O cabecalho de marca vive dentro de cada
    template (EmailTemplate::TEMPLATES_PADRAO), nao aqui. Antes esta view
    imprimia uma faixa com o nome da EMPRESA CLIENTE, o que duplicava o
    cabecalho dos templates e dominava o e-mail com o nome do cliente em
    vez da identidade do produto.
--}}
<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $assunto }}</title>
</head>

<body
    style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f4f4f6; margin: 0; padding: 24px 16px;">
    <div
        style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 14px; box-shadow: 0 4px 14px rgba(11, 11, 15, 0.08); overflow: hidden;">
        {!! $corpo !!}

        @if(!empty($rodape))
            <div style="background-color: #fafafa; padding: 18px 28px; text-align: center; border-top: 1px solid #ececf0;">
                <p style="color: #9096a2; font-size: 11px; line-height: 1.6; margin: 0;">{!! $rodape !!}</p>
            </div>
        @endif
    </div>
</body>

</html>
