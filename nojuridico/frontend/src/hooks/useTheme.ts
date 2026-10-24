import { useCallback, useEffect, useState } from 'react';

export type ThemePreference = 'light' | 'dark' | 'system';

const STORAGE_KEY = 'nj_theme';

function getSystemPrefersDark() {
    return typeof window !== 'undefined' && window.matchMedia('(prefers-color-scheme: dark)').matches;
}

function resolveIsDark(pref: ThemePreference) {
    return pref === 'dark' || (pref === 'system' && getSystemPrefersDark());
}

function applyTheme(isDark: boolean) {
    document.documentElement.classList.toggle('dark', isDark);
}

export function useTheme() {
    const [preference, setPreference] = useState<ThemePreference>(() => {
        if (typeof window === 'undefined') return 'system';
        return (localStorage.getItem(STORAGE_KEY) as ThemePreference | null) || 'system';
    });

    useEffect(() => {
        applyTheme(resolveIsDark(preference));
        if (preference !== 'system') return;
        const mql = window.matchMedia('(prefers-color-scheme: dark)');
        const handler = () => applyTheme(resolveIsDark('system'));
        mql.addEventListener('change', handler);
        return () => mql.removeEventListener('change', handler);
    }, [preference]);

    const setTheme = useCallback((next: ThemePreference) => {
        localStorage.setItem(STORAGE_KEY, next);
        setPreference(next);
    }, []);

    const toggle = useCallback(() => {
        setTheme(resolveIsDark(preference) ? 'light' : 'dark');
    }, [preference, setTheme]);

    return { preference, isDark: resolveIsDark(preference), setTheme, toggle };
}
