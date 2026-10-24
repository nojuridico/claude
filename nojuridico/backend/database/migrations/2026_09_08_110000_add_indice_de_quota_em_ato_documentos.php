<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O indice que cobre a soma de quota dos documentos de ato.
     *
     * `StorageQuotaService::calcularBytesUsados` roda em caminho quente: todo
     * upload de documento, modelo, certidao, procuracao, anexo de notificacao e
     * documento de ato passa por ele, e a tela de Armazenamento tambem. A soma
     * dos documentos de ato (69e6a69) sai assim:
     *
     *     select sum(tamanho) from ato_documentos
     *      where empresa_id = ? and arquivo is not null
     *
     * O unico indice que comecava por `empresa_id` era `[empresa_id, papel]`:
     * ele acha as linhas da empresa, mas nao carrega nem `arquivo` nem
     * `tamanho`, entao o MySQL precisava buscar a linha inteira de cada versao
     * so para descobrir se ela tem arquivo proprio e quanto pesa. E o modulo
     * acumula versao por design (reenviar cria `versao + 1`, nada e apagado),
     * entao esse custo cresce sem limite natural.
     *
     * A ordem das colunas segue a consulta: `empresa_id` fecha a igualdade,
     * `arquivo` resolve o `IS NOT NULL` dentro do proprio indice (as minutas,
     * que tem `arquivo` nulo, ficam agrupadas na ponta e sao puladas) e
     * `tamanho` fecha a cobertura -- a soma sai sem tocar na tabela.
     *
     * As outras cinco somas do servico ja tem indice adequado: todas sao um
     * `SUM` filtrado apenas por `empresa_id`, e em todas as tabelas
     * (`documentos`, `modelos`, `certidoes`, `procuracoes` e
     * `notificacao_extrajudicial_anexos`) existe indice comecando por
     * `empresa_id`. Nenhuma delas tem filtro extra que o indice deixe de fora,
     * que e justamente o que faltava aqui.
     */
    public function up(): void
    {
        Schema::table('ato_documentos', function (Blueprint $table) {
            $table->index(['empresa_id', 'arquivo', 'tamanho'], 'ato_documentos_quota_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ato_documentos', function (Blueprint $table) {
            $table->dropIndex('ato_documentos_quota_idx');
        });
    }
};
