<?php

namespace App\Services\Certidoes;

use App\Models\Parte;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * D2 da spec de certidoes v2: identifica o TITULAR de uma certidao pelo
 * DOCUMENTO (CNPJ/CPF), nunca pelo nome livre -- e o nome livre so decide
 * quando nao ha documento nenhum para comparar.
 *
 * Por que documento e nao nome: a mesma empresa aparece em producao como
 * "…SPE LTDA CNPJ 12.081.176/0001-02", "…CNPJ 12.081.176/0000-00" (a IA
 * inventou o sufixo) e "…LTDA" sem CNPJ nenhum. Comparar nome exigiria
 * decidir se sao "a mesma string" apesar da pontuacao e do sufixo societario
 * variarem; comparar documento normalizado (só dígitos, raiz quando o
 * sufixo é invalido) resolve isso sem depender do nome bater.
 */
class TitularResolver
{
    /**
     * Sufixos societarios que nao fazem parte da identidade da empresa para
     * fins de comparacao -- "ACME LTDA" e "ACME" tem de casar. Ordenados do
     * jeito que sao removidos: um por vez, do FIM da string, repetindo (uma
     * razao social pode terminar em mais de um, ex. "... LTDA ME").
     */
    private const SUFIXOS_SOCIETARIOS = ['EIRELI', 'LTDA', 'S A', 'SA', 'S/A', 'EPP', 'ME'];

    /**
     * Resolve o titular pelo documento (preferencial) e, sem documento, pelo
     * nome normalizado -- ver D2. NAO tem efeito colateral: nunca cria nem
     * altera Parte (isso e `criarParte`, chamado so quando o chamador
     * decidir).
     *
     * `$tipoSugerido` nao esta na assinatura literal da spec ("resolver(
     * empresaId, nome, documento)"), mas foi necessario: o titular que a IA
     * devolve (D3) já vem com `tipo` (pj|pf) mesmo quando NENHUM documento
     * foi lido no papel -- e sem ele o resolvedor nao teria como saber se o
     * nome deve ser comparado contra Partes PF ou PJ, nem que tipo usar se
     * `criarParte` for chamado depois. So e usado quando o documento (por
     * ausencia ou formato invalido) nao decide o tipo por si.
     */
    public function resolver(int $empresaId, ?string $nome, ?string $documento, ?string $tipoSugerido = null): ResultadoTitular
    {
        $nomeLimpo = $this->limparNome($nome);
        $digitos = self::normalizarDocumento($documento);

        $tipo = null;
        $documentoNormalizado = null;
        $parte = null;
        $criterio = null;

        if (strlen($digitos) === 14) {
            // CNPJ com 14 digitos: tenta o CNPJ INTEIRO primeiro. Só cai pra
            // raiz se o DV for invalido (a IA completou um sufixo que nao
            // existe, ex. "/0000-00") ou se nao achar ninguem com o CNPJ
            // exato -- uma Parte antiga pode ter sido cadastrada só com a
            // raiz.
            $tipo = 'pj';
            $raiz = substr($digitos, 0, 8);

            if (self::cnpjValido($digitos)) {
                $documentoNormalizado = self::mascararCnpj($digitos);
                $parte = $this->buscarPorDocumentoExato($empresaId, 'pj', $digitos);
                if ($parte) {
                    $criterio = 'cnpj';
                }
            } else {
                $documentoNormalizado = self::mascararRaiz($raiz);
            }

            if ($parte === null) {
                $parte = $this->buscarPorRaiz($empresaId, $raiz);
                if ($parte) {
                    $criterio = 'raiz_cnpj';
                }
            }
        } elseif (strlen($digitos) === 11) {
            // CPF: só serve como identificador com DV valido. Invalido nao
            // vira "raiz de CPF" (nao existe tal coisa) -- vira SEM
            // documento, e o nome assume a comparacao.
            if (self::cpfValido($digitos)) {
                $tipo = 'pf';
                $documentoNormalizado = self::mascararCpf($digitos);
                $parte = $this->buscarPorDocumentoExato($empresaId, 'pf', $digitos);
                if ($parte) {
                    $criterio = 'cpf';
                }
            }
        } elseif (strlen($digitos) === 8) {
            // So a raiz foi lida no documento (certidao federal comum: 8
            // dígitos, sem filial) -- trata direto como raiz de CNPJ.
            $tipo = 'pj';
            $documentoNormalizado = self::mascararRaiz($digitos);
            $parte = $this->buscarPorRaiz($empresaId, $digitos);
            if ($parte) {
                $criterio = 'raiz_cnpj';
            }
        }

        if ($parte === null && $nomeLimpo !== '') {
            $tipoBusca = $tipo ?? $tipoSugerido;
            $encontrada = $this->buscarPorNome($empresaId, self::normalizarNome($nomeLimpo), $tipoBusca);
            if ($encontrada) {
                $parte = $encontrada;
                $criterio = 'nome';
                $tipo ??= $encontrada->tipo;
            }
        }

        $tipo ??= $tipoSugerido;

        return new ResultadoTitular($parte, $documentoNormalizado, $tipo, $nomeLimpo, $criterio);
    }

