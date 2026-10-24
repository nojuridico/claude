// Thin compatibility layer over sonner (see components/ui/sonner.tsx) — kept
// so the ~27 admin pages calling useToast()/showToast() didn't need to change
// when the rendering moved to shadcn's toast component. New code should just
// `import { toast } from 'sonner'` directly instead of reaching for this.
import React, { createContext, useCallback, useContext } from 'react';
import { toast as sonnerToast } from 'sonner';
import { Toaster } from '@/components/ui/sonner';

type ToastType = 'success' | 'error' | 'warning';

interface ToastContextType {
    showToast: (type: ToastType, title: string, message?: string) => void;
    success: (title: string, message?: string) => void;
    error: (title: string, message?: string) => void;
    warning: (title: string, message?: string) => void;
}

const ToastContext = createContext<ToastContextType | null>(null);

export const useToast = () => {
    const context = useContext(ToastContext);
    if (!context) {
        throw new Error('useToast must be used within a ToastProvider');
    }
    return context;
};

export const ToastProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
    const showToast = useCallback((type: ToastType, title: string, message?: string) => {
        const fn = type === 'success' ? sonnerToast.success : type === 'error' ? sonnerToast.error : sonnerToast.warning;
        fn(title, message ? { description: message } : undefined);
    }, []);

    const success = useCallback((title: string, message?: string) => showToast('success', title, message), [showToast]);
    const error = useCallback((title: string, message?: string) => showToast('error', title, message), [showToast]);
    const warning = useCallback((title: string, message?: string) => showToast('warning', title, message), [showToast]);

    return (
        <ToastContext.Provider value={{ showToast, success, error, warning }}>
            {children}
            <Toaster />
        </ToastContext.Provider>
    );
};
