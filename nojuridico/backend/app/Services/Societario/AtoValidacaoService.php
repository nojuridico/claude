<?php

namespace App\Services\Societario;

use App\Exceptions\DataRegistroFuturaException;
use App\Exceptions\DataRegistroRetroativaException;
use App\Exceptions\QuadroNaoFechaException;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AlteracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A validacao do ato registrado -- o NUCLEO do modulo (secao 15 da spec).
 *
 * ## O princípio
 *
 * A fonte oficial da situacao societaria e o ultimo ato REGISTRADO E VALIDADO.
 * Por isso **nada fora daqui** muda participacao, administracao ou versao
 * vigente a partir de um ato: o cadastro manual (T3) existe para a posicao
 * historica que ninguem registrou em ato, e o workflow (T4) nunca chega a
 * `concluido` sozinho. Quem conclui e este servico, e so depois de ter
 * aplicado tudo.
 *
 * ## Tudo ou nada
 *
 * A validacao inteira roda em UMA transacao, com `lockForUpdate` na sociedade.
 * Se qualquer passo falhar -- um quadro que nao fecha, uma data incoerente, a
 * invariante da versao vigente --, o banco volta ao estado anterior: nenhuma
 * linha nova, nenhuma encerrada, o ato continua `registrado` e nenhuma
 * alteracao fica marcada como aplicada. Meia validacao corromperia o livro
 * societario de um jeito que so um DBA desfaz.
 *
 * ## A ordem de aplicacao e fixa
 *
 * `AlteracaoSocietaria::ORDEM_APLICACAO`: identidade, endereco, objeto,
 * capital e so entao quadro e administracao -- o quadro depende do capital ja
 * atualizado (quotas e valor da participacao saem dele).
 *
 * ## Erros
 *
 * `RuntimeException` cuja MENSAGEM e o codigo (padrao de `QuadroService` e
 * `AtoWorkflowService`); o controller traduz para 422. As excecoes a regra sao
 * `QuadroNaoFechaException` (carrega a soma),
 * `DataRegistroRetroativaException` (carrega a data da versao vigente) e
 * `DataRegistroFuturaException` (carrega a data de hoje): as tres levam um dado
 * alem do codigo e por isso sao renderizadas pelo handler central.
 *
 * | codigo | quando |
 * |---|---|
 * | `ato_nao_registrado` | o ato nao esta em `registrado` |
 * | `data_registro_ausente` | `registrado` sem `data_registro` (status forcado) |
 * | `documento_registrado_ausente` | sem documento de papel `registrado` |
 * | `sociedade_inativa` | a sociedade nao esta `ativa` |
 * | `versao_base_desatualizada` | outro ato foi validado depois deste ser criado |
 * | `versao_vigente_duplicada` | invariante "uma vigente por sociedade" violada |
 */
