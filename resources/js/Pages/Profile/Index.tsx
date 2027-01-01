import React from 'react';
import { Link, useForm } from '@inertiajs/react';
import { Award, ExternalLink, Settings, Trophy, Zap } from 'lucide-react';
import { PortalLayout } from '@/layouts/PortalLayout';
import { SpotlightSurface } from '@/components/ui/Primitives';

interface ProfileShowcaseProps {
    portfolio: { key: string | null; projects: number[]; choices: Array<{ id: number; name: string; language: string }>; activity: boolean };
    user: {
        id: number;
        name: string;
        email: string;
        role: string;
        student_id?: string | null;
        xp: number;
        level: number;
        rank_title: string;
    };
    badges: Array<{ id: number; badge_name?: string; name?: string; earned_at?: string }>;
    leaderboard: Array<{ id: number; name: string; xp: number; level: number; rank_title: string }>;
    transactions: Array<{ id: number; amount: number; reason: string; created_at: string }>;
    nextLevelXp: number;
    progressPercent: number;
}

export default function ProfileIndex({
    portfolio,
    user,
    badges,
    leaderboard,
    transactions,
    nextLevelXp,
    progressPercent,
}: ProfileShowcaseProps) {
    const share = useForm({ published: true, activity: portfolio.activity, projects: portfolio.projects });
    return (
        <PortalLayout title="Academic Showcase" pageTitle="Academic Showcase">
            <div className="space-y-6">
                <div className="rounded-xl bg-gradient-to-br from-sky-500 via-blue-600 to-teal-500 p-7 text-white shadow-xl">
                    <div className="flex flex-wrap items-center justify-between gap-6">
                        <div className="space-y-1">
                            <p className="font-mono text-xs text-sky-100/90 capitalize">
                                {user.role} {user.student_id ? `· ${user.student_id}` : ''}
                            </p>
                            <h2 className="font-display text-3xl font-semibold">{user.name}</h2>
                            <p className="text-sm text-sky-100">
                                Level {user.level} {user.rank_title} · {user.xp.toLocaleString()} / {nextLevelXp.toLocaleString()} XP
                            </p>
                        </div>

                        <div className="flex flex-wrap gap-2.5">
                            {portfolio.key && (
                                <Link
                                    href={`/u/${portfolio.key}`}
                                    className="inline-flex items-center gap-1.5 rounded-full bg-white/20 px-4 py-2 text-xs font-semibold text-white hover:bg-white/30 transition-colors"
                                >
                                    Public Portfolio
                                    <ExternalLink className="h-3.5 w-3.5" />
                                </Link>
                            )}
                            <Link
                                href="/profile"
                                className="inline-flex items-center gap-1.5 rounded-full bg-white px-4 py-2 text-xs font-semibold text-blue-700 hover:bg-sky-50 transition-colors"
                            >
                                <Settings className="h-3.5 w-3.5" />
                                Account Settings
                            </Link>
                        </div>
                    </div>

                    <div className="mt-5 h-2.5 w-full overflow-hidden rounded-full bg-white/20">
                        <div
                            className="h-full rounded-full bg-white"
                            style={{ width: `${Math.round(progressPercent)}%` }}
                        />
                    </div>
                </div>

                {user.role === 'student' && <SpotlightSurface className="space-y-4 p-6">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h3 className="font-display text-lg font-semibold">Portfolio visibility</h3>
                        <span role="status" className="text-sm font-semibold">{portfolio.key ? 'Published' : 'Private'}</span>
                    </div>
                    <p className="text-sm text-vl-ink-secondary">Anyone with your link can see your name, level, XP, login streak, badges and the project names and languages you select. Your code stays private.</p>
                    {portfolio.choices.length > 0 && <fieldset className="max-h-52 overflow-auto">
                        <legend className="text-sm font-semibold">Select up to 20 projects</legend>
                        {portfolio.choices.map(item => <label key={item.id} className="flex min-h-11 items-center gap-3 text-sm">
                            <input type="checkbox" checked={share.data.projects.includes(item.id)}
                                onChange={e => share.setData('projects', e.target.checked ? [...share.data.projects, item.id] : share.data.projects.filter(id => id !== item.id))} />
                            {item.name} · {item.language}
                        </label>)}
                    </fieldset>}
                    <label className="flex min-h-11 items-center gap-3 text-sm">
                        <input type="checkbox" checked={share.data.activity} onChange={e => share.setData('activity', e.target.checked)} />
                        Share my submission dates and time-of-day summary for the past 60 days
                    </label>
                    {Object.values(share.errors).map(error => <p key={error} role="alert">{error}</p>)}
                    <div className="flex flex-wrap gap-3">
                        <button className="vl-btn-primary" disabled={share.processing} onClick={() => share.put('/profile/portfolio', { preserveScroll: true })}>{portfolio.key ? 'Update portfolio' : 'Publish portfolio'}</button>
                        {portfolio.key && <Link method="put" as="button" data={{ published: false }} href="/profile/portfolio" className="vl-btn-secondary" preserveState={false} preserveScroll>Unpublish and revoke link</Link>}
                    </div>
                </SpotlightSurface>}

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <SpotlightSurface accent="amber" className="!rounded-2xl p-6 lg:col-span-5">
                        <div className="mb-4 flex items-center justify-between">
                            <h3 className="font-display text-lg font-semibold text-vl-ink">Campus Leaderboard</h3>
                            <Trophy className="h-4 w-4 text-amber-400" />
                        </div>
                        <div className="space-y-2.5">
                            {leaderboard.map((entry, idx) => (
                                <div
                                    key={entry.id}
                                    className="flex items-center justify-between rounded-xl bg-vl-bg/80 px-4 py-2.5"
                                >
                                    <div className="flex items-center gap-3 min-w-0">
                                        <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-sky-500/15 font-mono text-xs font-bold text-sky-500 tabular-nums">
                                            #{idx + 1}
                                        </span>
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-semibold text-vl-ink">{entry.name}</p>
                                            <p className="text-[11px] text-vl-ink-muted">
                                                Lvl {entry.level} · {entry.rank_title}
                                            </p>
                                        </div>
                                    </div>
                                    <span className="font-mono text-xs font-semibold text-teal-500 tabular-nums">
                                        {entry.xp.toLocaleString()} XP
                                    </span>
                                </div>
                            ))}
                        </div>
                    </SpotlightSurface>

                    <div className="space-y-6 lg:col-span-7">
                        <SpotlightSurface className="!rounded-2xl p-6">
                            <div className="mb-4 flex items-center justify-between">
                                <h3 className="font-display text-lg font-semibold text-vl-ink">Badges</h3>
                                <Award className="h-4 w-4 text-sky-400" />
                            </div>
                            {badges.length === 0 ? (
                                <p className="text-xs text-vl-ink-muted">No badges earned yet.</p>
                            ) : (
                                <div className="flex flex-wrap gap-2">
                                    {badges.map((b) => (
                                        <span
                                            key={b.id}
                                            className="rounded-full bg-sky-500/15 px-3.5 py-1.5 text-xs font-semibold text-sky-600 dark:text-sky-300"
                                        >
                                            {b.badge_name || b.name || 'Milestone'}
                                        </span>
                                    ))}
                                </div>
                            )}
                        </SpotlightSurface>

                        <SpotlightSurface accent="teal" className="!rounded-2xl p-6">
                            <div className="mb-4 flex items-center justify-between">
                                <h3 className="font-display text-lg font-semibold text-vl-ink">XP History</h3>
                                <Zap className="h-4 w-4 text-teal-400" />
                            </div>
                            <div className="space-y-2">
                                {transactions.length === 0 ? (
                                    <p className="text-xs text-vl-ink-muted">No XP activity yet.</p>
                                ) : (
                                    transactions.slice(0, 10).map((t) => (
                                        <div key={t.id} className="flex items-center justify-between rounded-xl bg-vl-bg/80 px-4 py-2.5 text-xs">
                                            <span className="truncate text-vl-ink">{t.reason}</span>
                                            <span className="font-mono font-semibold text-teal-500 tabular-nums">+{t.amount} XP</span>
                                        </div>
                                    ))
                                )}
                            </div>
                        </SpotlightSurface>
                    </div>
                </div>
            </div>
        </PortalLayout>
    );
}
