<?php

namespace App\Services\Ia;

/**
 * Lancada quando o Admin tenta remover, do catalogo de creditos, um pacote
 * que teve compra registrada nos ultimos 90 dias (ver IaCatalogo::salvar).
 * Remover apagaria o `nome`/`preco_centavos` que explicam essa compra pra
 * quem for conferir o extrato — a compra em si nunca some, mas o contexto
 * dela some junto se o pacote for removido do catalogo.
 */
class PacoteEmUsoException extends \RuntimeException
{
    public function __construct(public readonly string $chave)
    {
        parent::__construct("O pacote \"{$chave}\" teve compra registrada nos últimos 90 dias e não pode ser removido do catálogo.");
    }
}
