<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Database\Eloquent\Relations\Relation;
use App\Models\Empresa;
use App\Models\Documento;
use App\Models\Procuracao;
use App\Models\NotificacaoExtrajudicial;
use App\Observers\EmpresaObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fix para MySQL com utf8mb4 - "Specified key was too long"
        Schema::defaultStringLength(191);

        // Empresa nova nasce com os grupos preset. Sem isto, so as empresas
        // que existiam na migration os teriam.
        Empresa::observe(EmpresaObserver::class);

        // Morph map do vinculo polimorfico de tags (Ajustes 09/26 -- ver
        // App\Models\Tag e App\Models\Concerns\TemTags). Explicito de
        // proposito: sem ele, `taggable_type` gravaria o FQCN do model
        // (ex.: "App\\Models\\NotificacaoExtrajudicial") em cada linha, e um
        // namespace ou nome de classe renomeado no futuro invalidaria em
        // silencio todo vinculo ja gravado -- alem de ocupar mais espaco a
        // toa repetido em cada linha. Os apelidos ficam curtos e estaveis
        // mesmo se a classe mudar de lugar.
        Relation::morphMap([
            'documento' => Documento::class,
            'procuracao' => Procuracao::class,
            'notificacao_extrajudicial' => NotificacaoExtrajudicial::class,
        ]);

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(5)->by(strtolower((string) $request->input('email')) . '|' . $request->ip()),
        ]);

        RateLimiter::for('cadastro', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        RateLimiter::for('recuperacao-senha', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));

        RateLimiter::for('verificacao-email', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by($request->user()?->id ?: $request->ip()));

        // Exclusao de conta: destrutiva e irreversivel. Limite por usuario, nao
        // por IP — o alvo aqui e a conta, nao a origem da chamada.
        //
        // Baldes separados de proposito. Com um so, o pedido consumiria uma das
        // vagas e o throttle barraria antes das 5 tentativas de codigo, deixando
        // a queima do codigo inalcancavel — o limite frouxo mascararia o rigido.
        RateLimiter::for('exclusao-conta-solicitar', fn (Request $request) => Limit::perMinutes(10, 3)
            ->by('exclusao-solicitar|' . ($request->user()?->id ?: $request->ip())));

        // Folga sobre ExclusaoContaService::MAX_TENTATIVAS: quem manda o codigo
        // errado deve esbarrar na queima do codigo, nao no throttle.
        RateLimiter::for('exclusao-conta-confirmar', fn (Request $request) => Limit::perMinutes(10, 10)
            ->by('exclusao-confirmar|' . ($request->user()?->id ?: $request->ip())));

        // Cadastro externo de parte: rotas PUBLICAS, sem `auth:sanctum`, com o
        // token do link no lugar da sessao. Nao ha rede por baixo -- o
        // `bootstrap/app.php` nao registra `throttle:api` --, entao sem limiter
        // proprio estas rotas ficam sem limite nenhum, destoando das vizinhas
        // do mesmo arquivo de rotas.
        //
        // Os dois limiters seguem a MESMA divisao de baldes:
        //
        //   - por token, hasheado: e a parte, dona do link, o que se quer
        //     conter. O IP fica FORA desta chave. Composto ali, o limite
        //     valeria por par (token, IP), e quem ja tem o token contornaria o
        //     teto girando IP -- proxy ou VPN, exatamente o perfil de quem
        //     abusaria. O caso do IP corporativo compartilhado, que motivou a
        //     folga, e coberto pelo balde de IP isolado, sem essa brecha.
        //
        //   - por IP: teto absoluto, muito acima de qualquer uso legitimo, para
        //     o caso de muitos tokens partindo da mesma origem.
        //
        // O token vai sempre hasheado na chave: ele e a credencial do link e
        // nao pode ficar em texto claro no cache.

        // Formulario: leitura dos dados do link e gravacao do cadastro. Folga
        // bem maior que a do upload, porque sao chamadas baratas, sem arquivo,
        // e o cliente final recarrega a pagina e salva de novo mais de uma vez.
        RateLimiter::for('cadastro-parte', fn (Request $request) => [
            Limit::perMinutes(10, 180)->by('cadastro-parte-ip|' . $request->ip()),
            Limit::perMinutes(10, 60)->by('cadastro-parte|' . sha1((string) $request->route('token'))),
        ]);

        // Upload: aceita ate 4 arquivos de 100 MB. A contencao existente era so
        // o token com expiracao, a whitelist de MIME e o teto por arquivo --
        // nada impedia repetir o envio ate encher o disco.
        //
        // Calibrado com folga, e de proposito: sao 4 documentos no formulario,
        // e 100 MB numa conexao domestica falha e e reenviado. Throttle
        // apertado demais quebra cadastro legitimo, o que e pior do que o abuso
        // que ele previne.
        RateLimiter::for('cadastro-parte-upload', fn (Request $request) => [
            Limit::perMinutes(10, 60)->by('cadastro-parte-upload-ip|' . $request->ip()),
            Limit::perMinutes(10, 20)->by('cadastro-parte-upload|' . sha1((string) $request->route('token'))),
        ]);
    }
}
