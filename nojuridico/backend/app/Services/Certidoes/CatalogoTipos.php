<?php

namespace App\Services\Certidoes;

use App\Models\CertidaoCategoria;

/**
 * C1 da spec de certidoes v3: o catalogo PADRAO de tipos de certidao do
 * escritorio, e o semeador idempotente que garante que uma empresa tenha
 * esses tipos em `certidao_categorias`.
 *
 * Chamado de dois lugares (ver a spec):
 * (a) uma migration de dados, para toda empresa que ja tem certidoes;
 * (b) sob demanda (`garantirSeVazio`), quando uma empresa sem NENHUM tipo
 *     cadastrado acessa painel/dossie/tipos -- para uma empresa nova nao
 *     ficar com o catalogo vazio so porque a migration rodou antes dela
 *     existir.
 *
 * Cada palavra-chave e um "grupo" (lista de substrings normalizados que
 * precisam TODOS aparecer no nome da certidao -- ver `ClassificadorTipo`).
 * Um tipo pode ter varios grupos (OR entre grupos, AND dentro de cada um) --
 * e o que separa "Distribuicoes Civeis" (1o grau, um grupo com 1 condicao) de
 * "Distribuicoes Civeis ... Segundo Grau" (2o grau, um grupo com 2 condicoes,
 * mais especifico e por isso preferido quando os dois batem).
 */
class CatalogoTipos
{
    /**
     * @var array<int, array{nome: string, esfera: string, exigida: bool, validade_padrao_dias: int, descricao: string, palavras_chave: array<int, array<int, string>>}>
     */
    public const CATALOGO_PADRAO = [
        [
            'nome' => 'CND Federal (Receita Federal/PGFN)',
            'esfera' => 'federal',
            'exigida' => true,
            'validade_padrao_dias' => 180,
            'descricao' => 'Certidão Negativa de Débitos relativos a Tributos Federais e à Dívida Ativa da União.',
            'palavras_chave' => [['TRIBUTOS FEDERAIS'], ['DIVIDA ATIVA DA UNIAO']],
        ],
        [
            'nome' => 'CRF — Regularidade do FGTS',
            'esfera' => 'federal',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certificado de Regularidade do FGTS.',
            'palavras_chave' => [['FGTS']],
        ],
        [
            'nome' => 'CNDT — Débitos Trabalhistas',
            'esfera' => 'trabalhista',
            'exigida' => true,
            'validade_padrao_dias' => 180,
            'descricao' => 'Certidão Negativa de Débitos Trabalhistas.',
            'palavras_chave' => [['DEBITOS TRABALHISTAS']],
        ],
        [
            'nome' => 'CND Estadual — Débitos Tributários',
            'esfera' => 'estadual',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão de Débitos Tributários não inscritos na Dívida Ativa do Estado.',
            'palavras_chave' => [['DEBITOS TRIBUTARIOS', 'DIVIDA ATIVA']],
        ],
        [
            'nome' => 'Dívida Ativa Estadual',
            'esfera' => 'estadual',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Negativa de Débitos Inscritos na Dívida Ativa do Estado.',
            'palavras_chave' => [['INSCRITOS DA DIVIDA ATIVA'], ['DIVIDA ATIVA']],
        ],
        [
            'nome' => 'CND Municipal — Tributos Mobiliários',
            'esfera' => 'municipal',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Conjunta de Débitos de Tributos Mobiliários municipais.',
            'palavras_chave' => [['TRIBUTOS MOBILIARIOS']],
        ],
        [
            'nome' => 'CND Municipal — Tributos Imobiliários',
            'esfera' => 'municipal',
            'exigida' => false,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão de Débitos de Tributos Imobiliários municipais (IPTU).',
            'palavras_chave' => [['TRIBUTOS IMOBILIARIOS']],
        ],
        [
            'nome' => 'Distribuição Cível — 1º grau SAJ (TJ)',
            'esfera' => 'judicial',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Estadual de Distribuições Cíveis de 1º grau, emitida pelo sistema SAJ do TJSP.',
            'palavras_chave' => [['DISTRIBUICOES CIVEIS']],
        ],
        [
            'nome' => 'Distribuição Cível — 1º grau eproc (TJ)',
            'esfera' => 'judicial',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Estadual de Distribuições Cíveis de 1º grau, emitida pelo sistema eproc do TJSP.',
            // 2 condicoes -- ESTENDE o grupo de 1 condicao da SAJ (mesma
            // base "DISTRIBUICOES CIVEIS"), pra o ClassificadorTipo poder
            // refinar pra eproc quando o TEXTO confirmar (ver
            // `ClassificadorTipo::pareceEproc`). Por si so (so pelo nome,
            // que no legado e o MESMO generico da SAJ) nunca bate direto --
            // so entra em jogo como refinamento.
            'palavras_chave' => [['DISTRIBUICOES CIVEIS', 'EPROC']],
        ],
        [
            'nome' => 'Distribuição Cível — 2º grau (TJ)',
            'esfera' => 'judicial',
            'exigida' => false,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Estadual de Distribuições Cíveis de 2º grau.',
            'palavras_chave' => [['DISTRIBUICOES CIVEIS', 'SEGUNDO GRAU']],
        ],
        [
            'nome' => 'Distribuição Criminal (TJ)',
            'esfera' => 'judicial',
            'exigida' => false,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Estadual de Distribuições Criminais.',
            'palavras_chave' => [['DISTRIBUICOES CRIMINAIS'], ['DISTRIBUICAO CRIMINAL'], ['CRIMINAL']],
        ],
        [
            'nome' => 'Distribuição Federal (TRF)',
            'esfera' => 'judicial',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão de Distribuição da Justiça Federal.',
            'palavras_chave' => [['DISTRIBUICAO FEDERAL']],
        ],
        [
            'nome' => 'Falências e Recuperações',
            'esfera' => 'judicial',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão de Falências e Recuperações Judiciais/Extrajudiciais.',
            'palavras_chave' => [['FALENCIAS'], ['RECUPERACOES JUDICIAIS']],
        ],
        [
            'nome' => 'Protestos',
            'esfera' => 'judicial',
            'exigida' => false,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão de Protestos (cartórios).',
            'palavras_chave' => [['PROTESTO']],
        ],
        [
            'nome' => 'Certidão Simplificada (Junta Comercial)',
            'esfera' => 'cadastral',
            'exigida' => true,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Simplificada da Junta Comercial.',
            'palavras_chave' => [['SIMPLIFICADA']],
        ],
        [
            'nome' => 'Certidão Específica (Junta Comercial)',
            'esfera' => 'cadastral',
            'exigida' => false,
            'validade_padrao_dias' => 30,
            'descricao' => 'Certidão Específica da Junta Comercial.',
            'palavras_chave' => [['ESPECIFICA']],
        ],
        [
            'nome' => 'Comprovante de Inscrição CNPJ',
            'esfera' => 'cadastral',
            'exigida' => false,
            'validade_padrao_dias' => 30,
            'descricao' => 'Comprovante de Inscrição e de Situação Cadastral no CNPJ.',
            'palavras_chave' => [['SITUACAO CADASTRAL']],
        ],
    ];

