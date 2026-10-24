import { 
  Users, 
  FileText, 
  Stamp, 
  Award, 
  AlertTriangle, 
  Headphones,
  ArrowRight
} from "lucide-react";

const features = [
  {
    icon: Users,
    title: "Módulo de Partes",
    description: "Cadastre e qualifique pessoas físicas e jurídicas com todos os documentos e contatos necessários.",
    color: "bg-nj-blue/10",
    iconColor: "text-nj-blue",
  },
  {
    icon: FileText,
    title: "Módulo de Contratos",
    description: "Crie, gerencie e acompanhe contratos com templates personalizados e controle de vigências.",
    color: "bg-nj-purple/10",
    iconColor: "text-nj-purple",
  },
  {
    icon: Stamp,
    title: "Módulo de Procurações",
    description: "Controle poderes, vigências e representantes com análise de risco por amplitude de poderes.",
    color: "bg-nj-teal/10",
    iconColor: "text-nj-teal",
  },
  {
    icon: Award,
    title: "Módulo de Certidões",
    description: "Gerencie certidões e documentos com alertas automáticos de vencimento e renovação.",
    color: "bg-nj-green/10",
    iconColor: "text-nj-green",
  },
  {
    icon: AlertTriangle,
    title: "Módulo de Riscos",
    description: "Visualize o Índice IR-NJ consolidado e indicadores gerenciais para tomada de decisão.",
    color: "bg-nj-orange/10",
    iconColor: "text-nj-orange",
  },
  {
    icon: Headphones,
    title: "Sistema de Tickets",
    description: "Suporte técnico e encaminhamento de demandas jurídicas para advogados parceiros.",
    color: "bg-nj-red/10",
    iconColor: "text-nj-red",
  },
];

const Features = () => {
  return (
    <section id="modules" className="py-20 md:py-32 bg-secondary/50">
      <div className="container mx-auto px-4">
        {/* Section Header */}
        <div className="text-center max-w-3xl mx-auto mb-16">
          <span className="inline-block px-4 py-2 bg-primary/10 text-primary rounded-full text-sm font-medium mb-4">
            Módulos Completos
          </span>
          <h2 className="text-3xl md:text-4xl lg:text-5xl font-bold text-foreground mb-6">
            Tudo que você precisa em uma única plataforma
          </h2>
          <p className="text-lg text-muted-foreground">
            Seis módulos integrados para gestão jurídica completa da sua empresa, 
            com segregação de dados e controle de acessos por perfil.
          </p>
        </div>

        {/* Features Grid */}
        <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
          {features.map((feature, index) => (
            <div
              key={feature.title}
              className="group bg-card rounded-2xl p-6 border border-border hover:shadow-card-hover transition-all duration-300 hover:-translate-y-1"
              style={{ animationDelay: `${index * 100}ms` }}
            >
              <div className={`w-14 h-14 ${feature.color} rounded-xl flex items-center justify-center mb-5`}>
                <feature.icon className={`w-7 h-7 ${feature.iconColor}`} />
              </div>
              
              <h3 className="text-xl font-bold text-foreground mb-3">{feature.title}</h3>
              <p className="text-muted-foreground mb-4">{feature.description}</p>
              
              <a 
                href="#" 
                className="inline-flex items-center text-sm font-medium text-primary hover:text-nj-blue-light transition-colors group"
              >
                Saiba mais
                <ArrowRight className="ml-1 w-4 h-4 group-hover:translate-x-1 transition-transform" />
              </a>
            </div>
          ))}
        </div>
      </div>
    </section>
  );
};

export default Features;
