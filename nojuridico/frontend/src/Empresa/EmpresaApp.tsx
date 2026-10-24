import React, { useState, useEffect } from 'react';
import { BrowserRouter, Routes, Route, useNavigate, useParams, useSearchParams, Navigate } from 'react-router-dom';
import { EmpresaAuthProvider, useEmpresaAuth } from './components/EmpresaAuthContext';
import EmpresaLayout from './components/EmpresaLayout';
import CompanySelectPage from './pages/CompanySelectPage';
import { useHabilidade } from './hooks/useHabilidade';
import { Loader2 } from 'lucide-react';

// Importar componentes existentes
import Dashboard from '../../views/Dashboard';
import Parties from '../../views/Parties';
import Templates from '../../views/Templates';
import Archive from '../../views/Archive';
import Users from '../../views/Users';
import Compliance from '../../views/Compliance';
import Proxies from '../../views/Proxies';
import Tickets from '../../views/Tickets';
import GenerateWizard from '../../views/GenerateWizard';
import DeclaredRisks from '../../views/DeclaredRisks';
import GruposPage from './pages/GruposPage';
import GrupoFormPage from './pages/GrupoFormPage';
import UsuariosPage from './pages/UsuariosPage';
import UsuarioFormPage from './pages/UsuarioFormPage';
import PartesPage from './pages/PartesPage';
import ParteFormPage from './pages/ParteFormPage';
import ProcuracoesPage from './pages/ProcuracoesPage';
import ProcuracaoFormPage from './pages/ProcuracaoFormPage';
import CertidoesPage from './pages/CertidoesPage';
import CertidaoCategoriasPage from './pages/CertidaoCategoriasPage';
import CertidaoFormPage from './pages/CertidaoFormPage';
import CertidaoDossiePage from './pages/CertidaoDossiePage';
import BatchLotePage from './pages/BatchLotePage';
import ModelosPage from './pages/ModelosPage';
import BibliotecaPage from './pages/BibliotecaPage';
import ModeloFormPage from './pages/ModeloFormPage';
import ModeloCamposPage from './pages/ModeloCamposPage';
import ContratosPage from './pages/ContratosPage';
import ContratoFormPage from './pages/ContratoFormPage';
import { ArquivosPage } from './pages/ArquivosPage';
import DocumentoUploadPage from './pages/DocumentoUploadPage';
import GerarDocumentoPage from './pages/GerarDocumentoPage';
import RiscosPage from './pages/RiscosPage';
import SocietarioVisaoGeralPage from './pages/Societario/VisaoGeralPage';
import SociedadesPage from './pages/Societario/SociedadesPage';
import SociedadeFichaPage from './pages/Societario/SociedadeFichaPage';
import NovaAlteracaoIaPage from './pages/Societario/NovaAlteracaoIaPage';
import AtosPage from './pages/Societario/AtosPage';
import AtoDetalhePage from './pages/Societario/AtoDetalhePage';
import ObrigacoesPage from './pages/Societario/ObrigacoesPage';
import ObrigacaoDetalhePage from './pages/Societario/ObrigacaoDetalhePage';
import PessoasPage from './pages/Societario/PessoasPage';
import OrganogramaPage from './pages/Societario/OrganogramaPage';
import PessoaFichaPage from './pages/Societario/PessoaFichaPage';
import DashboardPage from './pages/DashboardPage';
import NotificacoesPage from './pages/NotificacoesPage';
import DashboardNotificacoesExtrajudiciaisPage from './pages/DashboardNotificacoesExtrajudiciaisPage';
import ControleNotificacoesExtrajudiciaisPage from './pages/ControleNotificacoesExtrajudiciaisPage';
import DetalhesNotificacaoExtrajudicialPage from './pages/DetalhesNotificacaoExtrajudicialPage';
import ConfiguracaoClickSignPage from './pages/ConfiguracaoClickSignPage';
import ConfiguracaoZapSignPage from './pages/ConfiguracaoZapSignPage';
import ConfiguracaoDocuSignPage from './pages/ConfiguracaoDocuSignPage';
import EmailTemplatesPage from './pages/EmailTemplatesPage';
import TicketsPage from './pages/TicketsPage';
import TicketChatPage from './pages/TicketChatPage';
import PerfilPage from './pages/PerfilPage';
import AlertaConfigPage from './pages/AlertaConfigPage';
import RiscoConfigPage from './pages/RiscoConfigPage';
import OperacaoCategoriasPage from './pages/OperacaoCategoriasPage';
import TagsPage from './pages/TagsPage';
import BrandingPage from './pages/BrandingPage';
import AiConfigPage from './pages/AiConfigPage';
import ConsumoIaPage from './pages/ConsumoIaPage';
import DocumentEditorPage from './pages/DocumentEditorPage';
import DocxTextEditorPage from './pages/DocxTextEditorPage';
import OnlyOfficeEditorPage from './pages/OnlyOfficeEditorPage';
import OnlyOfficeViewerPage from './pages/OnlyOfficeViewerPage';
import OnlyOfficePreviewTempPage from './pages/OnlyOfficePreviewTempPage';
import AccessDenied from './components/AccessDenied';