    /**
     * Garante que a empresa tem o catalogo padrao -- idempotente, sem
     * duplicar nada. Tipo com o MESMO NOME (sem diferenciar caixa) de uma
     * categoria ja existente da empresa e reaproveitado: se essa categoria
     * ainda nao foi semeada (esfera nula -- ver o comentario da classe), os
     * campos do catalogo sao aplicados a ela; se ja tinha esfera (ja foi
     * semeada antes, ou foi editada manualmente pela tela de tipos), fica
     * como esta.
     */
    public function garantir(int $empresaId): void
    {
        $existentes = CertidaoCategoria::where('empresa_id', $empresaId)->get()->keyBy(
            fn (CertidaoCategoria $c) => mb_strtolower(trim((string) $c->nome), 'UTF-8')
        );

        foreach (self::CATALOGO_PADRAO as $ordem => $def) {
            $chave = mb_strtolower($def['nome'], 'UTF-8');
            $existente = $existentes->get($chave);

            if ($existente === null) {
                CertidaoCategoria::create([
                    'empresa_id' => $empresaId,
                    'nome' => $def['nome'],
                    'ativa' => true,
                    'validade_padrao_dias' => $def['validade_padrao_dias'],
                    'exigida' => $def['exigida'],
                    'esfera' => $def['esfera'],
                    'ordem' => $ordem,
                    'palavras_chave' => $def['palavras_chave'],
                    'descricao' => $def['descricao'],
                ]);
                continue;
            }

            if ($existente->esfera !== null) {
                continue; // ja semeada (ou editada a mao) -- nao sobrescreve.
            }

            $existente->update([
                'validade_padrao_dias' => $existente->validade_padrao_dias ?? $def['validade_padrao_dias'],
                'exigida' => $def['exigida'],
                'esfera' => $def['esfera'],
                'ordem' => $ordem,
                'palavras_chave' => $def['palavras_chave'],
                'descricao' => $existente->descricao ?? $def['descricao'],
            ]);
        }
    }

    /**
     * A versao "sob demanda" (b) da spec: so semeia se a empresa ainda nao
     * tem NENHUM tipo. Empresa que ja tem tipos (mesmo que so alguns, ou so
     * categorias antigas) nao ganha o catalogo padrao por cima sem pedir --
     * isso e trabalho do comando `certidoes:organizar`, explicito.
     */
    public function garantirSeVazio(int $empresaId): void
    {
        $temAlgum = CertidaoCategoria::where('empresa_id', $empresaId)->exists();

        if (!$temAlgum) {
            $this->garantir($empresaId);
        }
    }
}
