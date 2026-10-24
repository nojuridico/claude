import React from 'react';
import { ShieldX, ArrowLeft } from 'lucide-react';

interface AccessDeniedProps {
    modulo: string;
    onVoltar: () => void;
}

const AccessDenied: React.FC<AccessDeniedProps> = ({ modulo, onVoltar }) => {
    return (
        <div className="min-h-[60vh] flex items-center justify-center">
            <div className="bg-white rounded-[2rem] border border-gray-100 shadow-xl p-12 max-w-md text-center">
                <div className="inline-flex items-center justify-center w-20 h-20 bg-red-50 rounded-full mb-6">
                    <ShieldX size={40} className="text-red-500" />
                </div>
                <h2 className="text-xl font-black text-gray-800 mb-3 uppercase tracking-wide">
                    Acesso Negado
                </h2>
                <p className="text-gray-500 mb-6 text-sm leading-relaxed">
                    Este acesso não está disponível para o módulo <strong className="text-gray-700">{modulo}</strong>.
                    Verifique se o plano da empresa inclui este módulo ou solicite permissão ao administrador.
                </p>
                <button
                    onClick={onVoltar}
                    className="inline-flex items-center gap-2 px-6 py-3 bg-ink text-white rounded-xl font-semibold text-[10px] uppercase tracking-wider hover:brightness-110 transition-all"
                >
                    <ArrowLeft size={16} />
                    Voltar ao Dashboard
                </button>
            </div>
        </div>
    );
};

export default AccessDenied;
