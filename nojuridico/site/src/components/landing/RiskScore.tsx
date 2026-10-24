import { 
  FileText, 
  Award, 
  Stamp, 
  AlertTriangle,
  TrendingDown,
  TrendingUp,
  Minus
} from "lucide-react";

const pillars = [
  {
    icon: FileText,
    title: "Contratos",
    weight: "40%",
    description: "Vencimentos, rescisões e cláusulas sensíveis",
    color: "bg-nj-blue",
  },
  {
    icon: Award,
    title: "Certidões",
    weight: "15%",
    description: "Status das certidões e apontamentos",
    color: "bg-nj-green",
  },
  {
    icon: Stamp,
    title: "Procurações",
    weight: "5%",
    description: "Validade e grau de risco dos poderes",
    color: "bg-nj-purple",
  },
  {
    icon: AlertTriangle,
    title: "Riscos Declarados",
    weight: "40%",
    description: "Alertas ativos sinalizados pelo usuário",
    color: "bg-nj-orange",
  },
];

const riskLevels = [
  {
    range: "0-300",
    level: "Baixo Risco",
    description: "Operação saneada e sob controle",
    color: "bg-nj-green",
    icon: TrendingDown,
  },
  {
    range: "301-600",
    level: "Risco Moderado",
    description: "Atenção recomendada para pontos específicos",
    color: "bg-nj-orange",
    icon: Minus,
  },
  {
    range: "601-1000",
    level: "Alto Risco",
    description: "Nível crítico, revisão imediata recomendada",
    color: "bg-nj-red",
    icon: TrendingUp,
  },
];

const RiskScore = () => {
  return (
    <section id="risk-score" className="py-20 md:py-32 bg-background">
      <div className="container mx-auto px-4">
        <div className="grid lg:grid-cols-2 gap-16 items-center">
          {/* Content */}
          <div className="space-y-8">
            <div>
              <span className="inline-block px-4 py-2 bg-accent/10 text-accent rounded-full text-sm font-medium mb-4">
                Exclusivo NoJurídico
              </span>
              <h2 className="text-3xl md:text-4xl lg:text-5xl font-bold text-foreground mb-6">
                Índice de Risco <span className="text-primary">IR-NJ</span>
              </h2>
              <p className="text-lg text-muted-foreground">
                Score automatizado de 0 a 1000 pontos que reflete o grau de exposição jurídica 
                da sua empresa, calculado com base em quatro pilares estratégicos.
              </p>
            </div>

            {/* Pillars */}
            <div className="space-y-4">
              {pillars.map((pillar) => (
                <div
                  key={pillar.title}
                  className="flex items-center gap-4 p-4 bg-secondary/50 rounded-xl hover:bg-secondary transition-colors"
                >
                  <div className={`w-12 h-12 ${pillar.color} rounded-xl flex items-center justify-center flex-shrink-0`}>
                    <pillar.icon className="w-6 h-6 text-primary-foreground" />
                  </div>
                  <div className="flex-1">
                    <div className="flex items-center justify-between mb-1">
                      <h4 className="font-semibold text-foreground">{pillar.title}</h4>
                      <span className="text-sm font-bold text-primary">{pillar.weight}</span>
                    </div>
                    <p className="text-sm text-muted-foreground">{pillar.description}</p>
                  </div>
                </div>
              ))}
            </div>
          </div>

          {/* Score Visualization */}
          <div className="relative">
            <div className="bg-card rounded-2xl shadow-hero p-8 border border-border">
              {/* Main Score Display */}
              <div className="text-center mb-8">
                <p className="text-sm text-muted-foreground uppercase tracking-wider mb-2">
                  Seu Score Atual
                </p>
                <div className="relative inline-flex items-center justify-center">
                  <div className="w-48 h-48 rounded-full border-8 border-secondary flex items-center justify-center relative">
                    <div className="absolute inset-2 rounded-full bg-gradient-to-br from-nj-green to-nj-teal opacity-20" />
                    <div className="text-center">
                      <span className="text-6xl font-bold text-foreground">278</span>
                      <span className="block text-sm text-muted-foreground">pontos</span>
                    </div>
                  </div>
                </div>
                <span className="inline-block mt-4 px-4 py-2 bg-nj-green/10 text-nj-green rounded-full text-sm font-medium">
                  Baixo Risco
                </span>
              </div>

              {/* Risk Level Legend */}
              <div className="space-y-3">
                <p className="text-xs text-muted-foreground uppercase tracking-wider mb-3">
                  Níveis de Classificação
                </p>
                {riskLevels.map((level) => (
                  <div
                    key={level.range}
                    className="flex items-center gap-3 p-3 bg-secondary/50 rounded-lg"
                  >
                    <div className={`w-3 h-3 ${level.color} rounded-full`} />
                    <level.icon className="w-4 h-4 text-muted-foreground" />
                    <div className="flex-1">
                      <div className="flex items-center justify-between">
                        <span className="text-sm font-medium text-foreground">{level.level}</span>
                        <span className="text-xs text-muted-foreground">{level.range} pts</span>
                      </div>
                      <p className="text-xs text-muted-foreground">{level.description}</p>
                    </div>
                  </div>
                ))}
              </div>
            </div>

            {/* Decorative elements */}
            <div className="absolute -z-10 top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-full h-full bg-gradient-radial from-accent/5 to-transparent rounded-full blur-3xl" />
          </div>
        </div>
      </div>
    </section>
  );
};

export default RiskScore;