class AtoValidacaoService
{
    /**
     * Valida o ato registrado: aplica as alteracoes, promove a versao e
     * conclui. Devolve a versao criada, ou null nos tipos que nao versionam.
     *
     * @throws RuntimeException com o codigo na mensagem (ver a tabela na classe)
     * @throws QuadroNaoFechaException quando o quadro resultante nao fecha em 100%
     * @throws DataRegistroRetroativaException quando o ato e anterior a versao vigente
     * @throws DataRegistroFuturaException quando a data de registro esta no futuro
     */
    public static function validar(AtoSocietario $ato, ?User $usuario = null): ?VersaoSocietaria
    {
        self::assertPreCondicoes($ato);

        return DB::transaction(function () use ($ato, $usuario) {
            // O lock serializa duas validacoes concorrentes na MESMA sociedade:
            // a segunda so le o quadro depois que a primeira terminou -- e ai
            // ve a versao nova e para em `versao_base_desatualizada`.
            $sociedade = $ato->sociedade()->lockForUpdate()->first();
            if (!$sociedade) {
                throw new RuntimeException('sociedade_inativa');
            }

            // O ato tambem entra travado. Duas validacoes simultaneas DO MESMO
            // ato passariam as duas pela pre-condicao (ambas leem `registrado`)
            // e, num tipo que nao versiona, a segunda nao seria barrada pela
            // versao base -- aplicaria tudo de novo. Aqui a segunda so le a
            // linha depois do commit da primeira, e ve `concluido`.
            $travado = AtoSocietario::whereKey($ato->id)->lockForUpdate()->first();
            if (!$travado || $travado->status !== AtoSocietario::STATUS_REGISTRADO) {
                throw new RuntimeException('ato_nao_registrado');
            }

            // Reconferida DENTRO do lock: entre a pre-condicao e a transacao
            // outra validacao pode ter promovido uma versao nova.
            self::assertVersaoBase($ato, $sociedade);

            $data = $ato->data_registro instanceof Carbon
                ? $ato->data_registro->copy()
                : Carbon::parse((string) $ato->data_registro);

            // ANTES de aplicar qualquer coisa: a data do ato tem de caber entre
            // o inicio da versao vigente e hoje.
            self::assertDataNaoFutura($data);
            self::assertDataNaoRetroativa($sociedade, $data);

            $aplicadas = [];

            foreach (AlteracaoSocietaria::ORDEM_APLICACAO as $tipo) {
                $alteracoes = $ato->alteracoes()->where('tipo', $tipo)->orderBy('id')->get();

                foreach ($alteracoes as $alteracao) {
                    // O snapshot do "antes" so e tirado se ninguem o informou
                    // no cadastro -- e a foto do que existia neste instante.
                    $alteracao->dados_antes ??= self::snapshot($sociedade, $tipo);

                    self::aplicar($sociedade, $alteracao, $ato, $data);

                    $alteracao->aplicada_em = now();
                    $alteracao->save();

                    $aplicadas[] = $tipo;
                }
            }

            self::conferirQuadro($sociedade, $ato);

            $versao = self::promoverVersao($sociedade, $ato, $usuario, $data);

            $ato->forceFill([
                'status' => AtoSocietario::STATUS_CONCLUIDO,
                'versao_resultante_id' => $versao?->id,
                'validado_por' => $usuario?->id,
                'validado_em' => now(),
            ])->save();

            AtoEvento::registrar(
                $ato,
                $usuario,
                AtoEvento::EVENTO_VALIDADO,
                AtoSocietario::STATUS_REGISTRADO,
                AtoSocietario::STATUS_CONCLUIDO,
                $versao
                    ? "Registro validado. Versão V{$versao->numero} passou a vigorar."
                    : 'Registro validado. O ato não altera o contrato social.',
                ['versao' => $versao ? (int) $versao->numero : null, 'alteracoes' => $aplicadas],
            );

            return $versao;
        });
    }

    // ------------------------------------------------------- pre-condicoes

    /**
     * O que precisa ser verdade ANTES de a transacao comecar.
     *
     * Sao as tres garantias da secao 15 -- ato registrado, documento que prova
     * o registro e sociedade ativa -- mais a versao base, que responde "este
     * ato ainda parte de onde ele achava que partia?".
     *
     * @throws RuntimeException
     */
    private static function assertPreCondicoes(AtoSocietario $ato): void
    {
        if ($ato->status !== AtoSocietario::STATUS_REGISTRADO) {
            throw new RuntimeException('ato_nao_registrado');
        }

        // Guarda do workflow, repetida aqui porque um status forcado (import,
        // console) chegaria sem data e datar o quadro com `null` seria pior.
        if (!$ato->data_registro) {
            throw new RuntimeException('data_registro_ausente');
        }

        if (!$ato->documentos()->doPapel(AtoDocumento::PAPEL_REGISTRADO)->exists()) {
            throw new RuntimeException('documento_registrado_ausente');
        }

        $sociedade = $ato->sociedade;

        if (!$sociedade || !$sociedade->estaAtiva()) {
            throw new RuntimeException('sociedade_inativa');
        }

        self::assertVersaoBase($ato, $sociedade);
    }