// Importar tipos e serviços
import { Party, Template, Document, Folder, Proxy, Certificate } from '../../types';
import { dbService } from '../../services/db';
import { mockParties, mockTemplates, mockDocuments, mockCertificates, mockFolders, mockUser } from '../../services/mockData';

// Wrapper para páginas com verificação de permissão
const ProtectedRoute: React.FC<{ modulo: string; habilidade?: string; children: React.ReactNode }> = ({ modulo, habilidade, children }) => {
    const navigate = useNavigate();
    const { podeAcessar, temHabilidade, temModuloPlano, isOwner, loading } = useHabilidade(
        JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}')?.id || null
    );
    const modulosBasicos = ['grupos', 'usuarios'];
    const modulosSomentePlano = ['clicksign', 'greensign', 'ia', 'tickets'];

    // Aguardar carregamento das permissões antes de bloquear
    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    const temModuloNoPlano = modulosBasicos.includes(modulo) || temModuloPlano(modulo);

    if (!temModuloNoPlano) {
        return <AccessDenied modulo={modulo} onVoltar={() => navigate('/dashboard')} />;
    }

    // Owners passam pela checagem do plano acima, mas não precisam de habilidades do grupo.
    if (isOwner || modulosSomentePlano.includes(modulo)) {
        return <>{children}</>;
    }

    if (!podeAcessar(modulo)) {
        return <AccessDenied modulo={modulo} onVoltar={() => navigate('/dashboard')} />;
    }

    // Telas que pedem uma habilidade especifica alem do modulo — caso da geracao
    // de documento, que precisa de `modelos.usar` e nao so de acesso a arquivos.
    if (habilidade && !temHabilidade(habilidade)) {
        return <AccessDenied modulo={modulo} onVoltar={() => navigate('/dashboard')} />;
    }

    return <>{children}</>;
};

// Wrapper para GrupoFormPage com params
const GrupoFormWrapper: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();

    return (
        <GrupoFormPage
            grupoId={id ? parseInt(id) : null}
            onVoltar={() => navigate('/grupos')}
            onSalvar={() => navigate('/grupos')}
        />
    );
};

// Wrapper para UsuarioFormPage com params
const UsuarioFormWrapper: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();

    return (
        <UsuarioFormPage
            usuarioId={id ? parseInt(id) : null}
            onVoltar={() => navigate('/usuarios')}
            onSalvar={() => navigate('/usuarios')}
        />
    );
};

// Wrapper para ParteFormPage com params
const ParteFormWrapper: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();

    return (
        <ParteFormPage
            parteId={id ? parseInt(id) : null}
            onVoltar={() => navigate('/partes')}
            onSalvar={() => navigate('/partes')}
        />
    );
};

// Wrapper para ProcuracaoFormPage com params
const ProcuracaoFormWrapper: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();

    return (
        <ProcuracaoFormPage
            procuracaoId={id ? parseInt(id) : null}
            onVoltar={() => navigate('/procuracoes')}
            onSalvar={() => navigate('/procuracoes')}
            onCriar={(novoProcuracaoId) => navigate(`/procuracoes/${novoProcuracaoId}`)}
        />
    );
};

