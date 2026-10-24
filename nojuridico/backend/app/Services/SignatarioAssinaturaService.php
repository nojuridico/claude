<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\Parte;
use App\Support\VariavelAssinatura;

/**
 * Monta a lista de signatarios sugerida a partir das partes vinculadas a um
 * documento -- usada pelo modal "Enviar para Assinatura Digital" (Arquivos)
 * pra pre-preencher nome/e-mail/telefone de cada parte, incluindo
 * AUTOMATICAMENTE o conjuge de uma parte quando o modelo do documento tem
 * ancora de conjuge pra ela ({{ASSINATURA_CONJUGE_PARTE_N}}/
 * {{RUBRICA_CONJUGE_PARTE_N}}) e a parte tem conjuge cadastrado (S23).
 *
 * O `papel` de cada linha ("PARTE_1", "CONJUGE_PARTE_1") e o que o DocuSign
 * usa pra achar a ancora de texto por QUEM a parte e, nao pela posicao na
 * lista enviada (ver DocuSignService::montarTabsSignatario()) -- por isso
 * ele precisa vir junto mesmo quando o conjuge nao tem e-mail cadastrado:
 * a linha do conjuge SEMPRE entra na lista quando a ancora existe (com
 * e-mail vazio se for o caso), pra nunca ser descartada em silencio -- quem
 * bloqueia o envio sem e-mail e a validacao de submissao do modal.
 *
 * I4 (revisao da Tarefa 1): quando o modelo tem ancora de conjuge pra uma
 * parte mas a PARTE NAO TEM conjuge cadastrado (cadastro faltando, nao
 * e-mail faltando), a linha tambem entra na lista -- como um placeholder
 * `pendente: true` (nome/e-mail vazios) -- em vez de ser omitida em
 * silencio. O modal exibe um aviso pedindo pra completar o cadastro ou
 * remover a linha, e o envio fica bloqueado enquanto ela estiver pendente e
 * vazia (ver ArquivosPage.tsx).
 *
 * Puramente funcional sobre relacoes JA carregadas em $documento (partes.parte
 * e modelo.campos) -- nao faz nenhuma query, pra ser testavel sem banco.
 */
class SignatarioAssinaturaService
{
    /**
     * @return array<int, array{papel:string,label:string,nome:string,email:string,telefone:string,origem:string,pendente:bool}>
     */
    public static function montar(Documento $documento): array
    {
        $partesLabels = $documento->modelo?->partes_labels ?? [];
        $campos = $documento->modelo?->campos ?? collect();

        $lista = [];
        foreach ($documento->partes as $documentoParte) {
            $parte = $documentoParte->parte;
            if (!$parte) continue;

            $papel = (string) $documentoParte->papel;
            $label = self::labelDaParte($papel, $partesLabels);
            $dados = self::dadosDaParte($parte);

            $lista[] = [
                'papel' => $papel,
                'label' => $label,
                'nome' => $dados['nome'],
                'email' => $dados['email'],
                'telefone' => $dados['telefone'],
                'origem' => 'parte',
                'pendente' => false,
            ];

            if (self::papelPrecisaConjuge($papel, $campos)) {
                if ($parte->conjuge) {
                    $lista[] = [
                        'papel' => "CONJUGE_{$papel}",
                        'label' => "Cônjuge de {$label}",
                        'nome' => $parte->conjuge_nome ?? '',
                        'email' => $parte->conjuge_email ?? '',
                        'telefone' => $parte->conjuge_telefone ?? '',
                        'origem' => 'conjuge',
                        'pendente' => false,
                    ];
                } else {
                    // I4: o modelo pede assinatura do conjuge desta parte,
                    // mas ela nao tem conjuge cadastrado -- nunca omite em
                    // silencio (mesmo principio do C1 pro anchorString):
                    // devolve um placeholder "pendente" pro modal avisar e
                    // pedir pra completar o cadastro (ou o usuario decidir
                    // remover a linha).
                    $lista[] = [
                        'papel' => "CONJUGE_{$papel}",
                        'label' => "Cônjuge de {$label}",
                        'nome' => '',
                        'email' => '',
                        'telefone' => '',
                        'origem' => 'conjuge',
                        'pendente' => true,
                    ];
                }
            }
        }

        return $lista;
    }

    /**
     * Mesma regra usada no front (ArquivosPage/GerarDocumentoPage): PJ assina
     * pelo representante legal (a empresa em si nao assina); PF usa os
     * proprios dados.
     */
    private static function dadosDaParte(Parte $parte): array
    {
        if ($parte->isPessoaJuridica()) {
            return [
                'nome' => $parte->representante_legal_nome ?: $parte->nome_fantasia ?: $parte->razao_social ?: '',
                'email' => $parte->email_representante ?: $parte->email ?: '',
                'telefone' => $parte->telefone_representante ?: $parte->telefone ?: '',
            ];
        }

        return [
            'nome' => $parte->nome_fantasia ?: $parte->razao_social ?: '',
            'email' => $parte->email ?: '',
            'telefone' => $parte->telefone ?: '',
        ];
    }

    private static function labelDaParte(string $papel, array $partesLabels): string
    {
        $label = trim((string) ($partesLabels[$papel] ?? ''));
        if ($label !== '') return $label;

        return str_starts_with($papel, 'PARTE_') ? 'Parte ' . substr($papel, 6) : $papel;
    }

    /**
     * Verdadeiro se algum campo do modelo for uma ancora de assinatura/rubrica
     * do CONJUGE exatamente dessa parte ({{ASSINATURA_CONJUGE_PARTE_N}} ou
     * {{RUBRICA_CONJUGE_PARTE_N}}, N = numero da parte extraido de $papel).
     *
     * @param iterable<int, \App\Models\ModeloCampo> $campos
     */
    private static function papelPrecisaConjuge(string $papel, iterable $campos): bool
    {
        if (!preg_match('/^PARTE_(\d+)$/', $papel, $m)) {
            return false;
        }
        $numeroParte = (int) $m[1];

        foreach ($campos as $campo) {
            $ancora = VariavelAssinatura::papelDaAncora($campo->variavel ?? '');
            if ($ancora !== null && $ancora['conjuge'] && $ancora['numero_parte'] === $numeroParte) {
                return true;
            }
        }

        return false;
    }
}
