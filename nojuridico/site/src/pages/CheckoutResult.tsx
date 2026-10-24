import { useSearchParams, useNavigate } from "react-router-dom";
import { Button } from "@/components/ui/button";
import { CheckCircle2, XCircle, Clock, ArrowLeft } from "lucide-react";

const CheckoutResult = () => {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const status = searchParams.get("status") || "success";
  const collection_status = searchParams.get("collection_status");

  const effectiveStatus = collection_status === "approved" ? "success"
    : collection_status === "pending" ? "pending"
    : collection_status === "rejected" ? "failure"
    : status;

  const configs: Record<string, { icon: React.ReactNode; title: string; description: string; color: string }> = {
    success: {
      icon: <CheckCircle2 className="w-16 h-16 text-green-500" />,
      title: "Pagamento Aprovado!",
      description: "Sua conta foi ativada com sucesso. Você já pode acessar a plataforma com as credenciais criadas durante o checkout.",
      color: "bg-green-50 border-green-200",
    },
    failure: {
      icon: <XCircle className="w-16 h-16 text-red-500" />,
      title: "Pagamento Recusado",
      description: "Não foi possível processar seu pagamento. Verifique os dados do cartão e tente novamente.",
      color: "bg-red-50 border-red-200",
    },
    pending: {
      icon: <Clock className="w-16 h-16 text-amber-500" />,
      title: "Pagamento Pendente",
      description: "Seu pagamento está sendo processado. Assim que for confirmado, sua conta será ativada automaticamente.",
      color: "bg-amber-50 border-amber-200",
    },
  };

  const config = configs[effectiveStatus] || configs.pending;

  return (
    <div className="min-h-screen bg-gradient-to-b from-[#0A05A1]/5 to-white flex items-center justify-center p-4">
      <div className={`bg-white rounded-3xl shadow-2xl border p-8 md:p-12 max-w-lg w-full text-center ${config.color}`}>
        <div className="mb-6 flex justify-center">{config.icon}</div>
        <h2 className="text-2xl font-bold text-gray-900 mb-4">{config.title}</h2>
        <p className="text-gray-600 mb-8">{config.description}</p>
        <div className="flex flex-col gap-3">
          {effectiveStatus === "success" && (
            <Button
              onClick={() => window.location.href = import.meta.env.VITE_APP_URL || "http://localhost:3000"}
              className="bg-[#0A05A1] hover:bg-[#0A05A1]/90 text-white"
              size="lg"
            >
              Acessar Plataforma
            </Button>
          )}
          <Button variant="outline" onClick={() => navigate("/")} size="lg">
            <ArrowLeft className="w-4 h-4 mr-2" /> Voltar ao site
          </Button>
        </div>
      </div>
    </div>
  );
};

export default CheckoutResult;
