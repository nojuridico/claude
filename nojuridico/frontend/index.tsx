import './src/styles/globals.css';
import { instalarProtecaoContraMutacaoExternaDoDom } from './src/lib/domMutationGuard';

// Precisa rodar antes de qualquer render do React — protege contra o crash
// "insertBefore on Node" quando o editor OnlyOffice (ou outro widget que
// mexe direto no DOM) desalinha a arvore que o React esperava.
instalarProtecaoContraMutacaoExternaDoDom();

import { instalarEmpresaAtivaNoFetch } from './src/lib/empresaAtivaNoFetch';

// Toda chamada a /api/empresa/ leva a empresa ativa da tela -- ver o arquivo.
instalarEmpresaAtivaNoFetch();

import React from 'react';
import ReactDOM from 'react-dom/client';
import { AdminApp } from './src/Admin';
import { EmpresaApp } from './src/Empresa';
import UnifiedLoginPage from './src/UnifiedLoginPage';
import LandingPage from './src/LandingPage';
import CadastroPage from './src/CadastroPage';
import CadastroParteExterna from './src/CadastroParteExterna';
import VerificarEmailPage from './src/VerificarEmailPage';
import CheckoutPage from './src/CheckoutPage';
import CheckoutResultPage from './src/CheckoutResultPage';
import GoogleAuthCallback from './src/GoogleAuthCallback';
import DesignSystemPage from './src/DesignSystemPage';

// Determine which app to render based on URL path
const path = window.location.pathname;

const App = () => {
  if (path.startsWith('/admin')) {
    return <AdminApp />;
  }
  if (path.startsWith('/empresa')) {
    return <EmpresaApp />;
  }
  if (path.startsWith('/auth/google/callback')) {
    return <GoogleAuthCallback />;
  }
  if (path.startsWith('/login')) {
    return <UnifiedLoginPage />;
  }
  if (path.startsWith('/cadastro-parte')) {
    return <CadastroParteExterna />;
  }
  if (path.startsWith('/cadastro')) {
    return <CadastroPage />;
  }
  if (path.startsWith('/verificar-email')) {
    return <VerificarEmailPage />;
  }
  if (path.startsWith('/checkout/sucesso') || path.startsWith('/checkout/falha') || path.startsWith('/checkout/pendente')) {
    return <CheckoutResultPage />;
  }
  if (path.startsWith('/checkout')) {
    return <CheckoutPage />;
  }
  if (import.meta.env.DEV && path.startsWith('/dev/design-system')) {
    return <DesignSystemPage />;
  }
  // Root path "/" shows landing page (site institucional)
  return <LandingPage />;
};

// S22: guarda de defesa em profundidade contra o app renderizar recursivamente
// dentro de um iframe de si mesmo — visto acontecer dentro do editor/
// visualizador OnlyOffice quando a URL do editor aponta, por engano, pra
// própria origem do SPA (que serve index.html pra qualquer rota não
// reconhecida — fallback de client-side routing). Nenhuma tela do app hoje
// se embute legitimamente num iframe de si mesma: os únicos <iframe> do
// código (pré-visualização de .docx em DocumentViewer/DocxTextEditorPage)
// usam srcdoc/blob local ou uma URL de preview temporária, nunca uma rota
// do próprio SPA — então rodar dentro de um iframe é sempre sinal de bug,
// nunca uma feature, e a resposta certa é nunca deixar o React montar aqui.
if (window.self !== window.top) {
  // Monta via DOM (não innerHTML com template string) pra nunca interpolar
  // window.location.href direto num atributo HTML — mesmo o navegador
  // normalmente escapando isso sozinho em contexto de atributo, setAttribute
  // não corre esse risco.
  const wrapper = document.createElement('div');
  wrapper.style.cssText = 'display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#F4F5FA;color:#1A1A2E;text-align:center;';

  const inner = document.createElement('div');

  const paragraph = document.createElement('p');
  paragraph.style.cssText = 'font-size:14px;margin:0 0 12px;';
  paragraph.textContent = 'Este conteúdo não pode ser exibido dentro de outra página.';

  const link = document.createElement('a');
  link.href = window.location.href;
  // target="_blank" abre uma aba nova de verdade (top-level, fora do
  // iframe) — diferente de "_top", que navegaria a janela de nível mais
  // alto no lugar (o rótulo prometeria algo que o código não faria).
  link.target = '_blank';
  link.rel = 'noopener';
  link.style.cssText = 'font-size:14px;font-weight:600;color:#0A05A1;text-decoration:underline;';
  link.textContent = 'Abrir em uma nova aba';

  inner.appendChild(paragraph);
  inner.appendChild(link);
  wrapper.appendChild(inner);

  document.body.innerHTML = '';
  document.body.appendChild(wrapper);
} else {
  const rootElement = document.getElementById('root');
  if (!rootElement) {
    throw new Error("Could not find root element to mount to");
  }

  const root = ReactDOM.createRoot(rootElement);
  root.render(
    <React.StrictMode>
      <App />
    </React.StrictMode>
  );
}
