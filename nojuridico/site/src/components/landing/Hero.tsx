import { Button } from "@/components/ui/button";
import { ArrowRight, Shield, FileCheck, BarChart3 } from "lucide-react";

const Hero = () => {
  return (
    <section className="relative min-h-screen flex items-center pt-20 overflow-hidden">
      {/* Background gradient */}
      <div className="absolute inset-0 bg-gradient-hero opacity-[0.03]" />
      
      {/* Abstract shapes */}
      <div className="absolute top-20 right-0 w-96 h-96 bg-accent/10 rounded-full blur-3xl" />
      <div className="absolute bottom-0 left-0 w-80 h-80 bg-primary/10 rounded-full blur-3xl" />

      <div className="container mx-auto px-4 py-12 md:py-20">
        <div className="grid lg:grid-cols-2 gap-12 items-center">
          {/* Content */}
          <div className="space-y-8 animate-slide-up">
            <div className="inline-flex items-center gap-2 px-4 py-2 bg-secondary rounded-full">
              <span className="w-2 h-2 bg-accent rounded-full animate-pulse" />
              <span className="text-sm font-medium text-muted-foreground">
                Plataforma de Gestão Jurídica Empresarial
              </span>
            </div>

            <h1 className="text-4xl md:text-5xl lg:text-6xl font-bold text-foreground leading-tight">
              Simplifique sua{" "}
              <span className="text-primary">gestão jurídica</span>{" "}
              com inteligência
            </h1>

            <p className="text-lg md:text-xl text-muted-foreground max-w-xl">
              Organize contratos, procurações, certidões e obrigações em um único lugar. 
              Monitore riscos com o exclusivo Índice IR-NJ e tome decisões mais seguras.
            </p>

            <div className="flex flex-col sm:flex-row gap-4">
              <Button 
                size="lg" 
                className="bg-accent text-accent-foreground hover:bg-nj-teal-light shadow-lg hover:shadow-xl transition-all duration-300 group"
              >
                Começar Gratuitamente
                <ArrowRight className="ml-2 w-5 h-5 group-hover:translate-x-1 transition-transform" />
              </Button>
              <Button 
                variant="outline" 
                size="lg"
                className="border-primary text-primary hover:bg-primary hover:text-primary-foreground"
              >
                Agendar Demonstração
              </Button>
            </div>

            {/* Trust badges */}
            <div className="flex flex-wrap items-center gap-6 pt-4">
              <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <Shield className="w-5 h-5 text-accent" />
                <span>LGPD Compliant</span>
              </div>
              <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <FileCheck className="w-5 h-5 text-accent" />
                <span>Assinatura Digital</span>
              </div>
              <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <BarChart3 className="w-5 h-5 text-accent" />
                <span>Score de Risco</span>
              </div>
            </div>
          </div>

          {/* Dashboard Preview */}
          <div className="relative animate-slide-in-left lg:animate-float">
            <div className="relative bg-card rounded-2xl shadow-hero p-6 border border-border">
              {/* Dashboard Header */}
              <div className="flex items-center gap-3 mb-6">
                <div className="w-12 h-12 bg-primary/10 rounded-xl flex items-center justify-center">
                  <BarChart3 className="w-6 h-6 text-primary" />
                </div>
                <div>
                  <h3 className="font-bold text-foreground">DASHBOARD</h3>
                  <p className="text-sm text-muted-foreground">Visão geral do sistema</p>
                </div>
              </div>

              {/* Stats Cards */}
              <div className="grid grid-cols-2 gap-3 mb-6">
                {[
                  { label: "Empresas", value: "12", color: "bg-nj-blue/10" },
                  { label: "Contratos", value: "156", color: "bg-nj-purple/10" },
                  { label: "Certidões", value: "48", color: "bg-nj-green/10" },
                  { label: "Alertas", value: "3", color: "bg-nj-orange/10" },
                ].map((stat) => (
                  <div
                    key={stat.label}
                    className={`${stat.color} rounded-xl p-4`}
                  >
                    <p className="text-xs text-muted-foreground uppercase tracking-wider">{stat.label}</p>
                    <p className="text-2xl font-bold text-foreground">{stat.value}</p>
                  </div>
                ))}
              </div>

              {/* Score Card */}
              <div className="bg-primary rounded-xl p-5">
                <div className="flex items-center justify-between mb-2">
                  <span className="text-sm text-primary-foreground/80">ÍNDICE IR-NJ</span>
                  <span className="text-xs text-primary-foreground/60 bg-primary-foreground/10 px-2 py-1 rounded">
                    Baixo Risco
                  </span>
                </div>
                <p className="text-4xl font-bold text-primary-foreground">278</p>
                <div className="mt-3 h-2 bg-primary-foreground/20 rounded-full overflow-hidden">
                  <div className="h-full w-[28%] bg-accent rounded-full" />
                </div>
              </div>
            </div>

            {/* Floating elements */}
            <div className="absolute -top-4 -right-4 bg-accent text-accent-foreground px-4 py-2 rounded-lg shadow-lg text-sm font-medium animate-pulse-glow">
              ✓ Sincronizado
            </div>
          </div>
        </div>
      </div>
    </section>
  );
};

export default Hero;
