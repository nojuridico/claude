import React from 'react';
import { CheckCircle2, XCircle, Clock, ArrowLeft } from 'lucide-react';
import { Button } from './components/ui/button';
import { Card, CardContent } from './components/ui/card';

const CheckoutResultPage: React.FC = () => {
    const params = new URLSearchParams(window.location.search);
    const collectionStatus = params.get('collection_status');
    const pathStatus = window.location.pathname.includes('/sucesso') ? 'success'
        : window.location.pathname.includes('/falha') ? 'failure'
        : window.location.pathname.includes('/pendente') ? 'pending'
        : null;

    const effectiveStatus = collectionStatus === 'approved' ? 'success'
        : collectionStatus === 'pending' ? 'pending'
        : collectionStatus === 'rejected' ? 'failure'
        : pathStatus || 'pending';

    const configs: Record<string, { icon: React.ReactNode; title: string; description: string; borderColor: string; bgColor: string }> = {
        success: {
            icon: <CheckCircle2 className="w-16 h-16 text-success" />,
            title: 'Pagamento Aprovado!',
            description: 'Sua conta foi ativada com sucesso. Você já pode acessar a plataforma com as credenciais criadas durante o checkout.',
            borderColor: 'border-success/30',
            bgColor: 'bg-success/10',
        },
        failure: {
            icon: <XCircle className="w-16 h-16 text-destructive" />,
            title: 'Pagamento Recusado',
            description: 'Não foi possível processar seu pagamento. Verifique os dados do cartão e tente novamente.',
            borderColor: 'border-destructive/30',
            bgColor: 'bg-destructive/10',
        },
        pending: {
            icon: <Clock className="w-16 h-16 text-warning" />,
            title: 'Pagamento Pendente',
            description: 'Seu pagamento está sendo processado. Assim que for confirmado, sua conta será ativada automaticamente.',
            borderColor: 'border-warning/30',
            bgColor: 'bg-warning/10',
        },
    };

    const config = configs[effectiveStatus] || configs.pending;

    return (
        <div className="ds min-h-screen bg-gradient-to-b from-primary/5 to-background flex items-center justify-center p-4">
            <Card className={`rounded-3xl shadow-2xl border ${config.borderColor} p-8 md:p-12 max-w-lg w-full text-center`}>
                <CardContent className="p-0">
                    <div className="mb-6 flex justify-center">{config.icon}</div>
                    <h2 className="text-2xl font-bold text-foreground mb-4">{config.title}</h2>
                    <p className="text-muted-foreground mb-8">{config.description}</p>
                    <div className="flex flex-col gap-3">
                        {effectiveStatus === 'success' && (
                            <Button
                                onClick={() => window.location.href = '/login'}
                                size="lg"
                                className="w-full h-auto py-4"
                            >
                                Acessar Plataforma
                            </Button>
                        )}
                        <Button
                            onClick={() => window.location.href = '/'}
                            variant="outline"
                            size="lg"
                            className="w-full h-auto py-3 gap-2 border-2"
                        >
                            <ArrowLeft className="w-4 h-4" /> Voltar ao site
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
};

export default CheckoutResultPage;
