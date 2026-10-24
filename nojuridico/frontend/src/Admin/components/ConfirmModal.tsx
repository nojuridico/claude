import React from 'react';
import { AlertTriangle } from 'lucide-react';
import { Card } from '../../components/ui/card';
import { Button } from '../../components/ui/button';

interface ConfirmModalProps {
    isOpen: boolean;
    title: string;
    message: string;
    confirmText?: string;
    cancelText?: string;
    type?: 'danger' | 'warning' | 'info';
    onConfirm: () => void;
    onClose?: () => void;
    onCancel?: () => void;
}

const ConfirmModal: React.FC<ConfirmModalProps> = ({
    isOpen,
    title,
    message,
    confirmText = 'Confirmar',
    cancelText = 'Cancelar',
    type = 'danger',
    onConfirm,
    onClose,
    onCancel,
}) => {
    const handleClose = onClose || onCancel || (() => { });

    if (!isOpen) return null;

    const styles = {
        danger: { icon: 'bg-destructive/10 text-destructive', confirm: 'destructive' as const },
        warning: { icon: 'bg-warning/10 text-warning', confirm: 'default' as const },
        info: { icon: 'bg-primary/10 text-primary', confirm: 'default' as const },
    };

    return (
        <div className="fixed inset-0 z-[100] flex items-center justify-center p-4">
            <div className="absolute inset-0 bg-black/50" onClick={handleClose} />
            <Card className="relative w-full max-w-md p-6 shadow-lg">
                <div className="mb-6 flex items-center gap-4">
                    <div className={`flex size-11 shrink-0 items-center justify-center rounded-xl ${styles[type].icon}`}>
                        <AlertTriangle size={22} />
                    </div>
                    <div>
                        <h3 className="text-lg font-semibold">{title}</h3>
                        <p className="text-sm text-muted-foreground">{message}</p>
                    </div>
                </div>

                <div className="flex gap-3">
                    <Button variant="outline" className="flex-1" onClick={handleClose}>
                        {cancelText}
                    </Button>
                    <Button variant={styles[type].confirm} className="flex-1" onClick={onConfirm}>
                        {confirmText}
                    </Button>
                </div>
            </Card>
        </div>
    );
};

export default ConfirmModal;
