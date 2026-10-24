import { useState, useEffect } from "react";
import { useNavigate } from "react-router-dom";
import { Button } from "@/components/ui/button";
import { Check, Star, Zap, Loader2 } from "lucide-react";

const API_URL = import.meta.env.VITE_API_URL || "http://localhost:8000/api";

interface PlanoAPI {
  id: number;
  nome: string;
  valor: string;
  duracao: number;
  recursos: string[];
  destaque: boolean;
}

const Pricing = () => {
  const navigate = useNavigate();
  const [planos, setPlanos] = useState<PlanoAPI[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    fetchPlanos();
  }, []);

  const fetchPlanos = async () => {
    try {
      const res = await fetch(`${API_URL}/planos`);
      if (res.ok) {
        const data = await res.json();
        setPlanos(data);
      }
    } catch {
      // fallback silently
    } finally {
      setLoading(false);
    }
  };

  const formatPrice = (valor: string) => {
    const num = parseFloat(valor);
    if (isNaN(num) || num === 0) return "Gratuito";
    return num.toLocaleString("pt-BR", { minimumFractionDigits: 0, maximumFractionDigits: 0 });
  };

  return (
    <section id="pricing" className="py-20 md:py-32 bg-secondary/30">
      <div className="container mx-auto px-4">
        {/* Section Header */}
        <div className="text-center max-w-3xl mx-auto mb-16">
          <span className="inline-block px-4 py-2 bg-primary/10 text-primary rounded-full text-sm font-medium mb-4">
            Planos e Preços
          </span>
          <h2 className="text-3xl md:text-4xl lg:text-5xl font-bold text-foreground mb-6">
            Escolha o plano ideal para sua empresa
          </h2>
          <p className="text-lg text-muted-foreground">
            Comece gratuitamente e escale conforme sua necessidade.
            Todos os planos incluem acesso ao Dashboard IR-NJ.
          </p>
        </div>

        {loading ? (
          <div className="flex justify-center py-16">
            <Loader2 className="w-8 h-8 animate-spin text-primary" />
          </div>
        ) : planos.length === 0 ? (
          <p className="text-center text-muted-foreground">Nenhum plano disponível no momento.</p>
        ) : (
          <div className={`grid gap-8 max-w-6xl mx-auto ${
            planos.length === 1 ? "md:grid-cols-1 max-w-md" :
            planos.length === 2 ? "md:grid-cols-2 max-w-3xl" :
            "md:grid-cols-2 lg:grid-cols-3"
          }`}>
            {planos.map((plano, index) => {
              const isHighlighted = planos.length > 1 && index === 1;
              const price = formatPrice(plano.valor);

              return (
                <div
                  key={plano.id}
                  className={`relative bg-card rounded-2xl p-8 border transition-all duration-300 hover:-translate-y-2 ${
                    isHighlighted
                      ? "border-accent shadow-hero scale-105 lg:scale-110"
                      : "border-border shadow-card hover:shadow-card-hover"
                  }`}
                >
                  {isHighlighted && (
                    <div className="absolute -top-4 left-1/2 -translate-x-1/2 px-4 py-1.5 bg-accent text-accent-foreground rounded-full text-sm font-medium flex items-center gap-1.5">
                      <Star className="w-4 h-4" />
                      Mais Popular
                    </div>
                  )}

                  <div className="text-center mb-8">
                    <h3 className="text-2xl font-bold text-foreground mb-2">{plano.nome}</h3>
                    <p className="text-sm text-muted-foreground mb-6">{plano.duracao} dias de acesso</p>
                    <div className="flex items-baseline justify-center gap-1">
                      {price !== "Gratuito" && (
                        <span className="text-lg text-muted-foreground">R$</span>
                      )}
                      <span className="text-5xl font-bold text-foreground">{price}</span>
                      {price !== "Gratuito" && (
                        <span className="text-muted-foreground">/{plano.duracao >= 30 ? "mês" : `${plano.duracao}d`}</span>
                      )}
                    </div>
                  </div>

                  <ul className="space-y-4 mb-8">
                    {plano.recursos.map((recurso) => (
                      <li key={recurso} className="flex items-start gap-3">
                        <div className={`w-5 h-5 rounded-full flex items-center justify-center flex-shrink-0 mt-0.5 ${
                          isHighlighted ? "bg-accent" : "bg-primary/10"
                        }`}>
                          <Check className={`w-3 h-3 ${isHighlighted ? "text-accent-foreground" : "text-primary"}`} />
                        </div>
                        <span className="text-sm text-muted-foreground">{recurso}</span>
                      </li>
                    ))}
                  </ul>

                  <Button
                    onClick={() => navigate(`/checkout?plano=${plano.id}`)}
                    className={`w-full ${
                      isHighlighted
                        ? "bg-accent text-accent-foreground hover:bg-nj-teal-light"
                        : "bg-primary text-primary-foreground hover:bg-nj-blue-light"
                    }`}
                    size="lg"
                  >
                    {isHighlighted && <Zap className="w-4 h-4 mr-2" />}
                    Contratar Agora
                  </Button>
                </div>
              );
            })}
          </div>
        )}

        <p className="text-center text-sm text-muted-foreground mt-12">

        </p>
      </div>
    </section>
  );
};

export default Pricing;
