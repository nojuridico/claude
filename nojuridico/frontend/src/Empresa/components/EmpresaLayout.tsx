import React, { useState, useEffect } from 'react';
import { useNavigate, useLocation } from 'react-router-dom';
import { useEmpresaAuth } from './EmpresaAuthContext';
import { useHabilidade } from '../hooks/useHabilidade';
import type { LucideIcon } from 'lucide-react';
import {
    LayoutDashboard,
    Users,
    FileText,
    Archive,
    Scale,
    AlertTriangle,
    ShieldCheck,
    FileCheck,
    Ticket,
    Shield,
    Building2,
    RefreshCw,
    Bell,
    User as UserIcon,
    Copy,
    Folder,
    Bot,
    Plug,
    Palette,
    Send,
    Briefcase,
    Landmark,
    LayoutList,
    FileStack,
    CalendarClock,
    Network,
    Tag as TagIcon
} from 'lucide-react';
import { UserProfile } from '../../../types';
import HelpFloatingButton from '../../components/HelpFloatingButton';
import AiAssistantPanel from './AiAssistantPanel';
import EmailVerificacaoBanner from './EmailVerificacaoBanner';
import { useSaasConfig } from '../../hooks/useSaasConfig';
import AppShell, { type AppShellNavItem } from '../../components/shell/AppShell';

interface EmpresaLayoutProps {
    children: React.ReactNode;
}

interface SubMenuItem {
    id: string;
    path: string;
    label: string;
    icon: LucideIcon;
    modulo: string | null;
    moduloPlano?: string | null; // Módulo do plano que precisa ter
}

interface MenuItem {
    id: string;
    path: string;
    label: string;
    icon: LucideIcon;
    modulo: string | null;
    moduloPlano?: string | null; // Módulo do plano que precisa ter
    children?: SubMenuItem[];
}

