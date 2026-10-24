import React, { useState } from 'react';
import { useOperacaoCategorias } from '../hooks/useOperacaoCategorias';
import { cn } from '../../lib/utils';

const OUTRA_VALUE = '__outra__';

interface OperacaoCategoriaComboboxProps {
    empresaId: number | null;
    value: string;
    onChange: (value: string) => void;
    id?: string;
    className?: string;
    selectClassName?: string;
    inputClassName?: string;
    placeholder?: string;
}

/**
 * Tarefa 4 (Ajustes Finais, decisao 2): combobox do campo "Operação" —
 * categorias cadastradas da empresa (Configurações > Categorias de
 * Operação) + "Outra..." pra texto livre. A capitalização do texto livre
 * acontece no backend ao salvar o documento; aqui só decidimos exibir o
 * <select> ou o campo de texto.
 */
const OperacaoCategoriaCombobox: React.FC<OperacaoCategoriaComboboxProps> = ({
    empresaId,
    value,
    onChange,
    id,
    className,
    selectClassName,
    inputClassName,
    placeholder = 'Digite a operação',
}) => {
    const { categorias } = useOperacaoCategorias(empresaId);
    const nomes = categorias.map((c) => c.nome);

    // Fix round 1 (revisao Important #2): o backend considera "esta no
    // catalogo" com LOWER(nome) = LOWER(valor) (trim implicito, ja que
    // normalizarTipoOperacao faz trim antes de comparar). O front tem que
    // usar o mesmo criterio — senao um documento salvo com "compra e venda"
    // e uma categoria cadastrada como "Compra e Venda" aparecem aqui como
    // "Outra..." com texto solto, divergindo do que o backend ja considera
    // a mesma categoria.
    const valorNormalizado = value.trim().toLowerCase();
    const categoriaCorrespondente = valorNormalizado
        ? nomes.find((nome) => nome.trim().toLowerCase() === valorNormalizado)
        : undefined;

    // So forcamos o modo livre "manualmente" quando o usuario clica em
    // "Outra..." — fora isso, o modo livre e deduzido do proprio valor: se
    // ele nao bate (case-insensitive) com nenhuma categoria carregada
    // (texto historico, ou sugestao da IA fora da lista), mostramos o
    // campo de texto direto.
    const [outraForcada, setOutraForcada] = useState(false);
    const emModoLivre = outraForcada || (valorNormalizado !== '' && !categoriaCorrespondente);

    return (
        <div className={cn('space-y-1.5', className)}>
            <select
                id={id}
                value={emModoLivre ? OUTRA_VALUE : (categoriaCorrespondente ?? '')}
                onChange={(e) => {
                    const selecionado = e.target.value;
                    if (selecionado === OUTRA_VALUE) {
                        setOutraForcada(true);
                        onChange('');
                    } else {
                        setOutraForcada(false);
                        onChange(selecionado);
                    }
                }}
                className={selectClassName}
            >
                <option value="">Selecione...</option>
                {nomes.map((nome) => (
                    <option key={nome} value={nome}>{nome}</option>
                ))}
                <option value={OUTRA_VALUE}>Outra...</option>
            </select>
            {emModoLivre && (
                <input
                    type="text"
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder={placeholder}
                    className={inputClassName}
                    autoFocus={outraForcada}
                />
            )}
        </div>
    );
};

export default OperacaoCategoriaCombobox;
