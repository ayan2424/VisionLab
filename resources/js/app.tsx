import '@fontsource-variable/geist';
import '@fontsource/ibm-plex-mono/latin-400.css';
import '../css/app.css';
import '../css/studio.css';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import { ThemeProvider } from '@/components/ThemeProvider';
import { PortalShellProvider } from '@/components/PortalShellContext';

// Apply the saved preference before the first asynchronous page import.
try {
    const dark = window.localStorage.getItem('vl-theme') !== 'light';
    document.documentElement.classList.toggle('dark', dark);
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
} catch {
    document.documentElement.style.colorScheme = 'dark';
}

const pages = import.meta.glob('./Pages/**/*.tsx');

const mount = document.getElementById('app');
const offline = mount && !mount.hasAttribute('data-page');
if (offline) {
    mount.setAttribute('data-page', JSON.stringify({component: 'Public/Offline', props: {}, url: location.pathname, version: null}));
}
if (import.meta.env.PROD && !offline && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/serviceworker.js').catch(error => {
        console.warn('Offline mode unavailable', error);
    }));
}

createInertiaApp({
    title: (title) => (title ? `${title} — VisionLab` : 'VisionLab — Sovereign University Coding Labs'),
    resolve: async (name) => {
        const importer = pages[`./Pages/${name}.tsx`];
        if (!importer) {
            throw new Error(`Inertia page not found: ./Pages/${name}.tsx`);
        }
        return (await importer()) as { default: React.ComponentType<Record<string, unknown>> };
    },
    setup({ el, App, props }) {
        createRoot(el).render(
            <ThemeProvider>
                <PortalShellProvider>
                    <App {...props} />
                </PortalShellProvider>
            </ThemeProvider>
        );
    },
    progress: {
        color: '#38BDF8',
        includeCSS: true,
        showSpinner: false,
    },
});
