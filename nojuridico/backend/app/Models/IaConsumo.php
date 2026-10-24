<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Linha do extrato de consumo de IA. Imutavel por contrato: nunca e atualizada
 * nem apagada pela aplicacao. E o que sustenta a fatura e a conversa com um
 * cliente que discorda do consumo.
 */
class IaConsumo extends Model
{
    protected $table = 'ia_consumos';

    protected $fillable = [
        'empresa_id', 'user_id', 'acao', 'tokens_entrada', 'tokens_saida',
        'creditos', 'origem_credito', 'pacote_chave', 'modelo', 'custo_centavos', 'medicao', 'referencia', 'ciclo_inicio',
    ];

    protected $casts = ['ciclo_inicio' => 'date'];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Guarda estrutural da imutabilidade: nao basta pegar as chamadas por
     * regex no resto da aplicacao — buscar o registro numa instrucao e so
     * depois, numa instrucao seguinte, mandar salvar ou apagar escapa do grep,
     * porque o `;` fecha a primeira instrucao antes da segunda comecar. Aqui
     * a excecao dispara em qualquer tentativa, venha de onde vier.
     */
    public function save(array $options = [])
    {
        if ($this->exists) {
            throw new \LogicException('ia_consumos é imutável: lance uma linha nova.');
        }

        return parent::save($options);
    }

    public function update(array $attributes = [], array $options = [])
    {
        throw new \LogicException('ia_consumos é imutável: lance uma linha nova.');
    }

    public function delete()
    {
        throw new \LogicException('ia_consumos é imutável: lance uma linha nova.');
    }

    public function forceDelete()
    {
        throw new \LogicException('ia_consumos é imutável: lance uma linha nova.');
    }
}
