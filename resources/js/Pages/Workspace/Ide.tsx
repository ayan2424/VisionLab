import { csrfHeaders } from '@/lib/csrf';
import React, { useEffect, useRef, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { motion } from 'motion/react';
import {
    ArrowLeft,
    CheckCircle2,
    Cpu,
    Boxes,
    Cloud,
    MessageCircle,
    Sparkles,
    Video,
    GitPullRequestDraft,
    Loader2,
    Lock,
    RefreshCw,
} from 'lucide-react';
import { StatusPill, ThemeToggle } from '@/components/ui/Primitives';

import { WorkspaceChat } from '@/components/WorkspaceChat';
import { WorkspaceCall } from '@/components/WorkspaceCall';

interface IdeProps {
    videoEnabled?: boolean;
    nativeStudio?: boolean;
    workspace: {
        id: number;
        name: string;
        slug: string;
        language: string;
        status: string;
    };
    workspaceName: string;
    vscodeUrl: string | null;
    needsBoot: boolean;
    isAssignmentLocked?: boolean;
}

export default function WorkspaceIde({
    workspace,
    workspaceName,
    vscodeUrl: initialUrl,
    needsBoot,
    videoEnabled = false,
    nativeStudio = false,
    isAssignmentLocked = false,
}: IdeProps) {
    const [ideUrl, setIdeUrl] = useState<string | null>(initialUrl);
    const [bootStep, setBootStep] = useState<number>(needsBoot ? 1 : 3);
    const [bootError, setBootError] = useState<string | null>(null);
    const [cpu, setCpu] = useState<string>('—');
    const [memory, setMemory] = useState<string>('—');
    const [pendingPatches, setPendingPatches] = useState<number>(0);

    const editor = useRef<HTMLIFrameElement>(null);
    const [studioReady, setStudioReady] = useState(false);

    // The editor may finish restoring before or after the frame's load event.
    // Probe on both initial attachment and reload, and accept only this frame.
    const probeStudio = () => {
        if (!nativeStudio) return;
        setStudioReady(false);
        editor.current?.contentWindow?.postMessage({ visionStudioProbe: true }, window.location.origin);
    };

    useEffect(() => {
        if (!nativeStudio || !ideUrl) return;
        const receive = (event: MessageEvent) => {
            if (event.origin !== window.location.origin || !editor.current ||
                event.source !== editor.current.contentWindow) return;
            if (typeof event.data?.visionStudioReady === 'boolean') {
                setStudioReady(event.data.visionStudioReady);
            }
        };
        window.addEventListener('message', receive);
        probeStudio();
        return () => window.removeEventListener('message', receive);
    }, [nativeStudio, ideUrl]);

    // Boot container if not already running
    useEffect(() => {
        if (!needsBoot && initialUrl) return;

        let cancelled = false;

        const boot = async () => {
            try {
                setBootStep(1);
                const res = await fetch(`/workspace/${workspace.slug}/start`, {
                    method: 'POST',
                    headers: { ...csrfHeaders(), Accept: 'application/json' },
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.message || 'Workspace startup failed.');
                if (cancelled) return;

                setBootStep(2);
                const startedUrl = data.url || null;

                // Poll until the editor responds
                for (let attempt = 0; attempt < 25; attempt++) {
                    if (cancelled) return;
                    const pingRes = await fetch(`/workspace/${workspace.slug}/ping`, {
                        headers: { Accept: 'application/json' },
                    });
                    if (pingRes.ok) {
                        const pingData = await pingRes.json();
                        if (pingData.ready) {
                            setBootStep(3);
                            setIdeUrl(startedUrl);
                            return;
                        }
                    }
                    await new Promise((r) => setTimeout(r, 1500));
                }

                if (!cancelled) throw new Error('The editor did not become ready. Retry the launch.');
            } catch (err) {
                if (!cancelled) {
                    setBootError(err instanceof Error ? err.message : 'Unable to start container.');
                }
            }
        };

        boot();
        return () => {
            cancelled = true;
        };
    }, [workspace.slug, needsBoot, initialUrl]);

    // A focused editor keeps the session open. Background tabs do not renew it.
    useEffect(() => {
        if (!ideUrl || bootStep !== 3) return;
        const renew = () => {
            if (document.visibilityState !== 'visible' || !document.hasFocus()) return;
            fetch('/workspace/' + workspace.slug + '/heartbeat', {
                method: 'POST', headers: { ...csrfHeaders(), Accept: 'application/json' },
            }).catch(() => undefined);
        };
        const timer = window.setInterval(renew, 60000);
        return () => window.clearInterval(timer);
    }, [workspace.slug, ideUrl, bootStep]);

    // Poll live /status telemetry every 8s
    useEffect(() => {
        let active = true;
        const poll = async () => {
            try {
                const res = await fetch(`/workspace/${workspace.slug}/status`, {
                    headers: { Accept: 'application/json' },
                });
                if (!res.ok || !active) return;
                const data = await res.json();
                if (data.rebuild_requested && data.running) {
                    active = false;
                    window.location.assign('/workspace/' + workspace.slug + '/rebuild');
                    return;
                }
                if (data.stats) {
                    setCpu(data.stats.CPUPerc || data.stats.cpu || '—');
                    setMemory(data.stats.MemUsage || data.stats.memory || '—');
                }
                if (typeof data.pending_patches_count === 'number') {
                    setPendingPatches(data.pending_patches_count);
                }
            } catch {
                // ignore transient network poll errors
            }
        };

        poll();
        const id = window.setInterval(poll, 8000);
        return () => {
            active = false;
            window.clearInterval(id);
        };
    }, [workspace.slug]);

    const studioViews = [
        { key: 'environment', label: 'Nix', icon: Boxes },
        { key: 'cloud', label: 'Cloud', icon: Cloud },
        { key: 'agent', label: 'Vision AI', icon: Sparkles, hidden: isAssignmentLocked },
        { key: 'chat', label: 'Chat', icon: MessageCircle, hidden: isAssignmentLocked },
        { key: 'video', label: 'Video', icon: Video, hidden: isAssignmentLocked || !videoEnabled },
    ];
    const openStudio = (visionView: string) => {
        if (!studioReady) return;
        editor.current?.contentWindow?.postMessage({ visionView }, window.location.origin);
    };

    const steps = [
        'Preparing your workspace and saved files',
        'Checking the editor connection',
        'Opening vision.dev',
    ];

    return (
        <div className="flex h-screen w-screen flex-col overflow-hidden bg-[#05080F] text-vl-ink">
            <Head title={`${workspaceName} — IDE`} />

            {/* Slim 40px Sovereign IDE Command Bar */}
            <header className="flex h-10 shrink-0 items-center justify-between gap-3 border-b border-vl-border/15 bg-vl-rail/95 px-3 text-xs backdrop-blur-xl">
                <div className="flex items-center gap-3 min-w-0">
                    <Link
                        href="/workspace"
                        prefetch="hover"
                        className="inline-flex items-center gap-1.5 rounded-full px-2 py-1 text-vl-ink-secondary hover:bg-vl-surface-raised hover:text-vl-ink transition-colors"
                    >
                        <ArrowLeft aria-label="Workspaces" className="h-3.5 w-3.5" />
                        <span className="hidden sm:inline">Workspaces</span>
                    </Link>

                    <span className="h-4 w-px bg-vl-border/20" />
                    <img className="h-5 w-5 shrink-0" src="/icons/logo-orange.svg" alt="vision.dev" />
                    <span className="hidden font-semibold tracking-tight text-orange-500 lg:inline">vision.dev</span>
                    <span className="truncate font-display text-xs font-semibold text-vl-ink">
                        {workspaceName}
                    </span>
                    {isAssignmentLocked && (
                        <StatusPill tone="amber" pulse>
                            <Lock className="h-3 w-3" />
                            Exam Lockdown
                        </StatusPill>
                    )}
                </div>

                <div className="flex items-center gap-2.5">
                    {nativeStudio ? (
                        <nav aria-label="Studio tools" aria-busy={!studioReady} className="flex items-center gap-0.5">
                            {studioViews.filter(view => !view.hidden).map(({ key, label, icon: Icon }) => (
                                <button key={key} type="button" title={studioReady ? label : 'Waiting for the editor to start'} aria-label={label}
                                    disabled={!ideUrl || !studioReady} onClick={() => openStudio(key)}
                                    className="inline-flex h-7 items-center gap-1.5 rounded-md px-2 font-medium text-vl-ink-secondary transition-colors hover:bg-orange-500/10 hover:text-orange-500 disabled:opacity-40">
                                    <Icon className="h-3.5 w-3.5" />
                                    <span className="hidden md:inline">{label}</span>
                                    {key === 'agent' && pendingPatches > 0 && (
                                        <span className="rounded-full bg-orange-500 px-1 text-black">{pendingPatches}</span>
                                    )}
                                </button>
                            ))}
                        </nav>
                    ) : (
                        <>
                            <div className="hidden lg:flex items-center gap-3 rounded-full bg-vl-surface/70 px-2.5 py-1 font-mono text-[11px] text-vl-ink-secondary tabular-nums">
                                <span className="inline-flex items-center gap-1">
                                    <Cpu className="h-3 w-3 text-sky-400" />
                                    {cpu}
                                </span>
                                <span className="text-vl-ink-muted">·</span>
                                <span>{memory}</span>
                            </div>

                            <div className="inline-flex items-center gap-1.5 rounded-full bg-amber-500/15 px-2.5 py-1 font-mono text-[11px] text-amber-400 tabular-nums">
                                <GitPullRequestDraft className="h-3.5 w-3.5" />
                                <span>{pendingPatches} patches</span>
                            </div>

                        </>
                    )}
                    <Link
                        href={`/workspace/${workspace.slug}/rebuild`}
                        title="Recreate workspace environment"
                        className="inline-flex h-7 w-7 items-center justify-center rounded-full bg-vl-surface text-vl-ink-secondary hover:text-sky-400 transition-colors"
                    >
                        <RefreshCw className="h-3.5 w-3.5" />
                    </Link>

                    {!nativeStudio && !isAssignmentLocked && <WorkspaceChat key={workspace.slug} slug={workspace.slug} />}
                    {!nativeStudio && videoEnabled && !isAssignmentLocked && <WorkspaceCall slug={workspace.slug} />}
                    <ThemeToggle className="!h-7 !w-7 !rounded-full" />
                </div>
            </header>

            {/* Full-Viewport IDE Stage */}
            <main className="relative flex-1 bg-[#05080F]">
                {ideUrl ? (
                    <iframe
                        id="vscode-frame"
                        ref={editor}
                        onLoad={probeStudio}
                        src={ideUrl}
                        title={`vision.dev — ${workspaceName}`}
                        className="h-[calc(100vh-40px)] w-full border-0"
                        allow="clipboard-read; clipboard-write; camera; microphone; fullscreen; display-capture"
                    />
                ) : (
                    <div className="flex h-full items-center justify-center p-6">
                        <motion.div
                            initial={{ opacity: 0, y: 12 }}
                            animate={{ opacity: 1, y: 0 }}
                            className="w-full max-w-md rounded-2xl bg-[#0B1220] p-7 text-slate-200 shadow-2xl ring-1 ring-white/10"
                        >
                            <div className="flex items-center gap-3">
                                <Loader2 className="h-5 w-5 animate-spin text-sky-400" />
                                <h2 className="font-display text-lg font-semibold text-white">
                                    Booting {workspaceName}
                                </h2>
                            </div>

                            {bootError ? (
                                <div className="mt-5 rounded-xl bg-rose-500/15 p-4 text-xs text-rose-200">
                                    {bootError}
                                </div>
                            ) : (
                                <ul className="mt-6 space-y-3.5">
                                    {steps.map((label, i) => {
                                        const stepNum = i + 1;
                                        const done = bootStep > stepNum;
                                        const current = bootStep === stepNum;
                                        return (
                                            <li key={label} className="flex items-center gap-3 text-xs">
                                                {done ? (
                                                    <CheckCircle2 className="h-4 w-4 shrink-0 text-teal-400" />
                                                ) : current ? (
                                                    <Loader2 className="h-4 w-4 shrink-0 animate-spin text-sky-400" />
                                                ) : (
                                                    <span className="h-4 w-4 shrink-0 rounded-full border border-white/20" />
                                                )}
                                                <span className={done || current ? 'text-white' : 'text-slate-500'}>
                                                    {label}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </motion.div>
                    </div>
                )}
            </main>
        </div>
    );
}
