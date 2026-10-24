import React from 'react';
import { BrowserRouter, Routes, Route, Navigate, useNavigate, useParams, useLocation } from 'react-router-dom';
import { AuthProvider, useAuth } from './components/AuthContext';
import { ToastProvider } from './components/ToastProvider';
import AdminLayout from './components/AdminLayout';
import LoginPage from './pages/LoginPage';
import DashboardPage from './pages/DashboardPage';
import EmpresasPage from './pages/EmpresasPage';
import EmpresaFormPage from './pages/EmpresaFormPage';
import PlanosPage from './pages/PlanosPage';
import PlanoFormPage from './pages/PlanoFormPage';
import AssinaturasPage from './pages/AssinaturasPage';
import AssinaturaFormPage from './pages/AssinaturaFormPage';
import PagamentosPage from './pages/PagamentosPage';
import PagamentoFormPage from './pages/PagamentoFormPage';
import UsersPage from './pages/UsersPage';
import UserFormPage from './pages/UserFormPage';
import GruposPage from './pages/GruposPage';
import GrupoFormPage from './pages/GrupoFormPage';
import SetoresPage from './pages/SetoresPage';
import SetorFormPage from './pages/SetorFormPage';
import ModelosPage from './pages/ModelosPage';
import ModeloFormPage from './pages/ModeloFormPage';
import ModeloCamposPage from './pages/ModeloCamposPage';
import ModeloCategoriasPage from './pages/ModeloCategoriasPage';
import AiConfigPage from './pages/AiConfigPage';
import ConsumoIaPage from './pages/ConsumoIaPage';
import IaCatalogoPage from './pages/IaCatalogoPage';
import GreenSignConfigPage from './pages/GreenSignConfigPage';
import TicketsKanbanPage from './pages/TicketsKanbanPage';
import AdminPerfilPage from './pages/AdminPerfilPage';
import ConfiguracoesSaasPage from './pages/ConfiguracoesSaasPage';
import VideosPage from './pages/VideosPage';
import EmailTemplatesPage from './pages/EmailTemplatesPage';
import ActivityLogsPage from './pages/ActivityLogsPage';
import TimesheetPage from './pages/TimesheetPage';
import RelatorioTimesheetPage from './pages/RelatorioTimesheetPage';
import { Loader2, LogOut, ArrowRight } from 'lucide-react';

// Wrapper components for pages with navigation
const EmpresasPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <EmpresasPage
            onNewEmpresa={() => navigate('/empresas/nova')}
            onEditEmpresa={(id) => navigate(`/empresas/${id}`)}
        />
    );
};

const EmpresaFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <EmpresaFormPage
            empresaId={id === 'nova' ? null : Number(id)}
            onBack={() => navigate('/empresas')}
            onSaved={() => navigate('/empresas')}
        />
    );
};

const PlanosPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <PlanosPage
            onNewPlano={() => navigate('/planos/novo')}
            onEditPlano={(id) => navigate(`/planos/${id}`)}
        />
    );
};

const PlanoFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <PlanoFormPage
            planoId={id === 'novo' ? null : Number(id)}
            onBack={() => navigate('/planos')}
            onSaved={() => navigate('/planos')}
        />
    );
};

const AssinaturasPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <AssinaturasPage
            onNewAssinatura={() => navigate('/assinaturas/nova')}
            onEditAssinatura={(id) => navigate(`/assinaturas/${id}`)}
        />
    );
};

const AssinaturaFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <AssinaturaFormPage
            assinaturaId={id === 'nova' ? null : Number(id)}
            onBack={() => navigate('/assinaturas')}
            onSaved={() => navigate('/assinaturas')}
        />
    );
};

const PagamentosPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <PagamentosPage
            onNewPagamento={() => navigate('/pagamentos/novo')}
            onEditPagamento={(id) => navigate(`/pagamentos/${id}`)}
        />
    );
};

const PagamentoFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <PagamentoFormPage
            pagamentoId={id === 'novo' ? null : Number(id)}
            onBack={() => navigate('/pagamentos')}
            onSaved={() => navigate('/pagamentos')}
        />
    );
};

const UsersPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <UsersPage
            onNewUser={() => navigate('/usuarios/novo')}
            onEditUser={(id) => navigate(`/usuarios/${id}`)}
        />
    );
};

const UserFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <UserFormPage
            userId={id === 'novo' ? null : Number(id)}
            onBack={() => navigate('/usuarios')}
            onSaved={() => navigate('/usuarios')}
        />
    );
};

const GruposPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <GruposPage
            onNew={() => navigate('/grupos/novo')}
            onEdit={(id) => navigate(`/grupos/${id}`)}
        />
    );
};

const GrupoFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <GrupoFormPage
            grupoId={id === 'novo' ? null : Number(id)}
            onBack={() => navigate('/grupos')}
            onSaved={() => navigate('/grupos')}
        />
    );
};

const SetoresPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <SetoresPage
            onNew={() => navigate('/setores/novo')}
            onEdit={(id) => navigate(`/setores/${id}`)}
        />
    );
};

const SetorFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <SetorFormPage
            setorId={id === 'novo' ? null : Number(id)}
            onBack={() => navigate('/setores')}
            onSaved={() => navigate('/setores')}
        />
    );
};

const ModelosPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <ModelosPage
            onNew={() => navigate('/modelos/novo')}
            onEdit={(id) => navigate(`/modelos/${id}`)}
        />
    );
};

const ModeloFormWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <ModeloFormPage
            modeloId={id === 'novo' ? null : Number(id)}
            onBack={() => navigate('/modelos')}
            onSaved={() => navigate('/modelos')}
        />
    );
};

const ModeloCamposWrapper = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    return (
        <ModeloCamposPage
            modeloId={Number(id)}
            onBack={() => navigate(`/modelos/${id}`)}
        />
    );
};

const PerfilPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <AdminPerfilPage
            onBack={() => navigate('/')}
        />
    );
};

const ConfiguracoesSaasPageWrapper = () => {
    const navigate = useNavigate();
    return (
        <ConfiguracoesSaasPage
            onBack={() => navigate('/')}
        />
    );
};

// Layout wrapper that gets activeTab from URL
const AdminLayoutWrapper: React.FC<{ children: React.ReactNode }> = ({ children }) => {
    const location = useLocation();
    const navigate = useNavigate();

    // Extract activeTab from pathname
    const getActiveTab = () => {
        const path = location.pathname;
        if (path.includes('/empresas')) return 'empresas';
        if (path.includes('/planos')) return 'planos';
        if (path.includes('/assinaturas')) return 'assinaturas';
        if (path.includes('/pagamentos')) return 'pagamentos';
        if (path.includes('/usuarios')) return 'usuarios';
        if (path.includes('/grupos')) return 'grupos';
        if (path.includes('/demandas')) return 'demandas';
        if (path.includes('/relatorio-horas')) return 'relatorio-horas';
        if (path.includes('/setores')) return 'setores';
        if (path.includes('/modelo-categorias')) return 'modelo-categorias';
        if (path.includes('/modelos')) return 'modelos';
        if (path.includes('/ia-config')) return 'ia-config';
        if (path.includes('/ia-consumo')) return 'ia-consumo';
        if (path.includes('/ia-catalogo')) return 'ia-catalogo';
        if (path.includes('/greensign-config')) return 'greensign-config';
        if (path.includes('/tickets')) return 'tickets';
        if (path.includes('/configuracoes-saas')) return 'configuracoes-saas';
        if (path.includes('/email-templates')) return 'email-templates';
        if (path.includes('/videos')) return 'videos';
        if (path.includes('/activity-logs')) return 'activity-logs';
        if (path.includes('/perfil')) return 'perfil';
        return 'dashboard';
    };

    const handleTabChange = (tab: string) => {
        // Navigate relative to basename (/admin)
        navigate(tab === 'dashboard' ? '/' : `/${tab}`);
    };

    return (
        <AdminLayout activeTab={getActiveTab()} setActiveTab={handleTabChange}>
            {children}
        </AdminLayout>
    );
};

