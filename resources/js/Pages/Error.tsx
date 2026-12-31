import { Head } from '@inertiajs/react';
import { ArrowLeft, Home, Wrench, ShieldAlert, Clock3, FileQuestion, ServerCrash } from 'lucide-react';
import { BrandLogo } from '@/components/ui/Primitives';

const screens = {
    403: { title: 'Access denied', message: 'Check that you’re signed in with the account for this course or workspace.', icon: ShieldAlert },
    404: { title: 'Page not found', message: 'This link may be out of date. Go back or visit the home page to find what you need.', icon: FileQuestion },
    419: { title: 'Session expired', message: 'Sign in again, then check whether your last change was saved.', icon: Clock3 },
    429: { title: 'Too many requests', message: 'Wait a moment before trying again.', icon: Clock3 },
    500: { title: 'Something went wrong', message: 'Please try again in a moment. If you were submitting work, check its status before resubmitting.', icon: ServerCrash },
    503: { title: 'Temporarily unavailable', message: 'VisionLab is undergoing maintenance or a service interruption. Please check back shortly.', icon: Wrench },
};

export default function ErrorPage({ status }: { status: number }) {
    const { title, message, icon: Icon } = screens[status as keyof typeof screens] ?? {
        title: 'Request unsuccessful',
        message: 'Go back and check the request, or return to the home page.',
        icon: FileQuestion,
    };
    const signIn = status === 419 || status === 503;

    // A full visit refreshes the session and CSRF token after an expired form.
    return (
        <main className="flex min-h-screen items-center justify-center bg-vl-bg p-5 text-vl-ink">
            <Head title={title} />
            <section aria-labelledby="error-title" className="w-full max-w-lg space-y-6 rounded-2xl bg-vl-surface p-7 shadow-xl ring-1 ring-vl-border/20 sm:p-10">
                <BrandLogo />
                <div className="flex items-center gap-2 font-mono text-sm text-vl-accent">
                    <Icon className="h-5 w-5" aria-hidden /> {status}
                </div>
                <div className="space-y-3">
                    <h1 id="error-title" className="font-display text-3xl font-bold tracking-tight">{title}</h1>
                    <p className="leading-relaxed text-vl-ink-secondary">{message}</p>
                </div>
                <div className="flex flex-wrap gap-3">
                    <a className="vl-btn-primary" href={signIn ? '/login' : '/'}>
                        <Home className="h-4 w-4" aria-hidden /> {signIn ? 'Sign in' : 'Home'}
                    </a>
                    {window.history.length > 1 && (
                        <button type="button" className="vl-btn-secondary" onClick={() => window.history.back()}>
                            <ArrowLeft className="h-4 w-4" aria-hidden /> Go back
                        </button>
                    )}
                </div>
            </section>
        </main>
    );
}