    /**
     * Cria a Parte para um titular que nao casou com nenhuma existente --
     * D2. Mesmo "completo" do cadastro manual (`ParteController::store`):
     * `ativo=true`, `status_cadastro='aprovada'` (nunca 'pendente', que e
     * exclusivo do link de cadastro externo). NAO dispara e-mail nem
     * notificacao -- so `Parte::create()`, sem observers no model (o unico
     * disparo de `ParteCadastradaMail` mora no controller do cadastro
     * externo, nao aqui).
     */
    public function criarParte(int $empresaId, ResultadoTitular $resultado): Parte
    {
        if ($resultado->tipo === null) {
            throw new \InvalidArgumentException(
                'Não é possível criar uma parte sem saber se é pessoa física ou jurídica.'
            );
        }

        $dados = [
            'empresa_id' => $empresaId,
            'tipo' => $resultado->tipo,
            'documento' => $resultado->documentoNormalizado,
            'ativo' => true,
            'status_cadastro' => 'aprovada',
        ];

        $nome = $resultado->nomeLimpo !== '' ? $resultado->nomeLimpo : null;

        // PF: `nome_fantasia` e o "Nome Completo" no cadastro de Partes.
        // PJ: `razao_social` e a razao social. Ver `Parte::nomeExibicao()`.
        if ($resultado->tipo === 'pf') {
            $dados['nome_fantasia'] = $nome;
        } else {
            $dados['razao_social'] = $nome;
        }

        return Parte::create($dados);
    }

    /**
     * Usado só pelo comando de backfill (D8): quando uma Parte já existe com
     * a RAIZ apenas e uma certidao seguinte traz o CNPJ COMPLETO e valido da
     * MESMA raiz, atualiza o documento da Parte para o completo -- a raiz
     * era so o que se sabia na hora.
     *
     * Nao mora dentro de `resolver()` de proposito: `resolver()` e chamado
     * tambem so pra PRE-VISUALIZAR uma analise de IA (antes de qualquer
     * certidao ser salva), e ali gravar no banco a cada preview seria efeito
     * colateral surpreendente. So o backfill, que e um comando explicito e
     * auditavel, faz essa gravacao.
     */
    public function atualizarDocumentoSeIncompleto(Parte $parte, ResultadoTitular $resultado): bool
    {
        if ($resultado->tipo !== 'pj' || $resultado->documentoNormalizado === null) {
            return false;
        }

        $digitosNovo = self::normalizarDocumento($resultado->documentoNormalizado);
        if (strlen($digitosNovo) !== 14 || !self::cnpjValido($digitosNovo)) {
            return false;
        }

        $digitosAtual = self::normalizarDocumento($parte->documento);
        if (strlen($digitosAtual) === 14) {
            return false; // já tem o CNPJ completo -- nada a fazer.
        }

        if (strlen($digitosAtual) < 8 || substr($digitosNovo, 0, 8) !== substr($digitosAtual, 0, 8)) {
            return false; // raiz diferente: nao e a mesma empresa.
        }

        $parte->update(['documento' => self::mascararCnpj($digitosNovo)]);

        return true;
    }

