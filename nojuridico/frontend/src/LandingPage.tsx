import React, { useEffect, useState } from 'react';
import { motion } from 'framer-motion';
import { ArrowUpRight, Check, Cookie, ArrowRight, Sparkles, FileSignature } from 'lucide-react';
import WhatsAppChat from './components/WhatsAppChat';
import { Button } from './components/ui/button';
import { Badge } from './components/ui/badge';
import { Card, CardContent } from './components/ui/card';
import { Separator } from './components/ui/separator';
import { ThemeToggle } from './components/shell/ThemeToggle';
import screenshotDashboard from './assets/landing/screenshot-dashboard.png';
import screenshotArquivos from './assets/landing/screenshot-arquivos.png';
import screenshotDetail from './assets/landing/screenshot-detail.png';
import heroBackdrop from './assets/landing/hero-backdrop.png';
import logoWordmarkBlack from './assets/brand/logo-wordmark-black.png';
import logoWordmarkWhite from './assets/brand/logo-wordmark-white.png';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Plano {
    id: number;
    nome: string;
    descricao: string;
    valor: number;
    recursos?: string[];
    modulos?: string[];
    duracao?: number;
    visivel_landing_page?: boolean;
    ativo?: boolean;
    destaque?: boolean;
}

interface VideoLanding {
    id: number;
    titulo: string;
    descricao: string | null;
    youtube_id: string;
    ordem: number;
}

interface Configuracoes {
    nome_sistema: string;
    email: string;
    telefone: string;
    cnpj: string;
    logo_url: string | null;
    termos_uso_url: string | null;
    selo_ab2l_url: string | null;
    politicas_gerais_url: string | null;
    politicas_privacidade_url: string | null;
}

const EASE = [0.16, 1, 0.3, 1] as const;

const fadeUp = {
    initial: { opacity: 0, y: 18 },
    whileInView: { opacity: 1, y: 0 },
    viewport: { once: true, margin: '-10%' },
    transition: { duration: 0.5, ease: EASE },
};

const PROBLEMAS = [
    { t: 'Retrabalho', d: 'Você refaz o que já devia estar pronto.' },
    { t: 'Erros invisíveis', d: 'Um campo errado compromete o documento inteiro.' },
    { t: 'Falta de controle', d: 'Vencimentos e obrigações se perdem sem um sistema.' },
    { t: 'Risco real', d: 'O que parece economia hoje é passivo amanhã.' },
];

function Eyebrow({ children }: { children: React.ReactNode }) {
    return <p className="mb-3 text-xs font-semibold uppercase tracking-[0.12em] text-primary">{children}</p>;
}

// A framed "browser window" around a real product screenshot — the site's
// actual UI is the asset, not an invented illustration.
function ScreenshotFrame({ src, alt, className }: { src: string; alt: string; className?: string }) {
    return (
        <div className={`overflow-hidden rounded-xl border border-border bg-card shadow-2xl shadow-black/10 ${className || ''}`}>
            <div className="flex items-center gap-1.5 border-b border-border bg-muted/50 px-3 py-2.5">
                <span className="size-2.5 rounded-full bg-[#e26a5c]" />
                <span className="size-2.5 rounded-full bg-[#e2b03c]" />
                <span className="size-2.5 rounded-full bg-[#5fb26a]" />
            </div>
            <img src={src} alt={alt} className="block w-full" loading="lazy" />
        </div>
    );
}