    /**
     * O ato so vale sobre a versao que ele viu nascer.
     *
     * Dois atos criados antes de qualquer validacao apontam para a mesma base;
     * validado o primeiro, o segundo passa a descrever um "antes" que ja nao
     * existe -- aplica-lo cegamente sobrescreveria o quadro recem-criado. Quem
     * decide o que fazer e a pessoa: refazer as alteracoes sobre a base nova.
     *
     * @throws RuntimeException `versao_base_desatualizada`
     */
    private static function assertVersaoBase(AtoSocietario $ato, Sociedade $sociedade): void
    {
        $vigente = $sociedade->versaoVigente();

        if ($ato->versao_base_id !== $vigente?->id) {
            throw new RuntimeException('versao_base_desatualizada');
        }
    }

    /**
     * A data do registro nao pode estar no futuro.
     *
     * Defesa em profundidade: `AtoRequest` ja recusa a data futura no
     * formulario, mas e aqui que ela vira `vigente_desde` e `data_inicio` --
     * e aqui e irreversivel. Um ato datado para frente faz a ficha (soma por
     * `status`) discordar de `posicao?data=hoje` (soma por datas) e tranca
     * todos os atos seguintes da sociedade em `data_registro_retroativa` ate a
     * data chegar.
     *
     * @throws DataRegistroFuturaException
     */
    private static function assertDataNaoFutura(Carbon $data): void
    {
        $hoje = Carbon::today();

        if ($data->copy()->startOfDay()->gt($hoje)) {
            throw new DataRegistroFuturaException($data->toDateString(), $hoje->toDateString());
        }
    }

    /**
     * A data do registro nao pode ser anterior ao inicio da versao vigente.
     *
     * `promoverVersao` fecha a vigente com `vigente_ate = data_registro` e abre
     * a nova com `vigente_desde = data_registro`. Sem esta guarda, um ato
     * datado para tras (ano digitado errado, ato antigo registrado tarde)
     * gravaria uma versao com `vigente_ate` ANTERIOR ao proprio `vigente_desde`
     * e uma versao nova comecando antes da que ela substitui -- historia
     * impossivel, e sem volta, porque ato validado nao se desfaz.
     *
     * Vale tambem para os tipos que NAO versionam: a data do ato nao pode ser
     * anterior a posicao vigente que ele pressupoe. Um ato que se diz posterior
     * a V2 mas e datado antes dela nao descreve a sociedade que existia.
     *
     * O caminho analogo no quadro ja era barrado por `data_fim_anterior`
     * (`QuadroService::encerrar`), mas so quando ha alteracao de quadro ou de
     * administracao -- uma alteracao so de razao social passava batido.
     *
     * @throws DataRegistroRetroativaException
     */
    private static function assertDataNaoRetroativa(Sociedade $sociedade, Carbon $data): void
    {
        $vigente = $sociedade->versaoVigente();

        if (!$vigente || !$vigente->vigente_desde) {
            return;
        }

        if ($data->copy()->startOfDay()->lt($vigente->vigente_desde->copy()->startOfDay())) {
            throw new DataRegistroRetroativaException(
                $vigente->vigente_desde->toDateString(),
                (int) $vigente->numero,
            );
        }
    }

    // ---------------------------------------------------------- aplicacao