const AdminContent: React.FC = () => {
    const { isAuthenticated, loading, user, logout } = useAuth();

    // Redireciona para login unificado se não autenticado
    React.useEffect(() => {
        if (!loading && !isAuthenticated) {
            window.location.href = '/';
        }
    }, [loading, isAuthenticated]);

    if (loading) {
        return (
            <div className="ds min-h-screen flex flex-col items-center justify-center bg-background">
                <Loader2 size={32} className="animate-spin text-primary mb-4" />
                <p className="text-xs font-semibold uppercase tracking-widest text-muted-foreground">Carregando...</p>
            </div>
        );
    }

    if (!isAuthenticated) {
        return (
            <div className="ds min-h-screen flex flex-col items-center justify-center bg-background">
                <Loader2 size={32} className="animate-spin text-primary mb-4" />
                <p className="text-xs font-semibold uppercase tracking-widest text-muted-foreground">Redirecionando...</p>
            </div>
        );
    }

    // Verificar se é admin
    if (user?.tipo !== 'admin') {
        return (
            <div className="min-h-screen flex flex-col items-center justify-center bg-gray-50 p-6">
                <div className="bg-white p-8 lg:p-12 rounded-[2rem] lg:rounded-[3rem] shadow-2xl border border-gray-100 text-center max-w-md w-full animate-fadeIn">
                    <div className="w-16 h-16 lg:w-20 lg:h-20 bg-red-50 rounded-2xl flex items-center justify-center mx-auto mb-4 lg:mb-6">
                        <span className="text-3xl lg:text-4xl">⛔</span>
                    </div>
                    <h1 className="text-xl lg:text-2xl font-black text-gray-800 uppercase tracking-tight mb-2">Acesso Negado</h1>
                    <p className="text-gray-400 text-sm mb-2">Esta área é restrita para administradores.</p>
                    <p className="text-[10px] font-bold text-gray-300 uppercase tracking-widest mb-6 lg:mb-8">
                        Logado como: {user?.email} ({user?.tipo})
                    </p>
                    <div className="flex flex-col gap-3">
                        <button
                            onClick={logout}
                            className="w-full bg-red-500 text-white py-3 lg:py-4 rounded-xl lg:rounded-2xl font-black text-[10px] lg:text-[11px] uppercase tracking-[0.15em] shadow-xl hover:bg-red-600 transition-all flex items-center justify-center gap-3"
                        >
                            <LogOut size={18} /> Sair
                        </button>
                        <button
                            onClick={() => window.location.href = '/empresa'}
                            className="w-full bg-primary text-white py-3 lg:py-4 rounded-xl lg:rounded-2xl font-black text-[10px] lg:text-[11px] uppercase tracking-[0.15em] shadow-xl hover:bg-blue-800 transition-all flex items-center justify-center gap-3"
                        >
                            <ArrowRight size={18} /> Área da Empresa
                        </button>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <Routes>
            <Route path="/" element={<AdminLayoutWrapper><DashboardPage /></AdminLayoutWrapper>} />
            <Route path="/empresas" element={<AdminLayoutWrapper><EmpresasPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/empresas/:id" element={<AdminLayoutWrapper><EmpresaFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/planos" element={<AdminLayoutWrapper><PlanosPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/planos/:id" element={<AdminLayoutWrapper><PlanoFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/assinaturas" element={<AdminLayoutWrapper><AssinaturasPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/assinaturas/:id" element={<AdminLayoutWrapper><AssinaturaFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/pagamentos" element={<AdminLayoutWrapper><PagamentosPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/pagamentos/:id" element={<AdminLayoutWrapper><PagamentoFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/usuarios" element={<AdminLayoutWrapper><UsersPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/usuarios/:id" element={<AdminLayoutWrapper><UserFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/grupos" element={<AdminLayoutWrapper><GruposPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/grupos/:id" element={<AdminLayoutWrapper><GrupoFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/setores" element={<AdminLayoutWrapper><SetoresPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/setores/:id" element={<AdminLayoutWrapper><SetorFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/modelo-categorias" element={<AdminLayoutWrapper><ModeloCategoriasPage /></AdminLayoutWrapper>} />
            <Route path="/ia-config" element={<AdminLayoutWrapper><AiConfigPage /></AdminLayoutWrapper>} />
            <Route path="/ia-consumo" element={<AdminLayoutWrapper><ConsumoIaPage /></AdminLayoutWrapper>} />
            <Route path="/ia-catalogo" element={<AdminLayoutWrapper><IaCatalogoPage /></AdminLayoutWrapper>} />
            <Route path="/greensign-config" element={<AdminLayoutWrapper><GreenSignConfigPage /></AdminLayoutWrapper>} />
            <Route path="/modelos" element={<AdminLayoutWrapper><ModelosPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/modelos/:id/campos" element={<AdminLayoutWrapper><ModeloCamposWrapper /></AdminLayoutWrapper>} />
            <Route path="/modelos/:id" element={<AdminLayoutWrapper><ModeloFormWrapper /></AdminLayoutWrapper>} />
            <Route path="/demandas" element={<AdminLayoutWrapper><TimesheetPage /></AdminLayoutWrapper>} />
            <Route path="/relatorio-horas" element={<AdminLayoutWrapper><RelatorioTimesheetPage /></AdminLayoutWrapper>} />
            <Route path="/tickets" element={<AdminLayoutWrapper><TicketsKanbanPage /></AdminLayoutWrapper>} />
            <Route path="/configuracoes-saas" element={<AdminLayoutWrapper><ConfiguracoesSaasPageWrapper /></AdminLayoutWrapper>} />
            <Route path="/videos" element={<AdminLayoutWrapper><VideosPage /></AdminLayoutWrapper>} />
            <Route path="/email-templates" element={<AdminLayoutWrapper><EmailTemplatesPage /></AdminLayoutWrapper>} />
            <Route path="/activity-logs" element={<AdminLayoutWrapper><ActivityLogsPage /></AdminLayoutWrapper>} />
            <Route path="/perfil" element={<AdminLayoutWrapper><PerfilPageWrapper /></AdminLayoutWrapper>} />
            <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
    );
};

const AdminApp: React.FC = () => {
    return (
        <BrowserRouter basename="/admin">
            <AuthProvider>
                <ToastProvider>
                    <AdminContent />
                </ToastProvider>
            </AuthProvider>
        </BrowserRouter>
    );
};

export default AdminApp;
