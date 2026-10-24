<?php

return [
    /*
     * Regra do escritorio (D4 da spec de certidoes v2): certidao sem
     * vencimento informado/lido vence N dias apos a emissao. Versionado em
     * config (com override por env) e nao em banco, para nao virar mais uma
     * tela de configuracao para uma regra que o cliente descreveu como fixa.
     */
    'validade_padrao_dias' => (int) env('CERTIDOES_VALIDADE_PADRAO_DIAS', 30),

    /*
     * C4 da spec de certidoes v3: a janela (em dias) que classifica uma
     * certidao vigente como "vencendo" em vez de "valida". Config (com
     * override por env) pela mesma razao do item acima -- regra do
     * escritorio, nao preferencia por empresa.
     */
    'janela_vencendo_dias' => (int) env('CERTIDOES_JANELA_VENCENDO_DIAS', 15),
];
