<?php

namespace App\Services\Societario;

use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoChecklistItem;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * As regras da obrigacao societaria, longe do HTTP.
 *
 * Existe porque a obrigacao tem DOIS criadores: a tela (tarefa 2) e o motor de
 * geracao (tarefa 3, `origem = regra`). As duas portas precisam aplicar o mesmo
 * template de checklist, gravar o mesmo evento e respeitar as mesmas guardas --
 * se o motor tivesse um caminho proprio, a obrigacao gerada nasceria diferente
 * da criada a mao no dia em que uma das duas mudasse.
 *
 * Os erros saem como `RuntimeException` com um codigo curto na mensagem; quem
 * traduz para 422 com texto ao usuario e o controller (mesmo desenho de
 * `AtoWorkflowService`).
 */
class ObrigacaoService
{
    /** Tamanho minimo de um motivo (cancelamento, conclusao forcada). */
    public const MOTIVO_MINIMO = 5;

    /**
     * O que o chamador pode definir na criacao. `origem`, `status` e a trilha
     * NAO entram: origem e parametro proprio, status nasce sempre `pendente` e
     * a trilha e efeito das acoes, nunca entrada.
     */
    public const CAMPOS_CRIACAO = [
        'tipo',
        'titulo',
        'descricao',
        'data_limite',
        'responsavel_id',
        'recorrencia',
        'competencia',
        'regra_origem_id',
        'administracao_id',
        'ato_id',
        'alertas_dias',
    ];

    /** O que o PUT alcanca. `responsavel_id` tem rota propria, mas cabe aqui. */
    public const CAMPOS_EDICAO = [
        'tipo',
        'titulo',
        'descricao',
        'data_limite',
        'recorrencia',
        'alertas_dias',
    ];

    // ------------------------------------------------------------- criacao

    /**
     * Cria a obrigacao, aplica o checklist e abre a trilha.
     *
     * O checklist vem do template do tipo (`config('societario.checklists')`)
     * a menos que o payload traga o seu proprio -- e a partir da o template
     * nao volta a ser consultado: a lista pertence a obrigacao.
     *
     * @param array<string, mixed> $dados
     */
    public static function criar(
        Sociedade $sociedade,
        array $dados,
        User $usuario,
        string $origem = ObrigacaoSocietaria::ORIGEM_MANUAL
    ): ObrigacaoSocietaria {
        if (array_key_exists('responsavel_id', $dados) && $dados['responsavel_id'] !== null) {
            self::garantirVinculoComAEmpresa((int) $sociedade->empresa_id, (int) $dados['responsavel_id']);
        }

        $campos = array_intersect_key($dados, array_flip(self::CAMPOS_CRIACAO));
        $campos['alertas_dias'] = self::normalizarAlertas($campos['alertas_dias'] ?? null);

        return DB::transaction(function () use ($sociedade, $campos, $dados, $usuario, $origem) {
            $obrigacao = ObrigacaoSocietaria::create([
                ...$campos,
                'empresa_id' => $sociedade->empresa_id,
                'sociedade_id' => $sociedade->id,
                'status' => ObrigacaoSocietaria::STATUS_PENDENTE,
                'origem' => $origem,
            ]);

            self::aplicarChecklist(
                $obrigacao,
                array_key_exists('checklist', $dados) ? $dados['checklist'] : null
            );

            $obrigacao->registrarEvento(
                ObrigacaoEvento::EVENTO_CRIADA,
                $usuario,
                "Obrigação \"{$obrigacao->titulo}\" criada.",
                [
                    'origem' => $origem,
                    'tipo' => $obrigacao->tipo,
                    'competencia' => $obrigacao->competencia,
                    'data_limite' => $obrigacao->data_limite?->toDateString(),
                ],
            );

            return $obrigacao;
        });
    }

    /**
     * Os passos do tipo, na ordem em que o config os declara.
     *
     * `personalizada` devolve lista vazia de proposito: obrigacao livre nasce
     * sem passos porque quem a criou e quem define quais sao.
     *
     * @return string[]
     */
    public static function templateDoChecklist(?string $tipo): array
    {
        $templates = config('societario.checklists', []);

        return array_values(array_filter(
            (array) ($templates[$tipo] ?? []),
            fn ($descricao) => is_string($descricao) && trim($descricao) !== ''
        ));
    }

    /**
     * Grava a lista inicial: a do payload, se veio; senao a do template.
     *
     * `$descricoes = []` (lista vazia explicita) e "sem checklist", nao "usa o
     * template" -- por isso o chamador passa `null` quando o campo nem existe.
     *
     * @param string[]|null $descricoes
     */
    private static function aplicarChecklist(ObrigacaoSocietaria $obrigacao, ?array $descricoes): void
    {
        $descricoes ??= self::templateDoChecklist($obrigacao->tipo);

        $ordem = 0;
        foreach ($descricoes as $descricao) {
            $descricao = trim((string) $descricao);
            if ($descricao === '') {
                continue;
            }

            $ordem++;
            ObrigacaoChecklistItem::create([
                'empresa_id' => $obrigacao->empresa_id,
                'obrigacao_id' => $obrigacao->id,
                'ordem' => $ordem,
                'descricao' => $descricao,
                'concluido' => false,
            ]);
        }
    }