// Wrapper para CertidaoFormPage com params
const CertidaoFormWrapper: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();

    // Certidão nova aberta de dentro de um dossiê/painel (T1/T2):
    // `parte_id`/`nome`/`documento`/`tipo` pré-selecionam o titular e
    // `tipo_id`/`tipo_nome` pré-selecionam o tipo no formulário.
    const parteIdInicial = !id ? searchParams.get('parte_id') : null;
    const initialTitular = parteIdInicial ? {
        id: Number(parteIdInicial),
        nome: searchParams.get('nome') || '',
        documento: searchParams.get('documento') || null,
        tipo: (searchParams.get('tipo') === 'pf' ? 'pf' : 'pj') as 'pf' | 'pj',
    } : null;
    const tipoIdInicial = !id ? searchParams.get('tipo_id') : null;
    const initialTipo = tipoIdInicial ? { id: Number(tipoIdInicial), nome: searchParams.get('tipo_nome') || '' } : null;

    return (
        <CertidaoFormPage
            certidaoId={id ? parseInt(id) : null}
            initialTitular={initialTitular}
            initialTipo={initialTipo}
            onVoltar={() => navigate('/certidoes')}
            onSalvar={() => navigate('/certidoes')}
            onCriar={(novoCertidaoId) => navigate(`/certidoes/${novoCertidaoId}`)}
        />
    );
};

// Wrapper para ModeloFormPage com params
const ModeloFormWrapper: React.FC = () => {
    return <ModeloFormPage />;
};

// Wrapper para TicketChatPage com params
const TicketChatWrapper: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();

    return (
        <TicketChatPage
            ticketId={parseInt(id || '0')}
            onBack={() => navigate('/tickets')}
        />
    );
};

