import React from 'react';
import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Cpu, Terminal, Globe, Code, Atom, FileCode } from 'lucide-react';
import { cn } from '@/lib/cn';
import { PortalLayout } from '@/layouts/PortalLayout';
import { MagneticButton, SpotlightSurface } from '@/components/ui/Primitives';

interface TemplateItem {
    id: number;
    name: string;
    description: string | null;
    language: string;
    appearance: { icon: string; theme: 'light' | 'dark' };
    hasTask: boolean;
    environment?: { name: string; file: string; command: string } | null;
}

export default function WorkspaceCreate({ templates, managed = false }: { templates: TemplateItem[]; managed?: boolean }) {
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        template_id: String(templates.find(t => !managed || t.environment)?.id ?? ''),
    });

    const chosen = templates.find(t => String(t.id) === data.template_id);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/workspace');
    };

    return (
        <PortalLayout title="New workspace" pageTitle="New workspace">
            <div className="mx-auto max-w-3xl space-y-6">
                <Link
                    href="/workspace"
                    prefetch="hover"
                    className="inline-flex items-center gap-1.5 text-xs font-medium text-vl-ink-muted hover:text-vl-ink"
                >
                    <ArrowLeft className="h-3.5 w-3.5" />
                    Back to Workspaces
                </Link>

                <SpotlightSurface accent="amber" className="p-7 sm:p-9">
                    <div className="mb-7 space-y-1.5">
                        <h2 className="font-display text-2xl font-semibold tracking-tight text-vl-ink">
                            Start a workspace
                        </h2>
                        <p className="text-sm text-vl-ink-secondary">
                            Named workspaces keep your files between sessions. {managed && 'Choose a Nix environment to get started.'}
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-6">
                        <div>
                            <label htmlFor="ws-name" className="mb-2 block text-xs font-medium text-vl-ink-secondary">
                                Workspace Name
                            </label>
                            <input
                                id="ws-name"
                                type="text"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="cs301-allocator-lab"
                                required
                                className="vl-input w-full"
                            />
                            {errors.name && <p className="mt-1.5 text-xs text-rose-400">{errors.name}</p>}
                        </div>

                        <div>
                            <p className="mb-3 text-xs font-medium text-vl-ink-secondary">Choose a template</p>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                {templates.map((tpl) => {
                                    const icons: Record<string, typeof Cpu> = { react: Atom, html: Code, javascript: FileCode, php: Terminal, globe: Globe, python: Terminal, java: Code, go: Terminal, cpp: Code, csharp: Code, flutter: FileCode };
                                    const Icon = Object.hasOwn(icons, tpl.appearance.icon) ? icons[tpl.appearance.icon] : Cpu;
                                    const selected = String(tpl.id) === data.template_id;
                                    const unavailable = managed && !tpl.environment;
                                    return (
                                        <button
                                            key={tpl.id}
                                            aria-pressed={selected}
                                            disabled={unavailable}
                                            type="button"
                                            onClick={() => setData('template_id', String(tpl.id))}
                                            className={cn(
                                                'flex flex-col items-start gap-2 rounded-2xl p-4 text-left transition-all disabled:cursor-not-allowed disabled:opacity-60',
                                                selected
                                                    ? 'bg-orange-500/10 ring-2 ring-orange-500/80'
                                                    : 'bg-vl-bg/75 ring-1 ring-vl-border/15 hover:bg-vl-surface-raised/80'
                                            )}
                                        >
                                            <div className="flex w-full items-center justify-between">
                                                <Icon className={cn('h-8 w-8 rounded-lg p-1.5', tpl.appearance.theme === 'light' ? 'bg-orange-100 text-orange-800' : 'bg-zinc-900 text-orange-300')} />
                                                <span className="font-mono text-[11px] uppercase text-vl-ink-muted">
                                                    {tpl.language}
                                                </span>
                                            </div>
                                            <p className="font-display text-sm font-semibold text-vl-ink">{tpl.name}</p>
                                            <p className="text-xs leading-relaxed text-vl-ink-secondary">
                                                {tpl.description || 'Open a workspace for this language.'}
                                            </p>
                                            {tpl.environment && <span className="font-mono text-xs text-vl-ink-secondary">Nix · {tpl.environment.file}</span>}
                                            {unavailable && <span className="text-xs text-vl-ink">Requires a separate build</span>}
                                            {!managed && tpl.hasTask && <span className="text-xs text-sky-500">Run Task → VisionLab: Start project</span>}
                                        </button>
                                    );
                                })}
                            </div>
                            {errors.template_id && <p className="mt-1.5 text-xs text-rose-400">{errors.template_id}</p>}
                        </div>

                        {chosen?.environment && (
                            <div aria-live="polite" className="rounded-xl bg-zinc-950 p-4 text-xs text-zinc-300">
                                <span>Run manually in vision.dev · {chosen.environment.name}</span>
                                <pre className="mt-2 whitespace-pre-wrap break-all text-orange-300">{chosen.environment.command}</pre>
                            </div>
                        )}
                        {!chosen && <p role="status">No templates are ready. Contact your instructor or administrator.</p>}
                        <div className="flex items-center justify-end gap-3 pt-2">
                            <Link
                                href="/workspace"
                                prefetch="hover"
                                className="rounded-xl px-4 py-2.5 text-xs font-medium text-vl-ink-secondary hover:text-vl-ink"
                            >
                                Cancel
                            </Link>
                            <MagneticButton type="submit" size="md" variant="primary" disabled={processing || !chosen}>
                                <Terminal className="h-4 w-4" />
                                {processing ? 'Creating…' : 'Create workspace'}
                            </MagneticButton>
                        </div>
                    </form>
                </SpotlightSurface>
            </div>
        </PortalLayout>
    );
}