    // -------------------------------------------------------------- edicao

    /**
     * Edicao descritiva. Nao passa por aqui nada que mude estado: status,
     * conclusao, cancelamento e responsavel tem cada um a sua porta.
     *
     * @param array<string, mixed> $dados
     */
    public static function atualizar(ObrigacaoSocietaria $obrigacao, array $dados, User $usuario): ObrigacaoSocietaria
    {
        $campos = array_intersect_key($dados, array_flip(self::CAMPOS_EDICAO));

        if (array_key_exists('alertas_dias', $campos)) {
            $campos['alertas_dias'] = self::normalizarAlertas($campos['alertas_dias']);
        }

        // Trocar o tipo de uma obrigacao do motor quebraria a chave de
        // idempotencia `(sociedade, tipo, competencia)`: a competencia
        // continuaria gerada, mas sob outro tipo -- e o proximo passe do motor
        // recriaria a original como se nunca tivesse existido.
        if (array_key_exists('tipo', $campos)
            && $campos['tipo'] !== $obrigacao->tipo
            && $obrigacao->origem === ObrigacaoSocietaria::ORIGEM_REGRA) {
            throw new RuntimeException('tipo_imutavel');
        }

        $mudancas = [];
        foreach ($campos as $campo => $valor) {
            $antes = $campo === 'data_limite'
                ? $obrigacao->data_limite?->toDateString()
                : $obrigacao->{$campo};

            $obrigacao->{$campo} = $valor;

            $depois = $campo === 'data_limite'
                ? $obrigacao->data_limite?->toDateString()
                : $obrigacao->{$campo};

            if ($antes !== $depois) {
                $mudancas[$campo] = ['de' => $antes, 'para' => $depois];
            }
        }

        if ($mudancas === []) {
            return $obrigacao;
        }

        $obrigacao->save();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_ATUALIZADA,
            $usuario,
            'Obrigação atualizada.',
            ['campos' => $mudancas],
        );