    /**
     * Aplica UMA alteracao. Cada tipo tem o contrato de `dados_depois` fixado
     * na spec; `outro` e descritivo e nao aplica nada.
     */
    private static function aplicar(
        Sociedade $sociedade,
        AlteracaoSocietaria $alteracao,
        AtoSocietario $ato,
        Carbon $data
    ): void {
        $dados = $alteracao->dados_depois ?? [];

        match ($alteracao->tipo) {
            AlteracaoSocietaria::TIPO_RAZAO_SOCIAL,
            AlteracaoSocietaria::TIPO_NOME_FANTASIA,
            AlteracaoSocietaria::TIPO_ENDERECO => self::aplicarNaParte($sociedade, $alteracao->tipo, $dados),

            AlteracaoSocietaria::TIPO_OBJETO_SOCIAL,
            AlteracaoSocietaria::TIPO_CAPITAL => self::aplicarNaSociedade($sociedade, $alteracao->tipo, $dados),

            AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO => self::aplicarQuadro($sociedade, $dados, $ato, $data),
            AlteracaoSocietaria::TIPO_ADMINISTRACAO => self::aplicarAdministracao($sociedade, $dados, $ato, $data),

            // Hoje inalcancavel (o laco so percorre `ORDEM_APLICACAO`, e todos
            // os sete tipos dela estao acima). Existe para o dia em que alguem
            // acrescentar um tipo a `ORDEM_APLICACAO` sem escrever o aplicador:
            // sem o `throw`, a alteracao ganharia `aplicada_em` sem ter
            // aplicado nada -- mentira na trilha, e irreversivel. Melhor
            // quebrar no deploy do que corromper em silencio.
            default => throw new \LogicException(
                "Alteração societária do tipo \"{$alteracao->tipo}\" não tem aplicador."
            ),
        };
    }

    /**
     * Identidade e sede vivem na Parte PJ que a sociedade E -- fonte unica, sem
     * redigitacao (secao 2 das decisoes).
     *
     * @param array<string, mixed> $dados
     */
    private static function aplicarNaParte(Sociedade $sociedade, string $tipo, array $dados): void
    {
        $parte = $sociedade->parte;
        if (!$parte) {
            return;
        }

        foreach (self::camposDoTipo($tipo) as $campo) {
            if (array_key_exists($campo, $dados)) {
                $parte->{$campo} = $dados[$campo];
            }
        }

        $parte->save();
    }

    /** @param array<string, mixed> $dados */
    private static function aplicarNaSociedade(Sociedade $sociedade, string $tipo, array $dados): void
    {
        foreach (self::camposDoTipo($tipo) as $campo) {
            if (array_key_exists($campo, $dados)) {
                $sociedade->{$campo} = $dados[$campo];
            }
        }

        $sociedade->save();
    }

    /**
     * Troca o quadro inteiro: encerra TODOS os vigentes na data do registro e
     * cria a lista completa que `dados_depois` descreve.
     *
     * `dados_depois` e sempre a posicao COMPLETA depois do ato, nunca o delta
     * -- e assim que o contrato social e escrito ("passa o quadro a ser..."), e
     * e o que torna o resultado independente do que havia antes.
     *
     * @param array<string, mixed> $dados
     */
    private static function aplicarQuadro(Sociedade $sociedade, array $dados, AtoSocietario $ato, Carbon $data): void
    {
        foreach ($sociedade->participacoes()->vigentes()->get() as $vigente) {
            QuadroService::encerrar($vigente, $data, $ato);
        }

        foreach (($dados['participacoes'] ?? []) as $linha) {
            ParticipacaoSocietaria::create([
                'empresa_id' => $sociedade->empresa_id,
                'sociedade_id' => $sociedade->id,
                'socio_parte_id' => $linha['socio_parte_id'] ?? null,
                'percentual' => $linha['percentual'] ?? null,
                'quantidade_quotas' => $linha['quantidade_quotas'] ?? null,
                'valor_participacao' => $linha['valor_participacao'] ?? null,
                'data_inicio' => $data->toDateString(),
                'ato_origem_id' => $ato->id,
                'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
                'observacoes' => $linha['observacoes'] ?? null,
            ]);
        }
    }