const EmpresaMainContent: React.FC = () => {
    const { empresaAtiva, isAuthenticated, loading } = useEmpresaAuth();
    const navigate = useNavigate();

    // Hook de permissões
    const { loading: loadingPermissoes } = useHabilidade(empresaAtiva?.id || null);

    const [isDbReady, setIsDbReady] = useState(false);

    // Estados de dados
    const [parties, setParties] = useState<Party[]>([]);
    const [templates, setTemplates] = useState<Template[]>([]);
    const [documents, setDocuments] = useState<Document[]>([]);
    const [folders, setFolders] = useState<Folder[]>([]);
    const [proxies, setProxies] = useState<Proxy[]>([]);
    const [certificates, setCertificates] = useState<Certificate[]>([]);

    // Redirecionar se nao autenticado, preservando o caminho atual em ?redirect=
    // para o login devolver o usuario aqui depois.
    useEffect(() => {
        if (!loading && !isAuthenticated) {
            const currentPath = window.location.pathname.replace(/^\/empresa/, '') + window.location.search;
            const redirectQs = currentPath && currentPath !== '/' ? `?redirect=${encodeURIComponent(currentPath)}` : '';
            window.location.href = `/login${redirectQs}`;
        }
    }, [loading, isAuthenticated]);

    useEffect(() => {
        if (!loading && empresaAtiva && empresaAtiva.ativo && empresaAtiva.tem_assinatura_ativa === false) {
            window.location.href = `/checkout?modo=renovacao&empresa_id=${empresaAtiva.id}`;
        }
    }, [loading, empresaAtiva]);

    // Carregar dados do IndexedDB
    useEffect(() => {
        if (!empresaAtiva) return;

        const init = async () => {
            await dbService.init();

            let p = await dbService.getAll<Party>('parties');
            let t = await dbService.getAll<Template>('templates');
            let d = await dbService.getAll<Document>('documents');
            let f = await dbService.getAll<Folder>('folders');
            let certs = await dbService.getAll<Certificate>('certificates');
            let prx = await dbService.getAll<Proxy>('proxies');

            // Se o banco estiver vazio, semear dados de exemplo
            if (p.length === 0 || t.length === 0 || d.length === 0 || f.length === 0 || certs.length === 0) {
                await Promise.all([
                    dbService.clearStore('parties'),
                    dbService.clearStore('templates'),
                    dbService.clearStore('documents'),
                    dbService.clearStore('folders'),
                    dbService.clearStore('certificates'),
                    dbService.clearStore('proxies'),
                    dbService.clearStore('users'),
                ]);

                for (const party of mockParties) await dbService.save('parties', party);
                for (const template of mockTemplates) await dbService.save('templates', template);
                for (const doc of mockDocuments) await dbService.save('documents', doc);
                for (const cert of mockCertificates) await dbService.save('certificates', cert);
                for (const folder of mockFolders) await dbService.save('folders', folder);
                await dbService.save('users', mockUser);

                p = await dbService.getAll<Party>('parties');
                t = await dbService.getAll<Template>('templates');
                d = await dbService.getAll<Document>('documents');
                f = await dbService.getAll<Folder>('folders');
                certs = await dbService.getAll<Certificate>('certificates');
                prx = await dbService.getAll<Proxy>('proxies');
            }

            setParties(p);
            setTemplates(t);
            setDocuments(d);
            setFolders(f);
            setCertificates(certs);
            setProxies(prx);
            setIsDbReady(true);
        };

        init();
    }, [empresaAtiva]);

    const handleSaveDocument = async (doc: Document) => {
        await dbService.save('documents', doc);
        setDocuments(prev => prev.find(it => it.id === doc.id) ? prev.map(it => it.id === doc.id ? doc : it) : [doc, ...prev]);
    };

    // Verificar loading — inclui o instante entre logout() limpar o estado e o
    // useEffect acima disparar o redirect pra /login, pra não piscar a tela de
    // seleção de empresa (ou qualquer outra coisa) nesse intervalo.
    if (loading || loadingPermissoes || !isAuthenticated) {
        return (
            <div className="ds min-h-screen flex items-center justify-center bg-background">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    // Se não tiver empresa selecionada, mostrar seleção
    if (!empresaAtiva) {
        return <CompanySelectPage />;
    }

    // Aguardar DB
    if (!isDbReady) {
        return (
            <div className="ds min-h-screen flex items-center justify-center bg-background">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    return (
        <EmpresaLayout>
            <Routes>
                <Route path="/" element={<DashboardPage />} />
                <Route path="/dashboard" element={<DashboardPage />} />
                <Route path="/notificacoes" element={<NotificacoesPage />} />
                <Route path="/notificacoes-digitais" element={<Navigate to="/notificacoes-extrajudiciais" replace />} />
                <Route path="/notificacoes-extrajudiciais" element={
                    <ProtectedRoute modulo="greensign">
                        <DashboardNotificacoesExtrajudiciaisPage />
                    </ProtectedRoute>
                } />
                <Route path="/notificacoes-extrajudiciais/controle" element={
                    <ProtectedRoute modulo="greensign">
                        <ControleNotificacoesExtrajudiciaisPage />
                    </ProtectedRoute>
                } />
                <Route path="/notificacoes-extrajudiciais/:id" element={
                    <ProtectedRoute modulo="greensign">
                        <DetalhesNotificacaoExtrajudicialPage />
                    </ProtectedRoute>
                } />
                <Route path="/partes" element={
                    <ProtectedRoute modulo="partes">
                        <PartesPage
                            onNavigate={(view, params) => {
                                if (view === 'parte_form') {
                                    const parteId = params?.parteId;
                                    navigate(parteId ? `/partes/${parteId}` : '/partes/nova');
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/partes/nova" element={
                    <ProtectedRoute modulo="partes">
                        <ParteFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/partes/:id" element={
                    <ProtectedRoute modulo="partes">
                        <ParteFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/procuracoes" element={
                    <ProtectedRoute modulo="procuracoes">
                        <ProcuracoesPage
                            onNavigate={(view, params) => {
                                if (view === 'procuracao_form') {
                                    const procuracaoId = params?.procuracaoId;
                                    navigate(procuracaoId ? `/procuracoes/${procuracaoId}` : '/procuracoes/nova');
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/procuracoes/nova" element={
                    <ProtectedRoute modulo="procuracoes">
                        <ProcuracaoFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/procuracoes/:id" element={
                    <ProtectedRoute modulo="procuracoes">
                        <ProcuracaoFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/certidoes" element={
                    <ProtectedRoute modulo="certidoes">
                        <CertidoesPage
                            onNavigate={(view, params) => {
                                if (view === 'certidao_form') {
                                    const certidaoId = params?.certidaoId as number | null | undefined;
                                    if (certidaoId) {
                                        navigate(`/certidoes/${certidaoId}`);
                                        return;
                                    }
                                    // Titular da pasta aberta (se houver) vai como query string
                                    // pra pré-selecionar no formulário de criação.
                                    const parteInicial = params?.parteInicial as { id: number; nome: string; documento: string | null; tipo: string } | undefined;
                                    if (parteInicial) {
                                        const qs = new URLSearchParams({
                                            parte_id: String(parteInicial.id),
                                            nome: parteInicial.nome,
                                            documento: parteInicial.documento || '',
                                            tipo: parteInicial.tipo,
                                        });
                                        navigate(`/certidoes/nova?${qs.toString()}`);
                                    } else {
                                        navigate('/certidoes/nova');
                                    }
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/certidoes/nova" element={
                    <ProtectedRoute modulo="certidoes">
                        <CertidaoFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/certidoes/lote" element={
                    <ProtectedRoute modulo="certidoes">
                        <BatchLotePage />
                    </ProtectedRoute>
                } />
                <Route path="/certidoes/empresa/:parteId" element={
                    <ProtectedRoute modulo="certidoes">
                        <CertidaoDossiePage />
                    </ProtectedRoute>
                } />
                {/* Rota própria e estável para o catálogo de tipos -- registrada
                    ANTES de "/certidoes/:id" de propósito: sem ela, o React
                    Router acaba entendendo "tipos" como um :id numérico e
                    abrindo o formulário de certidão em vez do catálogo. */}
                <Route path="/certidoes/tipos" element={
                    <ProtectedRoute modulo="certidoes">
                        <CertidaoCategoriasPage
                            onNavigate={(page) => {
                                if (page === 'certidoes') {
                                    navigate('/certidoes');
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                {/* Rota antiga (era "Categorias de certidões") -- mantida como
                    redirect pra não quebrar links/favoritos existentes. */}
                <Route path="/certidoes/categorias" element={<Navigate to="/certidoes/tipos" replace />} />
                <Route path="/certidoes/:id" element={
                    <ProtectedRoute modulo="certidoes">
                        <CertidaoFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/riscos" element={
                    <ProtectedRoute modulo="riscos">
                        <RiscosPage />
                    </ProtectedRoute>
                } />
                {/* Módulo Societário. `modulo="societario"` cobre plano + habilidade;
                    as ações de escrita de cada tela conferem `societario.cadastrar`,
                    `.editar` e `.excluir` por conta própria. */}
                <Route path="/societario" element={
                    <ProtectedRoute modulo="societario">
                        <SocietarioVisaoGeralPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/sociedades" element={
                    <ProtectedRoute modulo="societario">
                        <SociedadesPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/sociedades/:id" element={
                    <ProtectedRoute modulo="societario">
                        <SociedadeFichaPage />
                    </ProtectedRoute>
                } />
                {/* C1/C2 da fatia C: "Nova Alteração com IA". `?ato_id=` (opcional)
                    é o segundo ponto de entrada — de dentro de um ato em rascunho. */}
                <Route path="/societario/sociedades/:id/nova-alteracao-ia" element={
                    <ProtectedRoute modulo="societario">
                        <NovaAlteracaoIaPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/atos" element={
                    <ProtectedRoute modulo="societario">
                        <AtosPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/atos/:id" element={
                    <ProtectedRoute modulo="societario">
                        <AtoDetalhePage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/obrigacoes" element={
                    <ProtectedRoute modulo="societario">
                        <ObrigacoesPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/obrigacoes/:id" element={
                    <ProtectedRoute modulo="societario">
                        <ObrigacaoDetalhePage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/pessoas" element={
                    <ProtectedRoute modulo="societario">
                        <PessoasPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/pessoas/:parteId" element={
                    <ProtectedRoute modulo="societario">
                        <PessoaFichaPage />
                    </ProtectedRoute>
                } />
                <Route path="/societario/organograma" element={
                    <ProtectedRoute modulo="societario">
                        <OrganogramaPage />
                    </ProtectedRoute>
                } />
                <Route path="/tickets" element={
                    <ProtectedRoute modulo="tickets">
                        <TicketsPage
                            onNavigate={(view, params) => {
                                if (view === 'ticket_chat') {
                                    const ticketId = params?.ticketId;
                                    navigate(`/tickets/${ticketId}`);
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/tickets/:id" element={
                    <ProtectedRoute modulo="tickets">
                        <TicketChatWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/perfil" element={<PerfilPage />} />
                <Route path="/gerar" element={
                    <ProtectedRoute modulo="contratos">
                        <GenerateWizard
                            templates={templates}
                            parties={parties}
                            onComplete={handleSaveDocument}
                            onCancel={() => navigate('/dashboard')}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/modelos" element={
                    <ProtectedRoute modulo="modelos">
                        <ModelosPage
                            onNavigate={(view, params) => {
                                if (view === 'modelo_form') {
                                    const modeloId = params?.modeloId;
                                    navigate(modeloId ? `/modelos/${modeloId}` : '/modelos/novo');
                                } else if (view === 'modelo_campos') {
                                    const modeloId = params?.modeloId;
                                    navigate(`/modelos/${modeloId}/campos`);
                                } else if (view === 'biblioteca') {
                                    navigate('/modelos/biblioteca');
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/modelos/novo" element={
                    <ProtectedRoute modulo="modelos">
                        <ModeloFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/modelos/biblioteca" element={
                    <ProtectedRoute modulo="modelos" habilidade="modelos.visualizar">
                        <BibliotecaPage />
                    </ProtectedRoute>
                } />
                <Route path="/modelos/:id" element={
                    <ProtectedRoute modulo="modelos">
                        <ModeloFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/modelos/:id/campos" element={
                    <ProtectedRoute modulo="modelos">
                        <ModeloCamposPage />
                    </ProtectedRoute>
                } />
                <Route path="/contratos" element={<Navigate to="/arquivos" replace />} />
                <Route path="/contratos/novo" element={<Navigate to="/arquivos" replace />} />
                <Route path="/contratos/:id" element={<Navigate to="/arquivos" replace />} />
                <Route path="/contratos/:id/editar" element={<Navigate to="/arquivos" replace />} />
                <Route path="/arquivos" element={
                    <ProtectedRoute modulo="arquivos">
                        <ArquivosPage />
                    </ProtectedRoute>
                } />
                <Route path="/arquivos/upload" element={
                    <ProtectedRoute modulo="arquivos">
                        <DocumentoUploadPage />
                    </ProtectedRoute>
                } />
                <Route path="/arquivos/gerar" element={
                    <ProtectedRoute modulo="arquivos" habilidade="modelos.usar">
                        <GerarDocumentoPage />
                    </ProtectedRoute>
                } />
                <Route path="/documentos/:id/editar" element={
                    <ProtectedRoute modulo="arquivos">
                        <DocumentEditorPage />
                    </ProtectedRoute>
                } />
                <Route path="/documentos/:id/editar-texto-docx" element={
                    <ProtectedRoute modulo="arquivos">
                        <DocxTextEditorPage />
                    </ProtectedRoute>
                } />
                <Route path="/documentos/:id/editar-onlyoffice" element={
                    <ProtectedRoute modulo="arquivos">
                        <OnlyOfficeEditorPage />
                    </ProtectedRoute>
                } />
                <Route path="/documentos/:id/preview-onlyoffice" element={
                    <ProtectedRoute modulo="arquivos">
                        <OnlyOfficeViewerPage />
                    </ProtectedRoute>
                } />
                <Route path="/modelos/:id/preview-onlyoffice" element={
                    <ProtectedRoute modulo="modelos">
                        <OnlyOfficeViewerPage />
                    </ProtectedRoute>
                } />
                <Route path="/documentos/:id/ar-digital/:envioId/laudo-onlyoffice" element={
                    <ProtectedRoute modulo="greensign">
                        <OnlyOfficeViewerPage />
                    </ProtectedRoute>
                } />
                <Route path="/modelos/:id/editar-onlyoffice" element={
                    <ProtectedRoute modulo="modelos">
                        <OnlyOfficeEditorPage />
                    </ProtectedRoute>
                } />
                <Route path="/documentos/preview-temp/:token" element={
                    <ProtectedRoute modulo="arquivos">
                        <OnlyOfficePreviewTempPage />
                    </ProtectedRoute>
                } />
                <Route path="/configuracoes/clicksign" element={
                    <ProtectedRoute modulo="clicksign">
                        <ConfiguracaoClickSignPage />
                    </ProtectedRoute>
                } />
                <Route path="/configuracoes/zapsign" element={
                    <ProtectedRoute modulo="clicksign">
                        <ConfiguracaoZapSignPage />
                    </ProtectedRoute>
                } />
                <Route path="/configuracoes/docusign" element={
                    <ProtectedRoute modulo="clicksign">
                        <ConfiguracaoDocuSignPage />
                    </ProtectedRoute>
                } />
                <Route path="/configuracoes/email-templates" element={<EmailTemplatesPage />} />
                <Route path="/configuracoes/alertas" element={<AlertaConfigPage />} />
                <Route path="/configuracoes/risco" element={<RiscoConfigPage />} />
                <Route path="/configuracoes/categorias-operacao" element={
                    <ProtectedRoute modulo="arquivos">
                        <OperacaoCategoriasPage />
                    </ProtectedRoute>
                } />
                {/* Tags (Ajustes 09/26): catálogo transversal a documentos/procurações/
                    notificações extrajudiciais — o backend libera listar/editar o
                    catálogo para quem tem `editar` de QUALQUER um dos três módulos
                    (ver TagController::podeEmAlgumModulo). Gateado aqui por "arquivos",
                    mesmo padrão de categorias-operacao: "documentos" é o módulo de
                    prioridade especial do pedido do cliente, e quem não tem nem esse
                    também dificilmente teria procurações/notificações. */}
                <Route path="/configuracoes/tags" element={
                    <ProtectedRoute modulo="arquivos">
                        <TagsPage />
                    </ProtectedRoute>
                } />
                <Route path="/configuracoes/branding" element={<BrandingPage />} />
                <Route path="/configuracoes/ia" element={
                    <ProtectedRoute modulo="ia">
                        <AiConfigPage />
                    </ProtectedRoute>
                } />
                <Route path="/ia/consumo" element={
                    <ProtectedRoute modulo="ia">
                        <ConsumoIaPage />
                    </ProtectedRoute>
                } />
                <Route path="/usuarios" element={
                    <ProtectedRoute modulo="usuarios">
                        <UsuariosPage
                            onNavigate={(view, params) => {
                                if (view === 'usuario_form') {
                                    const usuarioId = params?.usuarioId;
                                    navigate(usuarioId ? `/usuarios/${usuarioId}` : '/usuarios/novo');
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/usuarios/novo" element={
                    <ProtectedRoute modulo="usuarios">
                        <UsuarioFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/usuarios/:id" element={
                    <ProtectedRoute modulo="usuarios">
                        <UsuarioFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/grupos" element={
                    <ProtectedRoute modulo="grupos">
                        <GruposPage
                            onNavigate={(view, params) => {
                                if (view === 'grupo_form') {
                                    const grupoId = params?.grupoId;
                                    navigate(grupoId ? `/grupos/${grupoId}` : '/grupos/novo');
                                }
                            }}
                        />
                    </ProtectedRoute>
                } />
                <Route path="/grupos/novo" element={
                    <ProtectedRoute modulo="grupos">
                        <GrupoFormWrapper />
                    </ProtectedRoute>
                } />
                <Route path="/grupos/:id" element={
                    <ProtectedRoute modulo="grupos">
                        <GrupoFormWrapper />
                    </ProtectedRoute>
                } />
            </Routes>
        </EmpresaLayout>
    );
};

import ImpersonatePage from './pages/ImpersonatePage';
import { Toaster } from '../components/ui/sonner';

const EmpresaApp: React.FC = () => {
    return (
        <BrowserRouter basename="/empresa">
            <EmpresaAuthProvider>
                <Routes>
                    {/* Rota de impersonate fora do layout protegido */}
                    <Route path="/impersonate/:token" element={<ImpersonatePage />} />
                    {/* Demais rotas */}
                    <Route path="/*" element={<EmpresaMainContent />} />
                </Routes>
                <Toaster />
            </EmpresaAuthProvider>
        </BrowserRouter>
    );
};

export default EmpresaApp;