    /**
     * Usado so pelo backfill (mesmo motivo de `atualizarDocumentoSeIncompleto`):
     * parte criada a partir de uma certidao que trazia so o documento (ex.:
     * "CNPJ 47.792.810/0001-91") ganha o nome da primeira certidao que o traz.
     */
    public function completarNomeSeVazio(Parte $parte, ResultadoTitular $resultado): bool
    {
        if ($resultado->nomeLimpo === '') {
            return false;
        }

        $campo = $parte->tipo === 'pf' ? 'nome_fantasia' : 'razao_social';
        if (trim((string) $parte->{$campo}) !== '') {
            return false;
        }

        $parte->update([$campo => $resultado->nomeLimpo]);

        return true;
    }

    // ========== BUSCA ==========

    private function buscarPorDocumentoExato(int $empresaId, string $tipo, string $digitos): ?Parte
    {
        return Parte::where('empresa_id', $empresaId)
            ->where('tipo', $tipo)
            ->whereNotNull('documento')
            ->get()
            ->first(fn (Parte $p) => self::normalizarDocumento($p->documento) === $digitos);
    }

    /**
     * Entre os candidatos da MESMA raiz, prefere a matriz (filial "0001")
     * e, sem matriz entre eles, o menor id -- D2: "preferir matriz 0001,
     * depois o menor id".
     */
    private function buscarPorRaiz(int $empresaId, string $raiz): ?Parte
    {
        $candidatos = Parte::where('empresa_id', $empresaId)
            ->where('tipo', 'pj')
            ->whereNotNull('documento')
            ->get()
            ->filter(function (Parte $p) use ($raiz) {
                $digitos = self::normalizarDocumento($p->documento);
                return strlen($digitos) >= 8 && substr($digitos, 0, 8) === $raiz;
            });

        if ($candidatos->isEmpty()) {
            return null;
        }

        $matriz = $candidatos
            ->filter(fn (Parte $p) => self::ehMatriz($p->documento))
            ->sortBy('id')
            ->first();

        return $matriz ?? $candidatos->sortBy('id')->first();
    }

    private function buscarPorNome(int $empresaId, string $nomeNormalizado, ?string $tipo): ?Parte
    {
        if ($nomeNormalizado === '') {
            return null;
        }

        $query = Parte::where('empresa_id', $empresaId);
        if ($tipo !== null) {
            $query->where('tipo', $tipo);
        }

        return $query->get()
            ->filter(fn (Parte $p) => self::normalizarNome($p->razao_social) === $nomeNormalizado
                || self::normalizarNome($p->nome_fantasia) === $nomeNormalizado)
            ->sortBy('id')
            ->first();
    }

    private static function ehMatriz(?string $documento): bool
    {
        $digitos = self::normalizarDocumento($documento);
        return strlen($digitos) === 14 && substr($digitos, 8, 4) === '0001';
    }

    // ========== NORMALIZACAO / VALIDACAO ==========

    /** Só os dígitos -- mesmo padrão do resto do sistema (`SociedadeRequest::normalizarDocumento`). */
    public static function normalizarDocumento(?string $documento): string
    {
        return preg_replace('/\D/', '', (string) $documento) ?? '';
    }

    public static function mascararCnpj(string $digitos14): string
    {
        if (strlen($digitos14) !== 14) {
            return $digitos14;
        }

        return substr($digitos14, 0, 2) . '.' . substr($digitos14, 2, 3) . '.' . substr($digitos14, 5, 3)
            . '/' . substr($digitos14, 8, 4) . '-' . substr($digitos14, 12, 2);
    }