    /**
     * Mesma logica do quadro para a administracao: a lista completa de quem
     * administra depois do ato. Quem sai ganha `ato_destituicao_id`; quem entra
     * (ou permanece, em linha nova) ganha `ato_nomeacao_id`.
     *
     * @param array<string, mixed> $dados
     */
    private static function aplicarAdministracao(Sociedade $sociedade, array $dados, AtoSocietario $ato, Carbon $data): void
    {
        foreach ($sociedade->administracoes()->vigentes()->get() as $vigente) {
            QuadroService::encerrar($vigente, $data, $ato);
        }

        foreach (($dados['administracoes'] ?? []) as $linha) {
            $indeterminado = array_key_exists('mandato_indeterminado', $linha)
                ? (bool) $linha['mandato_indeterminado']
                : true;

            AdministracaoSocietaria::create([
                'empresa_id' => $sociedade->empresa_id,
                'sociedade_id' => $sociedade->id,
                'pessoa_parte_id' => $linha['pessoa_parte_id'] ?? null,
                'cargo' => $linha['cargo'] ?? AdministracaoSocietaria::CARGO_ADMINISTRADOR,
                'cargo_descricao' => $linha['cargo_descricao'] ?? null,
                // Sem data de nomeacao propria, quem nomeou foi este ato.
                'data_nomeacao' => $linha['data_nomeacao'] ?? $data->toDateString(),
                'data_inicio' => $data->toDateString(),
                // Gravada como veio. Descartar a data de um mandato marcado
                // como indeterminado faria o ato dizer uma coisa e o livro
                // registrar outra; a incoerencia e recusada la atras, no
                // cadastro da alteracao (`CoerenciaMandato`), onde ainda da
                // para consertar.
                'data_fim' => $linha['data_fim'] ?? null,
                'mandato_indeterminado' => $indeterminado,
                'forma_representacao' => $linha['forma_representacao'] ?? null,
                'poderes' => $linha['poderes'] ?? null,
                'restricoes' => $linha['restricoes'] ?? null,
                'ato_nomeacao_id' => $ato->id,
                'status' => AdministracaoSocietaria::STATUS_VIGENTE,
            ]);
        }
    }

    // ----------------------------------------------------------- snapshot

    /**
     * A foto do "antes" de um tipo, no instante da validacao.
     *
     * `outro` nao tem estado anterior (e texto livre), entao devolve null e
     * `dados_antes` continua vazio em vez de guardar um objeto sem sentido.
     *
     * @return array<string, mixed>|null
     */
    private static function snapshot(Sociedade $sociedade, string $tipo): ?array
    {
        if ($tipo === AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO) {
            return [
                'participacoes' => $sociedade->participacoes()->vigentes()->get()
                    ->map(fn (ParticipacaoSocietaria $p) => [
                        'socio_parte_id' => $p->socio_parte_id,
                        'percentual' => $p->percentual,
                        'quantidade_quotas' => $p->quantidade_quotas,
                        'valor_participacao' => $p->valor_participacao,
                    ])->values()->all(),
            ];
        }

        if ($tipo === AlteracaoSocietaria::TIPO_ADMINISTRACAO) {
            return [
                'administracoes' => $sociedade->administracoes()->vigentes()->get()
                    ->map(fn (AdministracaoSocietaria $a) => [
                        'pessoa_parte_id' => $a->pessoa_parte_id,
                        'cargo' => $a->cargo,
                        'cargo_descricao' => $a->cargo_descricao,
                        'data_nomeacao' => $a->data_nomeacao?->toDateString(),
                        'mandato_indeterminado' => (bool) $a->mandato_indeterminado,
                        'data_fim' => $a->data_fim?->toDateString(),
                        'forma_representacao' => $a->forma_representacao,
                        'poderes' => $a->poderes,
                        'restricoes' => $a->restricoes,
                    ])->values()->all(),
            ];
        }

        $campos = self::camposDoTipo($tipo);
        if (empty($campos)) {
            return null;
        }

        $origem = in_array($tipo, [
            AlteracaoSocietaria::TIPO_RAZAO_SOCIAL,
            AlteracaoSocietaria::TIPO_NOME_FANTASIA,
            AlteracaoSocietaria::TIPO_ENDERECO,
        ], true) ? $sociedade->parte : $sociedade;

        $antes = [];
        foreach ($campos as $campo) {
            $antes[$campo] = $origem?->{$campo};
        }

        return $antes;
    }

