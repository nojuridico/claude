<?php

namespace App\Services\Societario;

use App\Models\Parte;
use App\Models\Procuracao;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ParticipacaoSocietaria;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Os papeis societarios de uma pessoa -- DERIVADOS, nunca gravados.
 *
 * A base unica de pessoas do modulo (secao 7) e a tabela `partes`, que ja
 * existe. Nenhuma coluna diz "fulano e socio": isso e uma consulta as relacoes
 * VIGENTES. Encerrou a participacao, perdeu o chip de socio na mesma hora --
 * nao ha estado para sincronizar, nem como um cadastro divergir do quadro.
 *
 * As cinco fontes:
 *
 * | papel          | vem de |
 * |----------------|--------|
 * | socio          | participacao vigente em qualquer sociedade da empresa |
 * | administrador  | administracao vigente com cargo `administrador` ou `outro` |
 * | diretor        | cargo `diretor` ou `diretor_presidente` |
 * | conselheiro    | cargo `conselheiro` ou `presidente_conselho` |
 * | representante  | a propria Parte PJ tem `representante_legal_nome` |
 * | procurador     | cargo `procurador` OU outorgado em procuracao ativa |
 *
 * Atencao ao `representante`: o papel e DA PJ -- diz que ela tem representante
 * legal. A pessoa fisica nomeada no campo nao vira uma Parte por causa disso.
 */
class PapeisService
{
    public const PAPEL_SOCIO = 'socio';
    public const PAPEL_ADMINISTRADOR = 'administrador';
    public const PAPEL_DIRETOR = 'diretor';
    public const PAPEL_CONSELHEIRO = 'conselheiro';
    public const PAPEL_REPRESENTANTE = 'representante';
    public const PAPEL_PROCURADOR = 'procurador';

    /**
     * A ordem da saida e FIXA -- os chips da tela aparecem sempre na mesma
     * sequencia, independente de qual relacao foi cadastrada primeiro.
     */
    public const PAPEIS = [
        self::PAPEL_SOCIO,
        self::PAPEL_ADMINISTRADOR,
        self::PAPEL_DIRETOR,
        self::PAPEL_CONSELHEIRO,
        self::PAPEL_REPRESENTANTE,
        self::PAPEL_PROCURADOR,
    ];

    /**
     * Cargo da administracao -> papel. Sao sete cargos para quatro papeis: a
     * tela mostra "diretor", nao "diretor_presidente". `outro` (com descricao
     * livre) cai em administrador, o papel generico de quem administra.
     */
    public const PAPEL_POR_CARGO = [
        AdministracaoSocietaria::CARGO_ADMINISTRADOR => self::PAPEL_ADMINISTRADOR,
        AdministracaoSocietaria::CARGO_DIRETOR => self::PAPEL_DIRETOR,
        AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE => self::PAPEL_DIRETOR,
        AdministracaoSocietaria::CARGO_CONSELHEIRO => self::PAPEL_CONSELHEIRO,
        AdministracaoSocietaria::CARGO_PRESIDENTE_CONSELHO => self::PAPEL_CONSELHEIRO,
        AdministracaoSocietaria::CARGO_PROCURADOR => self::PAPEL_PROCURADOR,
        AdministracaoSocietaria::CARGO_OUTRO => self::PAPEL_ADMINISTRADOR,
    ];

    /**
     * Os papeis de UMA pessoa, na ordem de `PAPEIS` e sem repeticao.
     *
     * @return string[]
     */
    public static function papeis(Parte $parte): array
    {
        return static::mapa([$parte])[$parte->id]['papeis'] ?? [];
    }

    /**
     * As sociedades em que a pessoa esta VIGENTE hoje -- por participacao ou
     * por cargo. E a conta de `qtd_sociedades`: a mesma sociedade em que
     * alguem e socio E diretor conta uma vez.
     *
     * @return int[]
     */
    public static function sociedadesVigentes(Parte $parte): array
    {
        return static::mapa([$parte])[$parte->id]['sociedades'] ?? [];
    }

    /**
     * Papeis e sociedades de VARIAS pessoas em quatro consultas, quantas
     * pessoas forem -- a listagem de Pessoas nao pode perguntar por linha.
     *
     * @param iterable<Parte> $partes
     * @return array<int, array{papeis: string[], sociedades: int[]}>
     */
    public static function mapa(iterable $partes): array
    {
        /** @var Collection<int, Parte> $partes */
        $partes = ($partes instanceof Collection ? $partes : collect($partes))
            ->filter()
            ->keyBy('id');

        $resumo = [];
        foreach ($partes as $id => $parte) {
            $resumo[$id] = ['papeis' => [], 'sociedades' => []];
        }

        if ($partes->isEmpty()) {
            return $resumo;
        }

        $ids = $partes->keys()->all();
        // Toda Parte pertence a uma empresa; o escopo por `empresa_id` e
        // redundante com o id, e barato, e nao deixa passar registro alheio
        // caso algum dia uma FK aponte para fora do tenant.
        $empresaIds = $partes->pluck('empresa_id')->filter()->unique()->values()->all();

        foreach (static::participacoesVigentes($ids, $empresaIds) as $linha) {
            $resumo[$linha->socio_parte_id]['papeis'][] = self::PAPEL_SOCIO;
            $resumo[$linha->socio_parte_id]['sociedades'][] = (int) $linha->sociedade_id;
        }

        foreach (static::administracoesVigentes($ids, $empresaIds) as $linha) {
            $papel = self::PAPEL_POR_CARGO[$linha->cargo] ?? self::PAPEL_ADMINISTRADOR;
            $resumo[$linha->pessoa_parte_id]['papeis'][] = $papel;
            $resumo[$linha->pessoa_parte_id]['sociedades'][] = (int) $linha->sociedade_id;
        }

        foreach ($partes as $id => $parte) {
            if (static::temRepresentanteLegal($parte)) {
                $resumo[$id]['papeis'][] = self::PAPEL_REPRESENTANTE;
            }
        }

        foreach (static::outorgadosDeProcuracaoAtiva($ids, $empresaIds) as $parteId) {
            $resumo[(int) $parteId]['papeis'][] = self::PAPEL_PROCURADOR;
        }

        foreach ($resumo as $id => $dados) {
            $resumo[$id] = [
                'papeis' => static::ordenar($dados['papeis']),
                'sociedades' => array_values(array_unique($dados['sociedades'])),
            ];
        }

        return $resumo;
    }

