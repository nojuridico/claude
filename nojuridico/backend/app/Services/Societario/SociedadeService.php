<?php

namespace App\Services\Societario;

use App\Http\Requests\Empresa\Societario\SociedadeRequest;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A regra que o controller de sociedades nao deveria carregar: resolver a
 * Parte PJ por CNPJ (vincular ou criar) e contar os indicadores da visao geral.
 *
 * O principio da fatia A: a sociedade E uma Parte. Identidade (razao social,
 * CNPJ, endereco, representante) vive na Parte -- fonte unica, sem
 * redigitacao -- e aqui fica so o societario.
 */
class SociedadeService
{
    /**
     * Cria a sociedade resolvendo a Parte PJ pelo CNPJ.
     *
     * CNPJ ja pertencente a uma Parte PJ da empresa: vincula a Parte existente
     * SEM alterar nenhum dado dela (quem edita Parte e o modulo de Partes --
     * criar uma sociedade nao e ocasiao para sobrescrever razao social ou
     * endereco de um cadastro que ja existia). CNPJ novo: cria a Parte junto,
     * com razao social obrigatoria.
     *
     * `$usuario` entra na assinatura porque a auditoria das fatias seguintes
     * (evento de criacao do ato de constituicao, T4) e por usuario; aqui o
     * trait `Auditable` ja resolve o autor sozinho pelo `auth()`.
     *
     * @param array{documento: string, razao_social?: string|null} $dados
     *
     * @throws RuntimeException com codigo `cnpj_ja_cadastrado` ou `razao_social_obrigatoria`
     */
    public static function criar(int $empresaId, array $dados, User $usuario): Sociedade
    {
        $digitos = SociedadeRequest::normalizarDocumento($dados['documento'] ?? null);

        return DB::transaction(function () use ($empresaId, $dados, $digitos) {
            $parte = self::acharParte($empresaId, $digitos);

            if ($parte) {
                // A Parte ja e uma sociedade: cadastrar de novo criaria uma
                // segunda ficha societaria para o mesmo CNPJ (o unique de
                // `parte_id` barraria, mas com erro de banco em vez de mensagem).
                if (Sociedade::where('parte_id', $parte->id)->exists()) {
                    throw new RuntimeException('cnpj_ja_cadastrado');
                }
            } else {
                if (empty($dados['razao_social'])) {
                    throw new RuntimeException('razao_social_obrigatoria');
                }

                $camposParte = array_intersect_key($dados, array_flip(SociedadeRequest::CAMPOS_DA_PARTE));
                $parte = Parte::create([
                    ...$camposParte,
                    'empresa_id' => $empresaId,
                    'tipo' => 'pj',
                    'documento' => $digitos,
                    'ativo' => true,
                ]);
            }

            $sociedade = Sociedade::create([
                ...array_intersect_key($dados, array_flip(SociedadeRequest::CAMPOS_DA_SOCIEDADE)),
                'empresa_id' => $empresaId,
                'parte_id' => $parte->id,
            ]);

            // `parte->wasRecentlyCreated` diz ao controller se a Parte nasceu
            // agora, sem inventar atributo que nao e coluna na sociedade.
            $sociedade->setRelation('parte', $parte);

            return $sociedade;
        });
    }

    /**
     * A Parte PJ da empresa com este CNPJ.
     *
     * Procura pelos digitos E pela mascara: o modulo grava normalizado, mas as
     * Partes cadastradas antes dele guardam `11.222.333/0001-81`. Comparar so
     * de um jeito criaria uma Parte duplicada para o mesmo CNPJ.
     */
    public static function acharParte(int $empresaId, string $digitos): ?Parte
    {
        if ($digitos === '') {
            return null;
        }

        return Parte::where('empresa_id', $empresaId)
            ->where('tipo', 'pj')
            ->whereIn('documento', array_unique([$digitos, SociedadeRequest::mascararDocumento($digitos)]))
            ->first();
    }

    /**
     * Indicadores da visao geral (§4.1 sem obrigacoes, que sao da fatia B).
     *
     * Socios e administradores contam PESSOAS distintas, nao registros: quem e
     * socio de tres sociedades da empresa e uma pessoa so.
     *
     * @return array{sociedades: int, socios: int, administradores: int, atos_em_andamento: int}
     */
    public static function indicadores(int $empresaId): array
    {
        return [
            'sociedades' => Sociedade::where('empresa_id', $empresaId)
                ->where('status', Sociedade::STATUS_ATIVA)
                ->count(),
            'socios' => ParticipacaoSocietaria::where('empresa_id', $empresaId)
                ->vigentes()
                ->distinct()
                ->count('socio_parte_id'),
            'administradores' => AdministracaoSocietaria::where('empresa_id', $empresaId)
                ->vigentes()
                ->distinct()
                ->count('pessoa_parte_id'),
            'atos_em_andamento' => AtoSocietario::where('empresa_id', $empresaId)
                ->emAndamento()
                ->count(),
        ];
    }
}
