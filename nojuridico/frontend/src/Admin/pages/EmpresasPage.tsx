import React, { useState, useEffect } from 'react';
import { Search, Plus, Edit2, Trash2, Building2, Loader2, UserCheck, Copy, CheckCircle, X, Download } from 'lucide-react';
import { empresaService, impersonateService } from '../services/api';
import ConfirmModal from '../components/ConfirmModal';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Empresa {
    id: number;
    razao_social: string | null;
    nome_fantasia: string | null;
    cnpj: string | null;
    email: string | null;
    telefone: string | null;
    cidade: string | null;
    uf: string | null;
    bairro: string | null;
    ativo: boolean;
}

interface EmpresasPageProps {
    onNewEmpresa: () => void;
    onEditEmpresa: (id: number) => void;
}

const EmpresasPage: React.FC<EmpresasPageProps> = ({ onNewEmpresa, onEditEmpresa }) => {
    const toast = useToast();
    const [empresas, setEmpresas] = useState<Empresa[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [deleting, setDeleting] = useState(false);
    const [exportandoId, setExportandoId] = useState<number | null>(null);

    // Modal state
    const [deleteModal, setDeleteModal] = useState<{ open: boolean; empresa: Empresa | null }>({
        open: false,
        empresa: null,
    });

    // Impersonate modal state
    const [impersonateModal, setImpersonateModal] = useState<{ open: boolean; empresa: Empresa | null }>({
        open: false,
        empresa: null,
    });
    const [generatingToken, setGeneratingToken] = useState(false);
    const [generatedToken, setGeneratedToken] = useState<string | null>(null);
    const [tokenCopied, setTokenCopied] = useState(false);
    const [tokenExpires, setTokenExpires] = useState<string | null>(null);

    useEffect(() => {
        loadEmpresas();
    }, []);

    const loadEmpresas = async () => {
        try {
            const response = await empresaService.list({ search: searchTerm });
            setEmpresas(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar a lista de empresas');
        } finally {
            setLoading(false);
        }
    };

    const openDeleteModal = (empresa: Empresa) => {
        setDeleteModal({ open: true, empresa });
    };

    const closeDeleteModal = () => {
        setDeleteModal({ open: false, empresa: null });
    };

    const handleDelete = async () => {
        if (!deleteModal.empresa) return;

        setDeleting(true);
        try {
            await empresaService.delete(deleteModal.empresa.id);
            toast.success('Empresa excluída', `"${deleteModal.empresa.razao_social}" foi removida com sucesso`);
            closeDeleteModal();
            loadEmpresas();
        } catch (error: any) {
            toast.error('Erro ao excluir', error.response?.data?.message || 'Não foi possível excluir a empresa');
            closeDeleteModal();
        } finally {
            setDeleting(false);
        }
    };

    const baixarZipExportacao = async (exportacaoId: number, empresa: Empresa) => {
        const response = await empresaService.baixarExportacao(exportacaoId);
        const blob = new Blob([response.data], { type: 'application/zip' });
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `export_${(empresa.nome_fantasia || empresa.razao_social || empresa.id).toString().toLowerCase().replace(/\s+/g, '-')}.zip`;
        document.body.appendChild(a);
        a.click();
        window.URL.revokeObjectURL(url);
        a.remove();
    };

    const handleExportar = async (empresa: Empresa) => {
        setExportandoId(empresa.id);
        try {
            const { data: exportacao } = await empresaService.exportar(empresa.id);
            toast.warning('Exportação iniciada', `Gerando os dados de "${empresa.razao_social}" em segundo plano...`);

            // Empresas com muitos dados podem demorar — roda em background no
            // servidor (sem depender de fila) e aqui so consultamos o status
            // periodicamente ate ficar pronto pra baixar.
            const maxTentativas = 60; // ~5 minutos (5s * 60)
            for (let tentativa = 0; tentativa < maxTentativas; tentativa++) {
                await new Promise((resolve) => setTimeout(resolve, 5000));

                const { data: lista } = await empresaService.exportacoes(empresa.id);
                const atual = lista.find((e: any) => e.id === exportacao.id);
                if (!atual) continue;

                if (atual.status === 'concluido') {
                    await baixarZipExportacao(atual.id, empresa);
                    toast.success('Exportação concluída', `Dados de "${empresa.razao_social}" baixados com sucesso`);
                    return;
                }
                if (atual.status === 'erro') {
                    toast.error('Erro ao exportar', atual.mensagem_erro || 'Não foi possível exportar os dados da empresa');
                    return;
                }
            }

            toast.error('Exportação demorou demais', 'A exportação continua rodando no servidor — tente baixar novamente em alguns minutos.');
        } catch (error: any) {
            toast.error('Erro ao exportar', error.response?.data?.message || 'Não foi possível exportar os dados da empresa');
        } finally {
            setExportandoId(null);
        }
    };

    // Impersonate functions
    const openImpersonateModal = (empresa: Empresa) => {
        setImpersonateModal({ open: true, empresa });
        setGeneratedToken(null);
        setTokenCopied(false);
    };

    const closeImpersonateModal = () => {
        setImpersonateModal({ open: false, empresa: null });
        setGeneratedToken(null);
        setTokenCopied(false);
    };

    const handleGenerateToken = async () => {
        if (!impersonateModal.empresa) return;

        setGeneratingToken(true);
        try {
            const response = await impersonateService.gerarToken(impersonateModal.empresa.id);
            setGeneratedToken(response.data.token);
            setTokenExpires(response.data.expires_at);
            toast.success('Token gerado', 'Token de acesso gerado com sucesso');
        } catch (error: any) {
            toast.error('Erro ao gerar token', error.response?.data?.message || 'Não foi possível gerar o token');
        } finally {
            setGeneratingToken(false);
        }
    };

    const handleCopyToken = () => {
        if (!generatedToken) return;
        const url = `${window.location.origin}/empresa/impersonate/${generatedToken}`;
        navigator.clipboard.writeText(url);
        setTokenCopied(true);
        toast.success('Copiado!', 'Link de acesso copiado para a área de transferência');
        setTimeout(() => setTokenCopied(false), 3000);
    };

    const handleAccessNow = () => {
        if (!generatedToken) return;
        window.open(`/empresa/impersonate/${generatedToken}`, '_blank');
    };

    const filteredEmpresas = empresas.filter(e => {
        const termo = searchTerm.toLowerCase();

        return (
            (e.razao_social || '').toLowerCase().includes(termo) ||
            (e.nome_fantasia || '').toLowerCase().includes(termo) ||
            (e.cnpj || '').includes(searchTerm) ||
            (e.email || '').toLowerCase().includes(termo)
        );
    });

    return (
        <>
            <div className="space-y-6">
                {/* Header */}
                <PageHeader
                    title="Clientes"
                    description="Gerencie os clientes"
                    actions={
                        <Button onClick={onNewEmpresa}>
                            <Plus className="mr-2 size-4" />
                            Nova Empresa
                        </Button>
                    }
                />

                {/* Search */}
                <div className="flex min-w-[250px] max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                    <Search className="size-4 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        placeholder="Pesquisar..."
                        value={searchTerm}
                        onChange={(e) => setSearchTerm(e.target.value)}
                        className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>

                {/* List */}
                <Card className="shadow-none overflow-hidden py-0">
                    {loading ? (
                        <div className="p-16 text-center">
                            <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                            <p className="text-sm text-muted-foreground">Carregando...</p>
                        </div>
                    ) : filteredEmpresas.length === 0 ? (
                        <div className="p-16 text-center">
                            <Building2 size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                            <p className="font-medium text-foreground">Nenhuma empresa encontrada</p>
                        </div>
                    ) : (
                        <>
                            {/* Desktop Table */}
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left">
                                    <thead className="border-b bg-muted/30 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3">Empresa</th>
                                            <th className="px-4 py-3">CNPJ</th>
                                            <th className="px-4 py-3">E-mail</th>
                                            <th className="px-4 py-3">Localidade</th>
                                            <th className="px-4 py-3 text-right">Ações</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {filteredEmpresas.map(empresa => (
                                            <tr key={empresa.id} className="transition-colors hover:bg-muted/30">
                                                <td className="px-4 py-3">
                                                    <div className="flex items-center gap-3">
                                                        <div className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg', empresa.ativo ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground')}>
                                                            <Building2 size={16} />
                                                        </div>
                                                        <div>
                                                            <p className={cn('text-sm font-semibold', !empresa.ativo && 'text-muted-foreground')}>{empresa.razao_social}</p>
                                                            {empresa.nome_fantasia && (
                                                                <p className="text-xs text-muted-foreground">{empresa.nome_fantasia}</p>
                                                            )}
                                                            <Badge variant="outline" className={cn('mt-1 text-[9px] font-semibold', empresa.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}>
                                                                {empresa.ativo ? 'Ativa' : 'Inativa'}
                                                            </Badge>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className="font-mono text-sm text-muted-foreground">
                                                        {empresa.cnpj}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="text-sm text-muted-foreground">{empresa.email}</p>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="text-sm text-muted-foreground">{empresa.cidade || '—'}/{empresa.uf || '—'}</p>
                                                </td>
                                                <td className="px-4 py-3 text-right">
                                                    <div className="flex justify-end gap-1">
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 text-muted-foreground hover:text-emerald-600"
                                                            onClick={() => openImpersonateModal(empresa)}
                                                            aria-label="Acessar como usuário"
                                                        >
                                                            <UserCheck size={16} />
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 text-muted-foreground"
                                                            onClick={() => onEditEmpresa(empresa.id)}
                                                            aria-label="Editar"
                                                        >
                                                            <Edit2 size={16} />
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 text-muted-foreground"
                                                            onClick={() => handleExportar(empresa)}
                                                            disabled={exportandoId === empresa.id}
                                                            aria-label="Exportar dados"
                                                        >
                                                            {exportandoId === empresa.id ? <Loader2 size={16} className="animate-spin" /> : <Download size={16} />}
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 text-muted-foreground hover:text-destructive"
                                                            onClick={() => openDeleteModal(empresa)}
                                                            aria-label="Excluir"
                                                        >
                                                            <Trash2 size={16} />
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            {/* Mobile Cards */}
                            <div className="divide-y divide-border md:hidden">
                                {filteredEmpresas.map(empresa => (
                                    <div key={empresa.id} className={cn('p-4 transition-colors hover:bg-muted/30', !empresa.ativo && 'opacity-60')}>
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="flex min-w-0 flex-1 items-start gap-3">
                                                <div className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg', empresa.ativo ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground')}>
                                                    <Building2 size={16} />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <p className={cn('truncate text-sm font-semibold', !empresa.ativo && 'text-muted-foreground')}>{empresa.razao_social}</p>
                                                    <Badge variant="outline" className={cn('mt-1 text-[9px] font-semibold', empresa.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}>
                                                        {empresa.ativo ? 'Ativa' : 'Inativa'}
                                                    </Badge>
                                                    <p className="mt-1 font-mono text-[10px] text-muted-foreground">{empresa.cnpj}</p>
                                                    <p className="truncate text-[10px] text-muted-foreground">{empresa.email}</p>
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 gap-1">
                                                <Button variant="ghost" size="icon" className="size-8 text-muted-foreground hover:text-emerald-600" onClick={() => openImpersonateModal(empresa)}>
                                                    <UserCheck size={16} />
                                                </Button>
                                                <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" onClick={() => onEditEmpresa(empresa.id)}>
                                                    <Edit2 size={16} />
                                                </Button>
                                                <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" onClick={() => handleExportar(empresa)} disabled={exportandoId === empresa.id}>
                                                    {exportandoId === empresa.id ? <Loader2 size={16} className="animate-spin" /> : <Download size={16} />}
                                                </Button>
                                                <Button variant="ghost" size="icon" className="size-8 text-muted-foreground hover:text-destructive" onClick={() => openDeleteModal(empresa)}>
                                                    <Trash2 size={16} />
                                                </Button>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </Card>
            </div>

            {/* Delete Confirmation Modal */}
            <ConfirmModal
                isOpen={deleteModal.open}
                title="Excluir Empresa"
                message={`Tem certeza que deseja excluir "${deleteModal.empresa?.razao_social}"? Esta ação não pode ser desfeita.`}
                confirmText={deleting ? "Excluindo..." : "Excluir"}
                cancelText="Cancelar"
                type="danger"
                onConfirm={handleDelete}
                onCancel={closeDeleteModal}
            />

            {/* Impersonate Modal */}
            {impersonateModal.open && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={closeImpersonateModal} />
                    <Card className="relative w-full max-w-md p-6 shadow-lg">
                        <div className="mb-6 flex items-center justify-between">
                            <div className="flex items-center gap-3">
                                <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-success/10 text-success">
                                    <UserCheck size={22} />
                                </div>
                                <div>
                                    <h3 className="text-lg font-semibold">Acessar como Usuário</h3>
                                    <p className="text-sm text-muted-foreground">{impersonateModal.empresa?.nome_fantasia || impersonateModal.empresa?.razao_social}</p>
                                </div>
                            </div>
                            <Button variant="ghost" size="icon" className="text-muted-foreground" onClick={closeImpersonateModal} aria-label="Fechar">
                                <X size={18} />
                            </Button>
                        </div>

                        <div className="space-y-4">
                            {!generatedToken ? (
                                <>
                                    <p className="text-sm text-muted-foreground">
                                        Ao gerar o token, você poderá acessar o sistema como o usuário owner desta empresa.
                                        O token expira em <strong>1 hora</strong> e pode ser usado apenas uma vez.
                                    </p>
                                    <Button className="w-full" onClick={handleGenerateToken} disabled={generatingToken}>
                                        {generatingToken ? <Loader2 size={16} className="animate-spin" /> : <UserCheck size={16} />}
                                        {generatingToken ? 'Gerando...' : 'Gerar Token de Acesso'}
                                    </Button>
                                </>
                            ) : (
                                <>
                                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                                        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-emerald-700">Token Gerado com Sucesso!</p>
                                        <p className="text-[10px] text-emerald-600">
                                            Expira em: {tokenExpires ? new Date(tokenExpires).toLocaleString('pt-BR') : '15 minutos'}
                                        </p>
                                    </div>

                                    <div className="flex gap-2">
                                        <Button variant="outline" className="flex-1" onClick={handleCopyToken}>
                                            {tokenCopied ? <CheckCircle size={16} className="text-success" /> : <Copy size={16} />}
                                            {tokenCopied ? 'Copiado!' : 'Copiar Link'}
                                        </Button>
                                        <Button className="flex-1" onClick={handleAccessNow}>
                                            <UserCheck size={16} />
                                            Acessar Agora
                                        </Button>
                                    </div>
                                </>
                            )}
                        </div>
                    </Card>
                </div>
            )}
        </>
    );
};

export default EmpresasPage;