        return $obrigacao;
    }

    // -------------------------------------------------------------- status

    /**
     * Anda entre os dois estados ABERTOS. `concluida` e `cancelada` nao entram
     * por aqui: um exige checklist (ou motivo) e o outro exige motivo, e as
     * duas gravam trilha propria.
     */
    public static function alterarStatus(ObrigacaoSocietaria $obrigacao, User $usuario, string $para): ObrigacaoSocietaria
    {
        if (! in_array($para, ObrigacaoSocietaria::STATUS_ABERTOS, true)) {
            throw new RuntimeException('status_invalido');
        }

        self::garantirAberta($obrigacao);

        $de = $obrigacao->status;
        if ($de === $para) {
            return $obrigacao;
        }

        $obrigacao->status = $para;
        $obrigacao->save();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_STATUS_ALTERADO,
            $usuario,
            "Status alterado de \"{$de}\" para \"{$para}\".",
            ['de' => $de, 'para' => $para],
        );

        return $obrigacao;
    }

    /**
     * Conclui a obrigacao.
     *
     * Checklist pendente barra a conclusao: a lista existe justamente para
     * dizer o que falta. `forcar` e a saida de emergencia -- e ela cobra
     * motivo, porque um passo pulado sem explicacao vira divida invisivel na
     * proxima auditoria.
     *
     * `$ato` e o ato que CUMPRIU a obrigacao; ele tem de ser da mesma
     * sociedade, senao a trilha da sociedade A passaria a apontar para um
     * documento da sociedade B.
     */
    public static function concluir(
        ObrigacaoSocietaria $obrigacao,
        User $usuario,
        ?AtoSocietario $ato = null,
        bool $forcar = false,
        ?string $motivo = null
    ): ObrigacaoSocietaria {
        self::garantirAberta($obrigacao);

        if ($ato && (int) $ato->sociedade_id !== (int) $obrigacao->sociedade_id) {
            throw new RuntimeException('ato_de_outra_sociedade');
        }

        $pendentes = $obrigacao->checklist()->where('concluido', false)->count();

        if ($pendentes > 0 && ! $forcar) {
            throw new RuntimeException('checklist_pendente');
        }

        $motivo = self::motivoValido($motivo);
        if ($forcar && $motivo === null) {
            throw new RuntimeException('motivo_obrigatorio');
        }

        return DB::transaction(function () use ($obrigacao, $usuario, $ato, $forcar, $motivo, $pendentes) {
            $obrigacao->status = ObrigacaoSocietaria::STATUS_CONCLUIDA;
            $obrigacao->concluida_em = now();
            $obrigacao->concluida_por = $usuario->id;

            if ($ato) {
                $obrigacao->ato_id = $ato->id;
            }

            $obrigacao->save();

            if ($ato) {
                $obrigacao->registrarEvento(
                    ObrigacaoEvento::EVENTO_ATO_VINCULADO,
                    $usuario,
                    "Ato {$ato->numero} vinculado à obrigação.",
                    ['ato_id' => $ato->id, 'numero' => $ato->numero],
                );
            }

            $obrigacao->registrarEvento(
                ObrigacaoEvento::EVENTO_CONCLUIDA,
                $usuario,
                $forcar
                    ? 'Obrigação concluída com itens pendentes no checklist.'
                    : 'Obrigação concluída.',
                [
                    'forcada' => $forcar,
                    'motivo' => $motivo,
                    'itens_pendentes' => $pendentes,
                    'ato_id' => $ato?->id,
                ],
            );

            return $obrigacao;
        });
    }

    /** Cancela com motivo obrigatorio -- a trilha guarda quem, quando e por que. */
    public static function cancelar(ObrigacaoSocietaria $obrigacao, User $usuario, string $motivo): ObrigacaoSocietaria
    {
        self::garantirAberta($obrigacao);

        $motivo = self::motivoValido($motivo);
        if ($motivo === null) {
            throw new RuntimeException('motivo_obrigatorio');
        }

        $obrigacao->status = ObrigacaoSocietaria::STATUS_CANCELADA;
        $obrigacao->cancelada_em = now();
        $obrigacao->cancelada_por = $usuario->id;
        $obrigacao->motivo_cancelamento = $motivo;
        $obrigacao->save();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_CANCELADA,
            $usuario,
            'Obrigação cancelada.',
            ['motivo' => $motivo],
        );

        return $obrigacao;
    }

    /**
     * Troca (ou tira) o responsavel. E a UNICA escrita que uma obrigacao
     * encerrada ainda aceita: quem responde por um assunto muda com o
     * organograma da empresa, inclusive depois de o prazo ter passado.
     */
    public static function atribuirResponsavel(
        ObrigacaoSocietaria $obrigacao,
        User $usuario,
        ?int $responsavelId
    ): ObrigacaoSocietaria {
        if ($responsavelId !== null) {
            self::garantirVinculoComAEmpresa((int) $obrigacao->empresa_id, $responsavelId);
        }

        $de = $obrigacao->responsavel_id === null ? null : (int) $obrigacao->responsavel_id;
        if ($de === $responsavelId) {
            return $obrigacao;
        }

        $obrigacao->responsavel_id = $responsavelId;
        $obrigacao->save();

        $obrigacao->registrarEvento(
            ObrigacaoEvento::EVENTO_RESPONSAVEL_ALTERADO,
            $usuario,
            $responsavelId === null
                ? 'Responsável removido da obrigação.'
                : 'Responsável da obrigação alterado.',
            ['de' => $de, 'para' => $responsavelId],
        );

        return $obrigacao;
    }

    // ------------------------------------------------------------- guardas

    /** Concluida ou cancelada nao recebe mais acao de estado (criterio 8). */
    private static function garantirAberta(ObrigacaoSocietaria $obrigacao): void
    {
        if (! $obrigacao->estaAberta()) {
            throw new RuntimeException('obrigacao_encerrada');
        }
    }

    /**
     * O responsavel tem de ser usuario ATIVO da empresa da obrigacao -- senao
     * a obrigacao ficaria cobrada de alguem que nem enxerga a empresa.
     */
    private static function garantirVinculoComAEmpresa(int $empresaId, int $userId): void
    {
        $vinculado = UserEmpresa::where('empresa_id', $empresaId)
            ->where('user_id', $userId)
            ->where('ativo', true)
            ->exists();

        if (! $vinculado) {
            throw new RuntimeException('responsavel_invalido');
        }
    }

    /** O motivo aparado; null quando nao chega ao minimo exigido. */
    private static function motivoValido(?string $motivo): ?string
    {
        $motivo = trim((string) $motivo);

        return mb_strlen($motivo) >= self::MOTIVO_MINIMO ? $motivo : null;
    }

    /**
     * Lista vazia vira `null`: `[]` e indistinguivel de "sem override" para
     * `alertasEfetivos()`, e gravar `[]` acreditando que desliga os alertas
     * seria uma expectativa silenciosamente frustrada (achado da tarefa 1).
     *
     * @return int[]|null
     */
    private static function normalizarAlertas(mixed $alertas): ?array
    {
        if (empty($alertas)) {
            return null;
        }

        $normalizados = RegraSocietaria::normalizarAlertas($alertas);

        return $normalizados === [] ? null : $normalizados;
    }
}
