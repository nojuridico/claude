import React, { useState, useEffect } from 'react';
import { useAuth } from '../components/AuthContext';
import {
  LayoutDashboard,
  Building2,
  CreditCard,
  FileText,
  DollarSign,
  Users,
  Ticket,
  Settings,
  Clock,
  Briefcase,
  BarChart3,
  Youtube,
  Bot,
  Mail
} from 'lucide-react';
import { useSaasConfig } from '../../hooks/useSaasConfig';
import AppShell, { type AppShellNavItem, type AppShellNavChild } from '../../components/shell/AppShell';

interface AdminLayoutProps {
  children: React.ReactNode;
  activeTab: string;
  setActiveTab: (tab: string) => void;
}

interface Notificacao {
  id: number;
  titulo: string;
  mensagem: string;
  lida: boolean;
  created_at: string;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

// Tabs already migrated onto the `.ds` design system tokens — the legacy
// "admin-panel" class (index.html) sets a paper-cream background and
// hijacks the `bg-primary`/`text-primary` utility classes shadcn
// primitives rely on, so migrated pages must opt out of it rather than
// fight it (same collision fixed on the Empresa side).
const MIGRATED_ADMIN_TABS = new Set(['dashboard', 'empresas', 'planos', 'usuarios', 'grupos', 'setores', 'assinaturas', 'pagamentos', 'modelos', 'modelo-categorias', 'demandas', 'relatorio-horas', 'tickets', 'activity-logs', 'videos', 'perfil', 'configuracoes-saas', 'ia-config', 'ia-consumo', 'ia-catalogo', 'email-templates', 'greensign-config']);

const AdminLayout: React.FC<AdminLayoutProps> = ({ children, activeTab, setActiveTab }) => {
  const { user, logout } = useAuth();
  const { logoUrl } = useSaasConfig();
  const [notificacoes, setNotificacoes] = useState<Notificacao[]>([]);

  const getToken = () => localStorage.getItem('admin_token');

  // Agrupado por área — antes era uma lista plana de 18 itens no mesmo nível,
  // sem hierarquia visual nenhuma.
  const allMenuItems: { id: string; label: string; icon: typeof LayoutDashboard; children?: { id: string; label: string; icon?: typeof LayoutDashboard }[] }[] = [
    { id: 'dashboard', label: 'DASHBOARD', icon: LayoutDashboard },
    {
      id: 'clientes', label: 'CLIENTES', icon: Building2,
      children: [
        { id: 'empresas', label: 'Clientes' },
        { id: 'usuarios', label: 'Usuários' },
        { id: 'setores', label: 'Setores' },
      ],
    },
    {
      id: 'financeiro', label: 'PLANOS & FINANCEIRO', icon: DollarSign,
      children: [
        { id: 'planos', label: 'Planos' },
        { id: 'assinaturas', label: 'Assinaturas' },
        { id: 'pagamentos', label: 'Pagamentos' },
      ],
    },
    {
      id: 'banco-modelos', label: 'BIBLIOTECA DE MODELOS', icon: FileText,
      children: [
        { id: 'modelos', label: 'Modelos' },
        { id: 'modelo-categorias', label: 'Categorias de Modelos' },
      ],
    },
    {
      id: 'operacoes', label: 'OPERAÇÕES', icon: Briefcase,
      children: [
        { id: 'demandas', label: 'Demandas' },
        { id: 'relatorio-horas', label: 'Relatório de Horas' },
        { id: 'tickets', label: 'Tickets' },
      ],
    },
    {
      id: 'integracoes-ia', label: 'INTEGRAÇÕES & IA', icon: Bot,
      children: [
        { id: 'ia-config', label: 'Configuração IA' },
        { id: 'ia-consumo', label: 'Consumo de IA' },
        { id: 'ia-catalogo', label: 'Créditos de IA' },
        { id: 'greensign-config', label: 'GreenSign (AR)' },
      ],
    },
    {
      id: 'administracao', label: 'ADMINISTRAÇÃO', icon: Settings,
      children: [
        { id: 'videos', label: 'Vídeos' },
        { id: 'activity-logs', label: 'Logs de Auditoria' },
        { id: 'email-templates', label: 'Templates de E-mail' },
        { id: 'configuracoes-saas', label: 'Configurações' },
      ],
    },
  ];

  // Filtrar menus por subtipo - advogado vê timesheet + tickets
  const menuItems: typeof allMenuItems = (user as any)?.subtipo === 'advogado'
    ? [
      { id: 'dashboard', label: 'GESTÃO DE HORAS', icon: Clock },
      { id: 'relatorio-horas', label: 'RELATÓRIO', icon: BarChart3 },
      { id: 'tickets', label: 'TICKETS', icon: Ticket },
    ]
    : allMenuItems;

  // Buscar notificações
  const carregarNotificacoes = async () => {
    try {
      const response = await fetch(`${API_URL}/admin/notificacoes`, {
        headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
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
      const response = await fetch(`${API_URL}/admin/notificacoes/${id}/lida`, {
        method: 'PUT',
        headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
      });
      if (response.ok) {
        // Atualizar estado local imediatamente
        setNotificacoes(prev => prev.map(n => n.id === id ? { ...n, lida: true } : n));
      }
    } catch (error) {
      console.error('Erro:', error);
    }
  };

  // Marcar todas como lidas
  const marcarTodasComoLidas = async () => {
    try {
      const response = await fetch(`${API_URL}/admin/notificacoes/marcar-todas-lidas`, {
        method: 'PUT',
        headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
      });
      if (response.ok) {
        // Atualizar estado local imediatamente
        setNotificacoes(prev => prev.map(n => ({ ...n, lida: true })));
      }
    } catch (error) {
      console.error('Erro:', error);
    }
  };

  useEffect(() => {
    carregarNotificacoes();
    // Poll a cada 30 segundos
    const interval = setInterval(carregarNotificacoes, 30000);
    return () => clearInterval(interval);
  }, []);

  const naoLidas = notificacoes.filter(n => !n.lida).length;

  const appShellNavItems: AppShellNavItem[] = menuItems.map((item) => {
    const children: AppShellNavChild[] | undefined = item.children?.map((child) => ({
      id: child.id,
      label: child.label,
      icon: child.icon,
      active: activeTab === child.id,
    }));
    return {
      id: item.id,
      label: item.label,
      icon: item.icon,
      active: children ? children.some((c) => c.active) : activeTab === item.id,
      children,
    };
  });

  const handleNavigate = ({ id }: { id: string; href?: string }) => {
    setActiveTab(id);
  };

  return (
    <AppShell
      logoUrl={logoUrl}
      onLogoClick={() => setActiveTab('dashboard')}
      navItems={appShellNavItems}
      onNavigate={handleNavigate}
      onLogout={logout}
      userName={user?.name || ''}
      roleLabel="Administrador"
      onProfileClick={() => setActiveTab('perfil')}
      notifications={notificacoes}
      unreadCount={naoLidas}
      onMarkRead={marcarComoLida}
      onMarkAllRead={marcarTodasComoLidas}
      onNotificationClick={(n) => {
        if (!n.lida) marcarComoLida(n.id);
        setActiveTab('tickets');
      }}
      onViewAllNotifications={() => setActiveTab('tickets')}
      contentClassName={MIGRATED_ADMIN_TABS.has(activeTab) ? undefined : 'admin-panel'}
    >
      {children}
    </AppShell>
  );
};

export default AdminLayout;
