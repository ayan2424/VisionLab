import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';

export type ThemeMode = 'dark' | 'light';

interface ThemeContextValue {
    theme: ThemeMode;
    isDark: boolean;
    toggleTheme: () => void;
    setTheme: (next: ThemeMode) => void;
}

const ThemeContext = createContext<ThemeContextValue>({
    theme: 'dark',
    isDark: true,
    toggleTheme: () => {},
    setTheme: () => {},
});

function readInitialTheme(): ThemeMode {
    if (typeof window === 'undefined') return 'dark';
    try {
        return window.localStorage.getItem('vl-theme') === 'light' ? 'light' : 'dark';
    } catch {
        return 'dark';
    }
}

export function ThemeProvider({ children }: { children: React.ReactNode }) {
    const [theme, setThemeState] = useState<ThemeMode>(readInitialTheme);

    const applyTheme = useCallback((next: ThemeMode) => {
        setThemeState(next);
        if (typeof window === 'undefined') return;

        const root = document.documentElement;
        root.classList.toggle('dark', next === 'dark');
        root.style.colorScheme = next;
        try {
            window.localStorage.setItem('vl-theme', next);
        } catch {
            // Keep the selected theme for this visit if browser storage is disabled.
        }

        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', next === 'dark' ? '#05080F' : '#F4F7FB');
        }

        window.dispatchEvent(new CustomEvent('vl:theme-changed', { detail: { theme: next } }));
    }, []);

    useEffect(() => {
        applyTheme(theme);
    }, []);

    const toggleTheme = useCallback(() => {
        applyTheme(theme === 'dark' ? 'light' : 'dark');
    }, [theme, applyTheme]);

    return (
        <ThemeContext.Provider
            value={{
                theme,
                isDark: theme === 'dark',
                toggleTheme,
                setTheme: applyTheme,
            }}
        >
            {children}
        </ThemeContext.Provider>
    );
}

export function useTheme(): ThemeContextValue {
    return useContext(ThemeContext);
}
