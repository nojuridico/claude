import { Button } from "@/components/ui/button";
import { ArrowRight, Shield, Clock, Headphones } from "lucide-react";

const benefits = [
  {
    icon: Shield,
    text: "14 dias grátis",
  },
  {
    icon: Clock,
    text: "Setup em minutos",
  },
  {
    icon: Headphones,
    text: "Suporte dedicado",
  },
];

const CTA = () => {
  return (
    <section className="py-20 md:py-32 relative overflow-hidden">
      {/* Background */}
      <div className="absolute inset-0 bg-primary" />
      <div className="absolute inset-0 bg-gradient-to-br from-primary via-nj-blue-light to-accent opacity-90" />
      
      {/* Decorative elements */}
      <div className="absolute top-0 left-0 w-72 h-72 bg-primary-foreground/5 rounded-full blur-3xl" />
      <div className="absolute bottom-0 right-0 w-96 h-96 bg-accent/20 rounded-full blur-3xl" />

      <div className="container mx-auto px-4 relative z-10">
        <div className="max-w-4xl mx-auto text-center">
          <h2 className="text-3xl md:text-4xl lg:text-5xl font-bold text-primary-foreground mb-6">
            Pronto para simplificar sua gestão jurídica?
          </h2>
          <p className="text-lg md:text-xl text-primary-foreground/80 mb-10 max-w-2xl mx-auto">
            Junte-se a centenas de empresas que já organizam seus contratos, 
            procurações e certidões com o NoJurídico.
          </p>

          {/* CTA Buttons */}
          <div className="flex flex-col sm:flex-row gap-4 justify-center mb-10">
            <Button
              size="lg"
              className="bg-primary-foreground text-primary hover:bg-primary-foreground/90 shadow-lg group"
            >
              Começar Teste Gratuito
              <ArrowRight className="ml-2 w-5 h-5 group-hover:translate-x-1 transition-transform" />
            </Button>
            <Button
              size="lg"
              variant="outline"
              className="border-primary-foreground/30 text-primary-foreground bg-transparent hover:bg-primary-foreground/10"
            >
              Agendar Demonstração
            </Button>
          </div>

          {/* Benefits */}
          <div className="flex flex-wrap justify-center gap-8">
            {benefits.map((benefit) => (
              <div key={benefit.text} className="flex items-center gap-2">
                <benefit.icon className="w-5 h-5 text-accent" />
                <span className="text-sm text-primary-foreground/80">{benefit.text}</span>
              </div>
            ))}
          </div>
        </div>
      </div>
    </section>
  );
};

export default CTA;