    public static function mascararRaiz(string $digitos8): string
    {
        if (strlen($digitos8) !== 8) {
            return $digitos8;
        }

        return substr($digitos8, 0, 2) . '.' . substr($digitos8, 2, 3) . '.' . substr($digitos8, 5, 3);
    }

    public static function mascararCpf(string $digitos11): string
    {
        if (strlen($digitos11) !== 11) {
            return $digitos11;
        }

        return substr($digitos11, 0, 3) . '.' . substr($digitos11, 3, 3) . '.' . substr($digitos11, 6, 3)
            . '-' . substr($digitos11, 9, 2);
    }

    /** Digito verificador de CNPJ de verdade -- rejeita o "/0000-00" e o "/0001-00" que a IA inventava. */
    public static function cnpjValido(string $cnpj): bool
    {
        if (strlen($cnpj) !== 14 || !ctype_digit($cnpj)) {
            return false;
        }
        if (preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false; // todos os digitos iguais nunca e um CNPJ real.
        }

        $calcularDv = function (string $base, array $pesos): int {
            $soma = 0;
            foreach ($pesos as $i => $peso) {
                $soma += ((int) $base[$i]) * $peso;
            }
            $resto = $soma % 11;
            return $resto < 2 ? 0 : 11 - $resto;
        };

        $pesos1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $dv1 = $calcularDv(substr($cnpj, 0, 12), $pesos1);

        $pesos2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $dv2 = $calcularDv(substr($cnpj, 0, 12) . $dv1, $pesos2);

        return (int) $cnpj[12] === $dv1 && (int) $cnpj[13] === $dv2;
    }

    public static function cpfValido(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || !ctype_digit($cpf)) {
            return false;
        }
        if (preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        $calcularDv = function (string $base, int $pesoInicial): int {
            $soma = 0;
            $peso = $pesoInicial;
            foreach (str_split($base) as $d) {
                $soma += ((int) $d) * $peso;
                $peso--;
            }
            $resto = $soma % 11;
            return $resto < 2 ? 0 : 11 - $resto;
        };

        $dv1 = $calcularDv(substr($cpf, 0, 9), 10);
        $dv2 = $calcularDv(substr($cpf, 0, 9) . $dv1, 11);

        return (int) $cpf[9] === $dv1 && (int) $cpf[10] === $dv2;
    }

    /** Nome/razao social bruto -- so trim e colapso de espaco, para exibir/gravar. */
    private function limparNome(?string $nome): string
    {
        if ($nome === null) {
            return '';
        }

        $limpo = trim((string) preg_replace('/\s+/u', ' ', $nome));

        return strcasecmp($limpo, 'null') === 0 ? '' : $limpo;
    }

    /**
     * Nome normalizado PARA COMPARACAO: sem acento, maiusculo, sem
     * pontuacao, sem sufixo societario no fim, espacos colapsados -- D2.
     */
    public static function normalizarNome(?string $nome): string
    {
        if ($nome === null || trim($nome) === '') {
            return '';
        }

        $limpo = Str::ascii($nome);
        $limpo = mb_strtoupper($limpo, 'UTF-8');
        $limpo = preg_replace('/[^A-Z0-9 ]+/', ' ', $limpo);
        $limpo = trim((string) preg_replace('/\s+/', ' ', $limpo));

        $mudou = true;
        while ($mudou) {
            $mudou = false;
            foreach (self::SUFIXOS_SOCIETARIOS as $sufixo) {
                $comEspaco = ' ' . $sufixo;
                if ($limpo !== $sufixo && str_ends_with($limpo, $comEspaco)) {
                    $limpo = trim(substr($limpo, 0, -strlen($comEspaco)));
                    $mudou = true;
                }
            }
        }

        return $limpo;
    }
}