    /**
     * Os campos que cada tipo escreve -- o contrato de `dados_depois` da spec,
     * em um lugar so: o aplicador e o snapshot leem a MESMA lista, entao a foto
     * do "antes" nunca fala de um campo que a aplicacao nao mexe.
     *
     * @return string[]
     */
    public static function camposDoTipo(string $tipo): array
    {
        return match ($tipo) {
            AlteracaoSocietaria::TIPO_RAZAO_SOCIAL => ['razao_social'],
            AlteracaoSocietaria::TIPO_NOME_FANTASIA => ['nome_fantasia'],
            AlteracaoSocietaria::TIPO_ENDERECO => [
                'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf',
            ],
            AlteracaoSocietaria::TIPO_OBJETO_SOCIAL => ['objeto_social'],
            AlteracaoSocietaria::TIPO_CAPITAL => [
                'capital_social', 'capital_integralizado', 'quantidade_quotas', 'valor_nominal',
            ],
            default => [],
        };
    }

    // ------------------------------------------------------- quadro e versao

    /**
     * O quadro resultante fecha em 100% (+-0,01)?
     *
     * A cobranca vale quando o ato mexeu no quadro OU quando a sociedade ja
     * tinha quadro -- concluir um ato deixando o livro em 80% seria assinar
     * embaixo de um erro. Sociedade sem nenhuma participacao (ata avulsa antes
     * de o quadro ser cadastrado) nao e barrada: nao ha quadro para fechar.
     *
     * @throws QuadroNaoFechaException
     */
    private static function conferirQuadro(Sociedade $sociedade, AtoSocietario $ato): void
    {
        $mexeuNoQuadro = $ato->alteracoes()
            ->where('tipo', AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO)
            ->exists();

        $temQuadro = $sociedade->participacoes()->vigentes()->exists();

        if (!$mexeuNoQuadro && !$temQuadro) {
            return;
        }

        $soma = QuadroService::somaVigente($sociedade);

        if (!QuadroService::fechaEm100($soma)) {
            throw new QuadroNaoFechaException($soma);
        }
    }

    /**
     * V(n) vira historica no dia do registro e V(n+1) nasce vigente.
     *
     * So os tipos que alteram o CONTRATO SOCIAL versionam
     * (`AtoSocietario::TIPOS_QUE_GERAM_VERSAO`); uma ata de aprovacao de contas
     * conclui sem criar versao, porque nao ha texto novo do contrato para
     * arquivar.
     *
     * @throws RuntimeException `versao_vigente_duplicada`
     */
    private static function promoverVersao(
        Sociedade $sociedade,
        AtoSocietario $ato,
        ?User $usuario,
        Carbon $data
    ): ?VersaoSocietaria {
        if (!$ato->geraVersao()) {
            return null;
        }

        // Uma a uma (e nao num UPDATE em massa) para a auditoria do model
        // enxergar a mudanca de situacao de cada versao.
        foreach ($sociedade->versoes()->vigentes()->get() as $anterior) {
            $anterior->situacao = VersaoSocietaria::SITUACAO_HISTORICA;
            $anterior->vigente_ate = $data->toDateString();
            $anterior->save();
        }

        $proximo = ((int) $sociedade->versoes()->max('numero')) + 1;

        $versao = VersaoSocietaria::create([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'numero' => $proximo,
            'ato_id' => $ato->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => $data->toDateString(),
            'vigente_ate' => null,
            'validada_por' => $usuario?->id,
            'validada_em' => now(),
        ]);

        // A invariante do dominio conferida DENTRO da transacao: o MySQL nao
        // tem indice unico parcial, entao quem garante "uma vigente por
        // sociedade" e esta recontagem -- se ela falhar, nada foi commitado.
        $vigentes = $sociedade->versoes()->vigentes()->count();
        if ($vigentes !== 1) {
            throw new RuntimeException('versao_vigente_duplicada');
        }

        return $versao;
    }

}