const LandingPage: React.FC = () => {
    const [planos, setPlanos] = useState<Plano[]>([]);
    const [configCarregada, setConfigCarregada] = useState(false);
    const [config, setConfig] = useState<Configuracoes>({
        nome_sistema: '',
        email: '',
        telefone: '',
        cnpj: '',
        logo_url: null,
        termos_uso_url: null,
        selo_ab2l_url: null,
        politicas_gerais_url: null,
        politicas_privacidade_url: null,
    });
    const [cookieAccepted, setCookieAccepted] = useState(
        () => typeof window !== 'undefined' && localStorage.getItem('nj_cookies_accepted') === 'true'
    );
    const [videos, setVideos] = useState<VideoLanding[]>([]);

    useEffect(() => {
        carregarDados();
    }, []);

    const carregarDados = async () => {
        try {
            const [configRes, planosRes, videosRes] = await Promise.all([
                fetch(`${API_URL}/configuracoes-saas`),
                fetch(`${API_URL}/planos`),
                fetch(`${API_URL}/videos`),
            ]);
            if (configRes.ok) {
                setConfig(await configRes.json());
            }
            setConfigCarregada(true);
            if (planosRes.ok) {
                const data = await planosRes.json();
                const list: Plano[] = (data.data || data || []).filter((p: Plano) => p.ativo !== false && p.visivel_landing_page !== false);
                setPlanos(list);
            }
            if (videosRes.ok) {
                const data = await videosRes.json();
                setVideos(data.videos || []);
            }
        } catch (e) {
            console.error('Erro ao carregar dados:', e);
        }
    };

    const formatBRL = (v: number) =>
        new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(v);

    const goCadastro = (planoId: number) => {
        window.location.href = `/cadastro?plano=${planoId}`;
    };

    const nomeSistema = config.nome_sistema || 'NoJurídico';

    return (
        <div className="ds bg-background text-foreground">
            {/* NAV */}
            <header className="sticky top-0 z-30 border-b border-border/70 bg-background/85 backdrop-blur-md">
                <div className="mx-auto flex h-[72px] max-w-[1280px] items-center justify-between px-6">
                    <a href="/" className="flex items-center gap-2">
                        <img src={logoWordmarkBlack} alt={nomeSistema} className="h-6 w-auto object-contain dark:hidden" />
                        <img src={logoWordmarkWhite} alt={nomeSistema} className="hidden h-6 w-auto object-contain dark:block" />
                    </a>
                    <nav className="flex items-center gap-3">
                        <ThemeToggle />
                        <a href="/login"><Button variant="outline">Entrar</Button></a>
                        <a href="#planos"><Button>Começar</Button></a>
                    </nav>
                </div>
            </header>

            {/* HERO */}
            <section className="relative overflow-hidden border-b border-border/70">
                <img src={heroBackdrop} alt="" aria-hidden className="pointer-events-none absolute -top-24 right-0 w-[70%] max-w-[900px] opacity-70" />
                <div className="relative mx-auto max-w-[1280px] px-6 py-20 text-center">
                    <motion.div initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.6, ease: EASE }}>
                        <span className="mb-6 inline-flex items-center rounded-full bg-primary px-3 py-1.5 text-xs font-semibold text-primary-foreground">
                            7 dias grátis pelo site
                        </span>
                        <h1 className="mx-auto max-w-[720px] text-[clamp(2.25rem,5vw,3.5rem)] font-bold leading-[1.08] tracking-tight">
                            O seu jurídico <span className="text-primary">em um só lugar.</span>
                        </h1>
                        <p className="mx-auto mt-5 max-w-[480px] text-lg text-muted-foreground">
                            Gere contratos, acompanhe obrigações e centralize documentos com apoio de inteligência artificial.
                        </p>
                        <div className="mt-8 flex flex-wrap items-center justify-center gap-4">
                            <a href="#planos"><Button size="lg" className="gap-2">Começar <ArrowRight size={16} /></Button></a>
                            <a href="/login"><Button size="lg" variant="outline">Entrar</Button></a>
                        </div>
                    </motion.div>

                    <motion.div
                        className="relative mx-auto mt-16 max-w-[1000px]"
                        initial={{ opacity: 0, y: 24 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.7, ease: EASE, delay: 0.15 }}
                    >
                        <ScreenshotFrame src={screenshotDashboard} alt={`Painel do ${nomeSistema} mostrando documentos, obrigações e pipeline`} />
                    </motion.div>
                </div>
            </section>

            {/* O PROBLEMA */}
            <section className="border-b border-border/70 py-20">
                <div className="mx-auto max-w-[1280px] px-6">
                    <div className="mx-auto mb-12 max-w-[560px] text-center">
                        <Eyebrow>O problema</Eyebrow>
                        <h2 className="text-3xl font-bold tracking-tight">O jurídico manual não escala.</h2>
                        <p className="mt-3 text-muted-foreground">Cópia, ajustes manuais e memória aumentam o risco e escondem o que importa.</p>
                    </div>

                    <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                        {PROBLEMAS.map((p, i) => (
                            <motion.div
                                key={p.t}
                                initial={{ opacity: 0, y: 14 }}
                                whileInView={{ opacity: 1, y: 0 }}
                                viewport={{ once: true, margin: '-10%' }}
                                transition={{ duration: 0.45, ease: EASE, delay: i * 0.07 }}
                            >
                                <p className="text-sm font-semibold text-primary">{String(i + 1).padStart(2, '0')}</p>
                                <h3 className="mt-2 font-semibold">{p.t}</h3>
                                <p className="mt-1 text-sm text-muted-foreground">{p.d}</p>
                            </motion.div>
                        ))}
                    </div>
                </div>
            </section>

            {/* FEATURE 1 — DOCUMENTOS (imagem real) */}
            <section className="border-b border-border/70 py-20">
                <div className="mx-auto max-w-[1280px] px-6">
                    <div className="grid gap-12 lg:grid-cols-2 lg:items-center">
                        <motion.div {...fadeUp}>
                            <ScreenshotFrame src={screenshotArquivos} alt={`Gestão de documentos no ${nomeSistema}`} />
                        </motion.div>
                        <motion.div {...fadeUp} transition={{ ...fadeUp.transition, delay: 0.1 }}>
                            <Eyebrow>{nomeSistema} Documentos</Eyebrow>
                            <h2 className="text-3xl font-bold tracking-tight">Toda a gestão documental em um só lugar.</h2>
                            <ul className="mt-6 space-y-3">
                                {[
                                    'Gere contratos automaticamente a partir de modelos.',
                                    'Centralize versões, histórico e partes envolvidas.',
                                    'Acompanhe status, vencimentos e obrigações em tempo real.',
                                ].map((it) => (
                                    <li key={it} className="flex items-start gap-2.5 text-muted-foreground">
                                        <span className="mt-2 size-1.5 shrink-0 rounded-full bg-primary" />
                                        {it}
                                    </li>
                                ))}
                            </ul>
                        </motion.div>
                    </div>
                </div>
            </section>

            {/* FEATURE 2 — IA + ASSINATURA (imagem real) */}
            <section className="border-b border-border/70 bg-muted/30 py-20">
                <div className="mx-auto max-w-[1280px] px-6">
                    <div className="grid gap-12 lg:grid-cols-2 lg:items-center">
                        <motion.div {...fadeUp} className="lg:order-2">
                            <ScreenshotFrame src={screenshotDetail} alt="Acompanhamento de status e fluxo de assinatura" />
                        </motion.div>
                        <motion.div {...fadeUp} transition={{ ...fadeUp.transition, delay: 0.1 }} className="lg:order-1">
                            <Eyebrow>IA e assinatura</Eyebrow>
                            <h2 className="text-3xl font-bold tracking-tight">Da leitura à assinatura, com apoio de IA.</h2>
                            <ul className="mt-6 space-y-3">
                                {[
                                    { icon: Sparkles, t: 'IA lê contratos e identifica cláusulas e prazos relevantes.' },
                                    { icon: FileSignature, t: 'Integração com assinadores digitais do mercado.' },
                                ].map(({ icon: Icon, t }) => (
                                    <li key={t} className="flex items-start gap-2.5 text-muted-foreground">
                                        <Icon size={16} className="mt-0.5 shrink-0 text-primary" />
                                        {t}
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-5 text-sm text-muted-foreground">
                                IA e assinatura digital funcionam por integração, com chave própria do usuário.
                            </p>
                        </motion.div>
                    </div>
                </div>
            </section>

            {/* VÍDEO — só aparece se houver ao menos um vídeo cadastrado */}
            {videos.length > 0 && (
                <section className="border-b border-border/70 py-20">
                    <div className="mx-auto max-w-[1280px] px-6">
                        <div className="mx-auto mb-12 max-w-[560px] text-center">
                            <Eyebrow>Vídeo</Eyebrow>
                            <h2 className="text-3xl font-bold tracking-tight">Veja a plataforma em uso.</h2>
                        </div>
                        <div className={`mx-auto grid gap-6 ${videos.length > 1 ? 'md:grid-cols-2' : 'max-w-[720px]'}`}>
                            {videos.map((v) => (
                                <Card key={v.id} className="overflow-hidden border-border/70 p-0 shadow-none">
                                    <div className="relative h-0 bg-black pb-[56.25%]">
                                        <iframe
                                            src={`https://www.youtube.com/embed/${v.youtube_id}?rel=0`}
                                            title={v.titulo}
                                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                            allowFullScreen
                                            className="absolute inset-0 size-full border-0"
                                        />
                                    </div>
                                    <CardContent className="p-4">
                                        <h3 className="text-sm font-semibold">{v.titulo}</h3>
                                        {v.descricao && <p className="mt-1 text-sm text-muted-foreground">{v.descricao}</p>}
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    </div>
                </section>
            )}

            {/* PLANOS */}
            <section className="border-b border-border/70 py-20" id="planos">
                <div className="mx-auto max-w-[1280px] px-6">
                    <div className="mx-auto mb-12 max-w-[560px] text-center">
                        <Eyebrow>Planos</Eyebrow>
                        <h2 className="text-3xl font-bold tracking-tight">Comece grátis, cresça quando precisar.</h2>
                        <p className="mt-3 text-muted-foreground">Sem letras miúdas. Escolha um plano e comece agora.</p>
                    </div>

                    {planos.length === 0 ? (
                        <Card className="border-border/70 py-16 text-center text-muted-foreground shadow-none">Carregando planos...</Card>
                    ) : (
                        <div className={planos.length >= 3 ? `mx-auto grid gap-6 sm:grid-cols-2 ${planos.length >= 4 ? 'xl:grid-cols-4' : 'lg:grid-cols-3'}` : 'flex flex-col items-stretch justify-center gap-6 lg:flex-row lg:items-start'}>
                            {planos.map((p, i) => {
                                const isFeatured = !!p.destaque;
                                const recursos = (p.recursos && p.recursos.length > 0) ? p.recursos : (p.modulos || []).map((m) => `Módulo ${m}`);
                                const periodo = p.duracao && p.duracao >= 365 ? 'ano' : p.duracao && p.duracao <= 7 ? `${p.duracao} dias` : 'mês';
                                return (
                                    <motion.div
                                        key={p.id}
                                        initial={{ opacity: 0, y: 24 }}
                                        whileInView={{ opacity: 1, y: 0 }}
                                        viewport={{ once: true, margin: '-10%' }}
                                        transition={{ duration: 0.5, ease: EASE, delay: i * 0.12 }}
                                        className={planos.length >= 3 ? 'w-full' : 'w-full lg:w-fit'}
                                    >
                                        <Card
                                            className={
                                                isFeatured
                                                    ? 'w-full rounded-2xl border-primary/30 bg-primary/[0.04] p-8 shadow-none ring-1 ring-primary/15 sm:p-10' + (planos.length >= 3 ? '' : ' lg:w-fit')
                                                    : 'w-full rounded-2xl border-border/70 bg-muted/40 p-8 shadow-none sm:p-10' + (planos.length >= 3 ? '' : ' lg:w-fit')
                                            }
                                        >
                                            <CardContent className={`flex h-full w-full flex-col items-start gap-6 self-stretch p-0 md:gap-10 ${planos.length >= 3 ? '' : 'sm:flex-row'}`}>
                                                <div className={`flex w-full flex-col items-start gap-8 ${planos.length >= 3 ? '' : 'sm:w-56'}`}>
                                                    <div className="flex flex-col gap-3">
                                                        <Badge className={isFeatured ? 'h-7 w-fit px-3 py-1 text-sm font-normal' : 'h-7 w-fit border-border bg-secondary px-3 py-1 text-sm font-normal text-secondary-foreground'} variant={isFeatured ? 'default' : 'outline'}>
                                                            {p.nome}
                                                        </Badge>
                                                        {p.descricao && <p className="max-w-56 text-sm font-normal text-muted-foreground">{p.descricao}</p>}
                                                    </div>
                                                    <div className="flex flex-col gap-4">
                                                        <p className="flex items-end text-4xl font-semibold tracking-tight text-card-foreground sm:text-5xl">
                                                            {formatBRL(p.valor)}
                                                            <span className="text-base font-normal text-muted-foreground">/{periodo}</span>
                                                        </p>
                                                        <Button
                                                            onClick={() => goCadastro(p.id)}
                                                            className="group relative h-12 w-fit overflow-hidden rounded-full bg-primary p-1 ps-6 pe-14 text-sm font-medium text-primary-foreground transition-all duration-500 hover:bg-primary hover:pe-6 hover:ps-14"
                                                        >
                                                            <span className="relative z-10 transition-all duration-500">Contratar agora</span>
                                                            <div className="absolute right-1 flex size-10 items-center justify-center rounded-full bg-primary-foreground text-primary transition-all duration-500 group-hover:right-[calc(100%-44px)] group-hover:rotate-45">
                                                                <ArrowUpRight size={16} />
                                                            </div>
                                                        </Button>
                                                    </div>
                                                </div>
                                                {planos.length < 3 && <Separator orientation="vertical" className="hidden self-stretch sm:block" />}
                                                <Separator orientation="horizontal" className={planos.length >= 3 ? 'block' : 'block sm:hidden'} />
                                                {recursos.length > 0 && (
                                                    <div className="flex grow flex-col items-start gap-3">
                                                        <p className="text-base font-medium text-card-foreground sm:text-xl">Recursos</p>
                                                        <ul className="flex flex-col items-start gap-3 self-stretch">
                                                            {recursos.map((r) => (
                                                                <li key={r} className="flex items-center gap-3 text-sm text-card-foreground sm:text-base">
                                                                    <Check size={16} className="shrink-0 text-primary" aria-hidden="true" />
                                                                    {r}
                                                                </li>
                                                            ))}
                                                        </ul>
                                                    </div>
                                                )}
                                            </CardContent>
                                        </Card>
                                    </motion.div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </section>

            {/* CTA FINAL */}
            <section className="py-20 text-center">
                <div className="mx-auto max-w-[560px] px-6">
                    <motion.div {...fadeUp}>
                        <h2 className="text-3xl font-bold tracking-tight">
                            O seu jurídico <span className="text-primary">em um só lugar.</span>
                        </h2>
                        <p className="mx-auto mt-3 max-w-[420px] text-muted-foreground">
                            Comece agora e explore o {nomeSistema} por 7 dias, sem compromisso.
                        </p>
                        <a href="#planos" className="mt-7 inline-block">
                            <Button size="lg" className="gap-2">Começar agora <ArrowRight size={16} /></Button>
                        </a>
                    </motion.div>
                </div>
            </section>

            {/* FOOTER */}
            <footer className="border-t border-border/70 py-10 text-sm text-muted-foreground">
                <div className="mx-auto flex max-w-[1280px] flex-wrap items-center justify-between gap-4 px-6">
                    <div>© {new Date().getFullYear()} {nomeSistema}. O seu jurídico em um só lugar.</div>
                    <div className="flex flex-wrap items-center gap-5">
                        {config.termos_uso_url && <a href={config.termos_uso_url} target="_blank" rel="noopener noreferrer" className="hover:text-foreground">Termos de uso</a>}
                        {config.politicas_privacidade_url && <a href={config.politicas_privacidade_url} target="_blank" rel="noopener noreferrer" className="hover:text-foreground">Privacidade</a>}
                        {config.politicas_gerais_url && <a href={config.politicas_gerais_url} target="_blank" rel="noopener noreferrer" className="hover:text-foreground">Segurança</a>}
                        {config.email && <a href={`mailto:${config.email}`} className="hover:text-foreground">{config.email}</a>}
                    </div>
                </div>
            </footer>

            {/* COOKIES */}
            {!cookieAccepted && (
                <div className="fixed inset-x-4 bottom-4 z-50 mx-auto flex max-w-[1100px] flex-wrap items-center justify-between gap-4 rounded-2xl border border-border bg-card p-5 shadow-xl">
                    <div className="flex flex-1 items-start gap-3">
                        <Cookie size={20} className="mt-0.5 shrink-0 text-primary" />
                        <p className="text-sm leading-relaxed text-muted-foreground">
                            Este site usa cookies para melhorar sua experiência. Ao continuar você concorda com nossa{' '}
                            {config.politicas_privacidade_url ? (
                                <a href={config.politicas_privacidade_url} target="_blank" rel="noopener noreferrer" className="text-primary underline">
                                    Política de Privacidade
                                </a>
                            ) : (
                                <span className="text-primary">Política de Privacidade</span>
                            )}.
                        </p>
                    </div>
                    <Button
                        onClick={() => {
                            localStorage.setItem('nj_cookies_accepted', 'true');
                            setCookieAccepted(true);
                        }}
                    >
                        Aceitar
                    </Button>
                </div>
            )}

            {config.telefone && <WhatsAppChat telefone={config.telefone} nomeSistema={nomeSistema} />}
        </div>
    );
};

export default LandingPage;