    /**
     * Restringe uma consulta de `Parte` a quem tem o papel -- o filtro da
     * listagem. Mesma regra do `mapa`, escrita em SQL: se uma mudar, a outra
     * tem de mudar junto (o teste do filtro cobre os seis papeis).
     *
     * O `empresa_id` e obrigatorio e escopa TODA relacao consultada, igual ao
     * `mapa`. Nao e redundancia: `Procuracao` aceita hoje um outorgado de outra
     * empresa (`ProcuracaoController` valida so `exists:partes,id`), entao sem
     * este escopo o filtro traria uma pessoa que a listagem nao marca como
     * procuradora -- as duas copias da regra discordando em silencio. Nas
     * participacoes e administracoes a invariante e garantida a montante
     * (os controllers do quadro so aceitam Parte da mesma empresa), mas o
     * escopo fica ali tambem para a regra nao depender de promessa alheia.
     */
    public static function filtrar(Builder $query, string $papel, int $empresaId): Builder
    {
        return match ($papel) {
            self::PAPEL_SOCIO => $query->whereHas(
                'participacoes',
                fn (Builder $q) => $q->vigentes()->where('empresa_id', $empresaId)
            ),

            self::PAPEL_ADMINISTRADOR,
            self::PAPEL_DIRETOR,
            self::PAPEL_CONSELHEIRO => $query->whereHas(
                'administracoes',
                fn (Builder $q) => $q->vigentes()
                    ->where('empresa_id', $empresaId)
                    ->whereIn('cargo', static::cargosDoPapel($papel))
            ),

            // O papel e da PJ: ela tem um representante legal cadastrado.
            self::PAPEL_REPRESENTANTE => $query->where('tipo', 'pj')
                ->whereNotNull('representante_legal_nome')
                ->where('representante_legal_nome', '<>', ''),

            // Duas fontes independentes: o cargo na administracao e a
            // procuracao ativa do modulo de Procuracoes.
            self::PAPEL_PROCURADOR => $query->where(fn (Builder $q) => $q
                ->whereHas('administracoes', fn (Builder $a) => $a->vigentes()
                    ->where('empresa_id', $empresaId)
                    ->where('cargo', AdministracaoSocietaria::CARGO_PROCURADOR))
                ->orWhereHas('procuracoesRecebidas', fn (Builder $p) => $p
                    ->where('ativo', true)
                    ->where('empresa_id', $empresaId))),

            default => throw new InvalidArgumentException('papel_invalido'),
        };
    }

    public static function ehPapel(string $papel): bool
    {
        return in_array($papel, self::PAPEIS, true);
    }

    /**
     * Os cargos que produzem um papel.
     *
     * @return string[]
     */
    public static function cargosDoPapel(string $papel): array
    {
        return array_values(array_keys(self::PAPEL_POR_CARGO, $papel, true));
    }

    // ------------------------------------------------------------ internos

    private static function temRepresentanteLegal(Parte $parte): bool
    {
        return $parte->tipo === 'pj' && trim((string) $parte->representante_legal_nome) !== '';
    }

    private static function participacoesVigentes(array $ids, array $empresaIds): Collection
    {
        return ParticipacaoSocietaria::query()
            ->vigentes()
            ->whereIn('socio_parte_id', $ids)
            ->whereIn('empresa_id', $empresaIds)
            ->get(['socio_parte_id', 'sociedade_id']);
    }

    private static function administracoesVigentes(array $ids, array $empresaIds): Collection
    {
        return AdministracaoSocietaria::query()
            ->vigentes()
            ->whereIn('pessoa_parte_id', $ids)
            ->whereIn('empresa_id', $empresaIds)
            ->get(['pessoa_parte_id', 'sociedade_id', 'cargo']);
    }

    private static function outorgadosDeProcuracaoAtiva(array $ids, array $empresaIds): Collection
    {
        return Procuracao::query()
            ->where('ativo', true)
            ->whereIn('parte_outorgado_id', $ids)
            ->whereIn('empresa_id', $empresaIds)
            ->distinct()
            ->pluck('parte_outorgado_id');
    }

    /**
     * @param string[] $papeis
     * @return string[]
     */
    private static function ordenar(array $papeis): array
    {
        return array_values(array_filter(
            self::PAPEIS,
            fn (string $papel) => in_array($papel, $papeis, true)
        ));
    }
}