interface Notificacao {
    id: number;
    titulo: string;
    mensagem: string;
    tipo?: string;
    ticket_id?: number | null;
    procuracao_id?: number | null;
    certidao_id?: number | null;
    obrigacao_id?: number | null;
    deep_link?: string | null;
    lida: boolean;
    created_at: string;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

// Pages already migrated onto the `.ds` design system tokens — the legacy
// "empresa-panel" class (index.html) sets a paper-cream background and
// hijacks the `bg-primary`/`text-primary` utility classes shadcn primitives
// rely on, so migrated pages must opt out of it rather than fight it.
// Patterns (not a plain Set) because several migrated routes carry a
// dynamic `:id` segment (e.g. "/certidoes/42").
const MIGRATED_PATH_PATTERNS: RegExp[] = [
    /^\/$/,
    /^\/dashboard$/,
    /^\/arquivos$/,
    /^\/arquivos\/upload$/,
    /^\/arquivos\/gerar$/,
    /^\/partes$/,
    /^\/modelos$/,
    /^\/modelos\/novo$/,
    /^\/modelos\/\d+$/,
    /^\/modelos\/\d+\/campos$/,
    /^\/usuarios$/,
    /^\/usuarios\/novo$/,
    /^\/usuarios\/\d+$/,
    /^\/grupos$/,
    /^\/grupos\/novo$/,
    /^\/grupos\/\d+$/,
    /^\/procuracoes$/,
    /^\/procuracoes\/nova$/,
    /^\/procuracoes\/\d+$/,
    /^\/partes\/nova$/,
    /^\/partes\/\d+$/,
    /^\/tickets$/,
    /^\/certidoes$/,
    /^\/certidoes\/tipos$/,
    // Rota antiga (redireciona pra /certidoes/tipos) -- mantida na lista só pra
    // não piscar o fundo bege durante o instante do redirect.
    /^\/certidoes\/categorias$/,
    /^\/certidoes\/nova$/,
    /^\/certidoes\/lote$/,
    /^\/certidoes\/empresa\/\d+$/,
    /^\/perfil$/,
    /^\/configuracoes\/alertas$/,
    /^\/configuracoes\/risco$/,
    /^\/configuracoes\/email-templates$/,
    /^\/configuracoes\/branding$/,
    /^\/certidoes\/\d+$/,
    /^\/notificacoes$/,
    /^\/notificacoes-extrajudiciais$/,
    /^\/notificacoes-extrajudiciais\/controle$/,
    /^\/notificacoes-extrajudiciais\/\d+$/,
    /^\/riscos$/,
    /^\/configuracoes\/docusign$/,
    /^\/configuracoes\/clicksign$/,
    /^\/configuracoes\/zapsign$/,
    /^\/configuracoes\/ia$/,
    /^\/ia\/consumo$/,
    /^\/tickets\/[^/]+$/,
    /^\/documentos\/\d+\/editar$/,
    /^\/societario$/,
    /^\/societario\/sociedades$/,
    /^\/societario\/sociedades\/\d+$/,
    /^\/societario\/atos$/,
    /^\/societario\/atos\/\d+$/,
    /^\/societario\/pessoas$/,
    /^\/societario\/pessoas\/\d+$/,
    // Ajustes 09/26: telas apontadas pelo cliente (fundo bege + fonte antiga)
    // mais as demais rotas que já estavam no DS (PageHeader + tokens) e
    // ainda carregavam o wrapper legado sem necessidade.
    /^\/societario\/obrigacoes$/,
    /^\/societario\/obrigacoes\/\d+$/,
    /^\/societario\/organograma$/,
    /^\/societario\/sociedades\/\d+\/nova-alteracao-ia$/,
    /^\/modelos\/biblioteca$/,
    /^\/configuracoes\/categorias-operacao$/,
    /^\/configuracoes\/tags$/,
];

const isMigratedPath = (pathname: string): boolean =>
    MIGRATED_PATH_PATTERNS.some((pattern) => pattern.test(pathname));

const EmpresaLayout: React.FC<EmpresaLayoutProps> = ({ children }) => {
    const { user, empresaAtiva, empresas, trocarEmpresa, logout } = useEmpresaAuth();
    const { podeAcessar, temModuloPlano, isOwner } = useHabilidade(empresaAtiva?.id || null);
    const navigate = useNavigate();
    const location = useLocation();
    const { logoUrl, nomeSistema: configNomeSistema, telefone: configTelefone } = useSaasConfig();

    // Notificações
    const [notificacoes, setNotificacoes] = useState<Notificacao[]>([]);
    const getToken = () => localStorage.getItem('empresa_token');

    // Agrupado por área — antes era uma lista plana de 10 itens no mesmo nível
    // (mesmo padrão de reorganização já aplicado no AdminLayout).
    const menuItems: MenuItem[] = [
        { id: 'dashboard', path: '/dashboard', label: 'DASHBOARD', icon: LayoutDashboard, modulo: null },
        { id: 'parties', path: '/partes', label: 'PARTES', icon: Users, modulo: 'partes', moduloPlano: 'partes' },
        { id: 'proxies', path: '/procuracoes', label: 'PROCURAÇÕES', icon: FileCheck, modulo: 'procuracoes', moduloPlano: 'procuracoes' },
        {
            id: 'compliance',
            path: '/certidoes',
            label: 'CERTIDÕES',
            icon: ShieldCheck,
            modulo: 'certidoes',
            moduloPlano: 'certidoes',
            children: [
                { id: 'certidoes_lista', path: '/certidoes', label: 'MINHAS CERTIDÕES', icon: ShieldCheck, modulo: 'certidoes', moduloPlano: 'certidoes' },
                { id: 'certidoes_tipos', path: '/certidoes/tipos', label: 'TIPOS DE CERTIDÃO', icon: Folder, modulo: 'certidoes', moduloPlano: 'certidoes' },
            ]
        },
        {
            id: 'documentos',
            path: '/arquivos',
            label: 'DOCUMENTOS',
            icon: Scale,
            modulo: null,
            moduloPlano: 'contratos',
            children: [
                { id: 'documents', path: '/arquivos', label: 'MEUS DOCUMENTOS', icon: Archive, modulo: null, moduloPlano: 'contratos' },
                { id: 'templates', path: '/modelos', label: 'MODELOS', icon: FileText, modulo: null, moduloPlano: 'contratos' },
            ]
        },
        {
            id: 'societario',
            path: '/societario',
            label: 'SOCIETÁRIO',
            icon: Landmark,
            modulo: 'societario',
            moduloPlano: 'societario',
            children: [
                { id: 'societario_visao_geral', path: '/societario', label: 'VISÃO GERAL', icon: LayoutList, modulo: 'societario', moduloPlano: 'societario' },
                { id: 'societario_sociedades', path: '/societario/sociedades', label: 'SOCIEDADES', icon: Landmark, modulo: 'societario', moduloPlano: 'societario' },
                { id: 'societario_atos', path: '/societario/atos', label: 'ATOS', icon: FileStack, modulo: 'societario', moduloPlano: 'societario' },
                { id: 'societario_obrigacoes', path: '/societario/obrigacoes', label: 'OBRIGAÇÕES', icon: CalendarClock, modulo: 'societario', moduloPlano: 'societario' },
                { id: 'societario_pessoas', path: '/societario/pessoas', label: 'PESSOAS', icon: Users, modulo: 'societario', moduloPlano: 'societario' },
                { id: 'societario_organograma', path: '/societario/organograma', label: 'ORGANOGRAMA', icon: Network, modulo: 'societario', moduloPlano: 'societario' },
            ]
        },
        // `modulo` preenchido de proposito: sem ele o item aparecia para todo
        // nao-owner de empresa com GreenSign no plano e o clique caia numa tela
        // de "sem permissao". O prefixo da habilidade e diferente do modulo do
        // plano — o mapeamento vive em useHabilidade::moduloDoPlano.
        { id: 'notificacoes-extrajudiciais', path: '/notificacoes-extrajudiciais', label: 'NOTIFICAÇÕES', icon: Send, modulo: 'notificacoes_extrajudiciais', moduloPlano: 'greensign' },
        { id: 'ia-consumo', path: '/ia/consumo', label: 'ASSISTENTE DE IA', icon: Bot, modulo: null, moduloPlano: 'ia' },
        {
            id: 'equipe',
            path: '/usuarios',
            label: 'EQUIPE',
            icon: Users,
            modulo: null,
            children: [
                { id: 'users', path: '/usuarios', label: 'USUÁRIOS', icon: Users, modulo: 'usuarios' },
                { id: 'grupos', path: '/grupos', label: 'GRUPOS', icon: Shield, modulo: 'grupos' },
                { id: 'tickets', path: '/tickets', label: 'TICKETS', icon: Ticket, modulo: null, moduloPlano: 'tickets' },
            ]
        },
        {
            id: 'integracoes',
            path: '/configuracoes',
            label: 'INTEGRAÇÕES',
            icon: Plug,
            modulo: null,
            children: [
                { id: 'clicksign', path: '/configuracoes/clicksign', label: 'CLICKSIGN', icon: FileCheck, modulo: null, moduloPlano: 'clicksign' },
                { id: 'zapsign', path: '/configuracoes/zapsign', label: 'ZAPSIGN', icon: FileCheck, modulo: null, moduloPlano: 'clicksign' },
                { id: 'docusign', path: '/configuracoes/docusign', label: 'DOCUSIGN', icon: FileCheck, modulo: null, moduloPlano: 'clicksign' },
            ]
        },
        {
            id: 'configuracoes',
            path: '/configuracoes',
            label: 'CONFIGURAÇÕES',
            icon: Shield,
            modulo: null,
            children: [
                { id: 'alertas', path: '/configuracoes/alertas', label: 'ALERTAS', icon: Bell, modulo: null },
                { id: 'risco', path: '/configuracoes/risco', label: 'CRITÉRIO DE RISCO', icon: AlertTriangle, modulo: null },
                { id: 'categorias-operacao', path: '/configuracoes/categorias-operacao', label: 'CATEGORIAS DE OPERAÇÃO', icon: Briefcase, modulo: null, moduloPlano: 'contratos' },
                // Ajustes 09/26: catálogo de tags, transversal a documentos/procurações/
                // notificações extrajudiciais — mesmo `moduloPlano` de categorias-operacao
                // (ver comentário da rota em EmpresaApp.tsx).
                { id: 'tags', path: '/configuracoes/tags', label: 'TAGS', icon: TagIcon, modulo: null, moduloPlano: 'contratos' },
                { id: 'branding', path: '/configuracoes/branding', label: 'MARCA', icon: Palette, modulo: null },
                // Voltou com o modelo hibrido (Fatia C, T0): e aqui que a
                // empresa escolhe entre a propria chave da OpenAI e os
                // creditos da NoJuridico.
                { id: 'ia-config', path: '/configuracoes/ia', label: 'IA', icon: Bot, modulo: null, moduloPlano: 'ia' },
                { id: 'perfil', path: '/perfil', label: 'MEU PERFIL', icon: UserIcon, modulo: null },
            ]
        },
    ];

    // Buscar notificações da empresa
    const carregarNotificacoes = async () => {
        if (!empresaAtiva?.id) return;
        try {
            const response = await fetch(`${API_URL}/empresa/notificacoes`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': JSON.stringify({ id: empresaAtiva.id })
                },
            });
            if (response.ok) {
                const data = await response.json();
                setNotificacoes(data.data || data || []);
            }
        } catch (error) {
            console.error('Erro ao carregar notificações:', error);
        }
    };

    // Marcar como lida
    const marcarComoLida = async (id: number) => {
        try {
            const response = await fetch(`${API_URL}/empresa/notificacoes/${id}/lida`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': JSON.stringify({ id: empresaAtiva?.id })
                },
            });
            if (response.ok) {
                setNotificacoes(prev => prev.map(n => n.id === id ? { ...n, lida: true } : n));
            }
        } catch (error) {
            console.error('Erro:', error);
        }
    };

    // Marcar todas como lidas
    const marcarTodasComoLidas = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/notificacoes/marcar-todas-lidas`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': JSON.stringify({ id: empresaAtiva?.id })
                },
            });
            if (response.ok) {
                setNotificacoes(prev => prev.map(n => ({ ...n, lida: true })));
            }
        } catch (error) {
            console.error('Erro:', error);
        }
    };

    useEffect(() => {
        carregarNotificacoes();
        const interval = setInterval(carregarNotificacoes, 30000);
        return () => clearInterval(interval);
    }, [empresaAtiva?.id]);

    const getNotificacaoRoute = (notif: Notificacao): string => {
        if (notif.deep_link) return notif.deep_link;
        if (notif.certidao_id) return '/certidoes';
        if (notif.procuracao_id) return '/procuracoes';
        if (notif.obrigacao_id) return '/arquivos';
        if (notif.ticket_id) return '/tickets';
        if (notif.tipo?.includes('certidao') || notif.tipo?.includes('certidão')) return '/certidoes';
        if (notif.tipo?.includes('procuracao') || notif.tipo?.includes('procuração')) return '/procuracoes';
        if (notif.tipo?.includes('obrigacao') || notif.tipo?.includes('obrigação')) return '/arquivos';
        if (notif.tipo?.includes('ticket')) return '/tickets';
        return '/dashboard';
    };

    const handleNotificationClick = (n: Notificacao) => {
        navigate(getNotificacaoRoute(n));
    };

    const naoLidas = notificacoes.filter(n => !n.lida).length;

    // Verifica se pode acessar o menu (verifica habilidades E módulos do plano)
    const podeAcessarMenu = (item: MenuItem): boolean => {
        // Primeiro verifica se o plano tem o módulo (se especificado)
        if (item.moduloPlano && !temModuloPlano(item.moduloPlano)) {
            return false;
        }

        if (item.children) {
            return item.children.some(child => {
                // Verifica módulo do plano para o filho
                if (child.moduloPlano && !temModuloPlano(child.moduloPlano)) {
                    return false;
                }
                // Verifica habilidade
                return !child.modulo || podeAcessar(child.modulo);
            });
        }
        if (!item.modulo) return true;
        return podeAcessar(item.modulo);
    };

    // Filtra menus por permissão
    const menusVisiveis = menuItems.filter(item => podeAcessarMenu(item));

    const getActiveTab = () => {
        const path = location.pathname;

        // Verificar submenus primeiro - ordenar por tamanho de path (mais específico primeiro)
        for (const item of menuItems) {
            if (item.children) {
                const sortedChildren = [...item.children].sort((a, b) => b.path.length - a.path.length);
                for (const child of sortedChildren) {
                    if (path.startsWith(child.path)) {
                        return child.id;
                    }
                }
            }
            if (path.startsWith(item.path) && !item.children) {
                return item.id;
            }
        }
        return 'dashboard';
    };

    const userProfile: UserProfile = isOwner ? UserProfile.ADMIN : UserProfile.USER;

    const activeTab = getActiveTab();

    const appShellNavItems: AppShellNavItem[] = menusVisiveis.map((item) => ({
        id: item.id,
        label: item.label,
        icon: item.icon,
        href: item.path,
        active: activeTab === item.id,
        children: item.children
            ?.filter((child) => {
                if (child.moduloPlano && !temModuloPlano(child.moduloPlano)) return false;
                return !child.modulo || podeAcessar(child.modulo);
            })
            .map((child) => ({
                id: child.id,
                label: child.label,
                icon: child.icon,
                href: child.path,
                active: activeTab === child.id,
            })),
    }));

    const handleNavigate = ({ href }: { id: string; href?: string }) => {
        if (href) navigate(href);
    };

    const headerLeft = (
        <div className="flex items-center gap-3">
            <div className="flex shrink-0 items-center gap-3 rounded-lg border border-border bg-background px-3 py-2 sm:min-w-72">
                <div className="flex size-7 shrink-0 items-center justify-center rounded-md bg-primary text-primary-foreground">
                    <Building2 size={14} />
                </div>
                <div className="flex shrink-0 flex-col">
                    <span className="text-xs leading-tight font-semibold">
                        {empresaAtiva?.nome_fantasia || empresaAtiva?.razao_social}
                    </span>
                    {empresaAtiva?.cnpj && (
                        <button
                            onClick={() => {
                                navigator.clipboard.writeText(empresaAtiva.cnpj || '');
                                const btn = document.getElementById('copy-cnpj-btn');
                                if (btn) {
                                    btn.classList.add('text-success');
                                    setTimeout(() => btn.classList.remove('text-success'), 1500);
                                }
                            }}
                            id="copy-cnpj-btn"
                            className="group mt-0.5 flex items-center gap-1.5 text-[10px] text-muted-foreground transition-colors hover:text-accent"
                            title="Clique para copiar o CNPJ"
                        >
                            <span>{empresaAtiva.cnpj}</span>
                            <Copy size={11} className="opacity-0 transition-opacity group-hover:opacity-100" />
                        </button>
                    )}
                </div>
                {empresas.length > 1 && (
                    <button
                        onClick={trocarEmpresa}
                        className="ml-1 rounded-xl p-2 text-muted-foreground transition-all hover:bg-accent hover:text-accent-foreground"
                        title="Trocar empresa"
                    >
                        <RefreshCw size={15} />
                    </button>
                )}
            </div>
            {sessionStorage.getItem('impersonate_mode') === 'true' && (
                <div className="flex items-center gap-2 rounded-xl border border-warning/25 bg-warning/10 px-3 py-1.5">
                    <Shield size={14} className="text-warning" />
                    <span className="text-[11px] font-bold text-warning">
                        Modo Admin ({sessionStorage.getItem('impersonate_admin') || 'Admin'})
                    </span>
                    <button
                        onClick={() => {
                            sessionStorage.removeItem('impersonate_mode');
                            sessionStorage.removeItem('impersonate_admin');
                            sessionStorage.removeItem('empresa_ativa');
                            localStorage.removeItem('empresa_token');
                            localStorage.removeItem('empresa_user');
                            localStorage.removeItem('empresa_empresas');
                            window.location.href = '/admin/empresas';
                        }}
                        className="ml-1 rounded-lg bg-warning px-2 py-0.5 text-[10px] font-bold text-warning-foreground uppercase transition-all hover:brightness-110"
                    >
                        Sair
                    </button>
                </div>
            )}
        </div>
    );

    return (
        <>
            <AppShell
                logoUrl={logoUrl}
                onLogoClick={() => navigate('/dashboard')}
                navItems={appShellNavItems}
                onNavigate={handleNavigate}
                onLogout={logout}
                userName={user?.name || ''}
                roleLabel={userProfile === UserProfile.ADMIN ? 'Gestão' : 'Operacional'}
                onProfileClick={() => navigate('/perfil')}
                notifications={notificacoes}
                unreadCount={naoLidas}
                onMarkRead={marcarComoLida}
                onMarkAllRead={marcarTodasComoLidas}
                onNotificationClick={handleNotificationClick}
                onViewAllNotifications={() => navigate('/notificacoes')}
                headerLeft={headerLeft}
                contentClassName={isMigratedPath(location.pathname) ? undefined : 'empresa-panel'}
            >
                <EmailVerificacaoBanner />
                {children}
            </AppShell>
            <HelpFloatingButton
                whatsappTelefone={configTelefone}
                showAiOption={temModuloPlano('ia')}
                nomeSistema={configNomeSistema}
            />
            {/* Assistente de IA disponível em toda a área Empresa. Nas páginas de edição de
                modelo (/modelos/*) a própria ModeloFormPage monta sua própria instância,
                vinculada ao editor do documento — evitamos montar duas aqui para não duplicar
                o painel nem disputar o mesmo evento "open-ai-chat". */}
            {temModuloPlano('ia') && !location.pathname.startsWith('/modelos/') && (
                <AiAssistantPanel />
            )}
        </>
    );
};

export default EmpresaLayout;
