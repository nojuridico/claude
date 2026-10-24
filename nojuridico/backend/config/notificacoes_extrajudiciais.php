<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Data de corte dos avisos
    |--------------------------------------------------------------------------
    |
    | O modulo de notificacao extrajudicial entrou no ar sobre uma base que ja
    | existia: envios GreenSign de semanas atras, com entregas e aberturas que
    | o banco nunca soube. Na primeira madrugada depois do deploy o cron
    | detecta TODAS elas pela primeira vez, o backfill acende os prazos que ja
    | venceram e o digest das 08:00 empacota tudo -- o usuario acorda com
    | dezenas de avisos sobre o que ja sabe e o sino perde a credibilidade no
    | primeiro dia.
    |
    | O corte separa "aconteceu agora" de "aconteceu ha seis semanas": o
    | estado continua sendo alinhado normalmente pelo sync (status tecnico,
    | data_limite e a trilha de eventos), mas acontecimento ANTERIOR a esta
    | data nao vira aviso no sino. Do dia seguinte em diante, tudo avisa.
    |
    | E uma data, nao uma janela deslizante, de proposito: janela silenciaria
    | de novo a cada vez que a sincronizacao ficasse alguns dias fora do ar --
    | perderia evento real. O corte cobra o preco uma vez so, no deploy.
    |
    | Deve ser a data em que o modulo sobe. `NOTIF_EXTRA_AVISOS_A_PARTIR_DE`
    | no .env reposiciona o corte se o deploy escorregar; vazio desliga o
    | corte (tudo avisa, o comportamento que gerou o backlog).
    |
    */

    'avisos_a_partir_de' => env('NOTIF_EXTRA_AVISOS_A_PARTIR_DE', '2026-09-09'),

];
