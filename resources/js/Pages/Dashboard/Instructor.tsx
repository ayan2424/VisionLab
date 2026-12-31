import { MetricHistory } from '@/components/MetricHistory';
import React, { Suspense, lazy, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import {
    Cell,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip,
} from 'recharts';
import {
    AlertTriangle,
    ArrowRight,
    ArrowUpRight,
    BookOpen,
    Box,
    CheckSquare,
    Cpu,
    LayoutGrid,
    Plus,
    ShieldAlert,
    Users,
} from 'lucide-react';
import { cn } from '@/lib/cn';
import { useTheme } from '@/components/ThemeProvider';
import { PortalLayout } from '@/layouts/PortalLayout';
import { MagneticButton, SpotlightSurface, StatusPill } from '@/components/ui/Primitives';

const LabRoom3DStage = lazy(() => import('@/components/three/LabRoom3DStage'));

interface InstructorCourse {
    id: number;
    title: string;
    slug: string;
    enrollment_code?: string;
    students_count?: number;
}

interface RecentSubmission {
    id: number;
    status: string;
    grade: number | null;
    created_at: string;
    student?: { name: string } | null;
    assignment?: { title: string; max_points: number; course?: { title: string } | null } | null;
}

interface InstructorDashboardProps {
    courses: InstructorCourse[];
    pendingGrading: number;
    totalStudents: number;
    recentSubmissions: RecentSubmission[];
    lateSubmissions: number;
    activeWorkspaceCount: number;
    gradedCount: number;
    avgGrade: number | null;
    pendingPatches: number;
}

export default function InstructorDashboard({
    courses,
    pendingGrading,
    totalStudents,
    recentSubmissions,
    lateSubmissions,
    activeWorkspaceCount,
    gradedCount,
    avgGrade,
    pendingPatches,
}: InstructorDashboardProps) {
    const { isDark } = useTheme();
    const [viewMode, setViewMode] = useState<'studio' | 'lab3d'>('studio');

    const donutData = useMemo(() => {
        const rows = [
            { name: 'Graded', value: gradedCount, color: '#2DD4BF' },
            { name: 'On time', value: pendingGrading - lateSubmissions, color: '#38BDF8' },
            { name: 'Late', value: lateSubmissions, color: '#FBBF24' },
        ];
        const total = rows.reduce((s, r) => s + r.value, 0);
        return total > 0 ? rows : [{ name: 'No Data', value: 1, color: '#334155' }];
    }, [gradedCount, pendingGrading, lateSubmissions]);

    const summaryCards = useMemo(
        () => [
            {
                id: 'grading',
                label: 'Pending Grading',
                value: pendingGrading,
                chip: `${lateSubmissions} late`,
                icon: CheckSquare,
                chipTone: 'bg-amber-500/15 text-amber-600 dark:text-amber-300',
                iconTone: 'bg-amber-500/15 text-amber-500 dark:text-amber-300',
                href: '/submissions',
            },
            {
                id: 'students',
                label: 'Course enrollments',
                value: totalStudents,
                chip: `${courses.length} ${courses.length === 1 ? 'course' : 'courses'}`,
                icon: Users,
                chipTone: 'bg-sky-500/15 text-sky-600 dark:text-sky-300',
                iconTone: 'bg-sky-500/15 text-sky-500 dark:text-sky-300',
                href: '/courses',
            },
            {
                id: 'containers',
                label: 'Running workspaces',
                value: activeWorkspaceCount,
                chip: 'Courses',
                icon: Cpu,
                chipTone: 'bg-teal-500/15 text-teal-600 dark:text-teal-300',
                iconTone: 'bg-teal-500/15 text-teal-500 dark:text-teal-300',
                href: '/courses',
            },
            {
                id: 'patches',
                label: 'Pending AI Patches',
                value: pendingPatches,
                chip: 'Review',
                icon: ShieldAlert,
                chipTone: 'bg-sky-500/15 text-sky-600 dark:text-sky-300',
                iconTone: 'bg-sky-500/15 text-sky-500 dark:text-sky-300',
                href: '/courses',
            },
        ],
        [pendingGrading, lateSubmissions, totalStudents, courses.length, activeWorkspaceCount, pendingPatches]
    );

    const tooltipStyle = {
        backgroundColor: isDark ? '#080F1D' : '#FFFFFF',
        border: isDark ? '1px solid rgba(255,255,255,0.12)' : '1px solid rgba(15,23,42,0.1)',
        borderRadius: '18px',
        fontSize: '12px',
        padding: '8px 14px',
    };

    return (
        <PortalLayout title="Faculty Dashboard" pageTitle="Faculty Studio">
            <div className="space-y-6">
                {/* Header + Full-Pill Overview / 3D lab switcher */}
                <div className="flex flex-col justify-between gap-4 lg:flex-row lg:items-end">
                    <div className="space-y-1">
                        <h2 className="font-display text-2xl font-semibold tracking-[-0.028em] text-vl-ink sm:text-3xl">
                            Instruction &amp; Grading Studio
                        </h2>
                        <p className="text-sm text-vl-ink-secondary">
                            Review student submissions, track active workspaces and manage your courses.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2.5">
                        <div className="inline-flex items-center gap-1 rounded-full bg-vl-surface/90 p-1.5 ring-1 ring-inset ring-vl-border/15">
                            {[
                                { id: 'studio' as const, label: 'Overview', icon: LayoutGrid },
                                { id: 'lab3d' as const, label: '3D lab', icon: Box },
                            ].map((tab) => {
                                const Icon = tab.icon;
                                const active = viewMode === tab.id;
                                return (
                                    <button
                                        key={tab.id}
                                        type="button"
                                        onClick={() => setViewMode(tab.id)}
                                        className={cn(
                                            'relative inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full px-4 py-1.5 text-xs font-semibold transition-colors',
                                            active ? 'text-white' : 'text-vl-ink-secondary hover:text-vl-ink'
                                        )}
                                    >
                                        {active && (
                                            <motion.span
                                                layoutId="instructor-view-pill"
                                                transition={{ type: 'spring', stiffness: 360, damping: 30 }}
                                                className="absolute inset-0 rounded-full bg-gradient-to-r from-sky-500 to-blue-600 shadow-md"
                                            />
                                        )}
                                        <Icon className="relative z-10 h-3.5 w-3.5" />
                                        <span className="relative z-10">{tab.label}</span>
                                    </button>
                                );
                            })}
                        </div>

                        <MagneticButton href="/courses/create" size="sm" variant="primary">
                            <Plus className="h-3.5 w-3.5" />
                            Create Course
                        </MagneticButton>
                    </div>
                </div>

                <AnimatePresence mode="wait">
                    {viewMode === 'lab3d' ? (
                        <motion.div
                            key="inst-lab3d"
                            initial={{ opacity: 0, y: 10 }}
                            animate={{ opacity: 1, y: 0 }}
                            exit={{ opacity: 0, y: -8 }}
                            transition={{ duration: 0.22, ease: [0.16, 1, 0.3, 1] }}
                        >
                            <Suspense
                                fallback={
                                    <div className="flex h-[560px] items-center justify-center rounded-xl bg-vl-surface text-sm text-vl-ink-muted">
                                        Loading sample classroom…
                                    </div>
                                }
                            >
                                <LabRoom3DStage isDark={isDark} />
                            </Suspense>
                        </motion.div>
                    ) : (
                        <motion.div
                            key="inst-studio"
                            initial={{ opacity: 0, y: 10 }}
                            animate={{ opacity: 1, y: 0 }}
                            exit={{ opacity: 0, y: -8 }}
                            transition={{ duration: 0.22, ease: [0.16, 1, 0.3, 1] }}
                            className="space-y-6"
                        >
                            {/* Dashboard summary */}
                            <div className="grid grid-cols-[repeat(auto-fit,minmax(225px,1fr))] gap-4">
                                {summaryCards.map((stat, idx) => {
                                    const Icon = stat.icon;
                                    return (
                                        <motion.div
                                            key={stat.id}
                                            initial={{ opacity: 0, y: 12 }}
                                            animate={{ opacity: 1, y: 0 }}
                                            transition={{ duration: 0.24, delay: idx * 0.04, ease: [0.16, 1, 0.3, 1] }}
                                        >
                                            <SpotlightSurface className="!rounded-2xl p-5">
                                                <div className="flex items-center justify-between gap-2">
                                                    <div className="flex items-center gap-2.5">
                                                        <span className={cn('flex h-9 w-9 items-center justify-center rounded-full', stat.iconTone)}>
                                                            <Icon className="h-4 w-4" />
                                                        </span>
                                                        <span className="text-xs font-medium text-vl-ink-secondary">{stat.label}</span>
                                                    </div>
                                                    <span className={cn('shrink-0 whitespace-nowrap rounded-full px-2.5 py-0.5 font-mono text-[10px] font-semibold', stat.chipTone)}>
                                                        {stat.chip}
                                                    </span>
                                                </div>

                                                <div className="mt-4 flex items-end justify-between gap-3">
                                                    <p className="font-display text-3xl font-semibold tracking-tight text-vl-ink tabular-nums">
                                                        {stat.value}
                                                    </p>
                                                    <MetricHistory metric={stat.id} label={stat.label} />
                                                    <Link
                                                        href={stat.href}
                                                        aria-label={`${stat.id === 'grading' ? 'Open grading queue' : 'View courses'}`}
                                                        className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-vl-surface-raised text-vl-ink-secondary transition hover:bg-sky-500/15 hover:text-sky-500 focus-visible:ring-2 focus-visible:ring-sky-500"
                                                    >
                                                        <ArrowUpRight className="h-4 w-4" aria-hidden />
                                                    </Link>
                                                </div>
                                            </SpotlightSurface>
                                        </motion.div>
                                    );
                                })}
                            </div>

                            {/* Row 2 — V21 Mixed-Contrast Bento Trio (Gradient Hero + Obsidian Forensics + Circular Donut) */}
                            <div className="grid grid-cols-1 gap-5 lg:grid-cols-12">
                                {/* 5-Col Sapphire-Teal Gradient Course Launch Card */}
                                <div className="relative overflow-hidden rounded-2xl bg-gradient-to-br from-sky-500 via-blue-600 to-teal-500 p-7 text-white shadow-[0_24px_60px_-20px_rgba(14,165,233,0.55)] lg:col-span-5">
                                    <div
                                        aria-hidden="true"
                                        className="pointer-events-none absolute -top-14 -right-12 h-44 w-44 rounded-full bg-white/15 blur-2xl"
                                    />
                                    <div className="relative z-10 flex h-full flex-col justify-between gap-6">
                                        <div>
                                            <p className="font-mono text-[11px] text-sky-100/90">FACULTY COMMAND</p>
                                            <h3 className="mt-1 font-display text-2xl font-semibold tracking-tight">
                                                {courses.length} active course section{courses.length === 1 ? '' : 's'}
                                            </h3>
                                            <p className="mt-2 text-xs leading-relaxed text-sky-100/90">
                                                Review the grading queue or open a course below to manage its assignments and roster.
                                            </p>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-2.5">
                                            <Link
                                                href="/submissions"
                                                className="inline-flex items-center gap-1.5 rounded-full bg-white px-4 py-2 text-xs font-semibold text-blue-700 hover:bg-sky-50 transition-colors"
                                            >
                                                Open Grading Queue ({pendingGrading})
                                                <ArrowUpRight className="h-3.5 w-3.5" />
                                            </Link>
                                            <button
                                                type="button"
                                                onClick={() => setViewMode('lab3d')}
                                                className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-4 py-2 text-xs font-semibold text-white hover:bg-white/25 transition-colors"
                                            >
                                                <Box className="h-3.5 w-3.5" />
                                                3D lab
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                {/* 4-Col High-Contrast Obsidian VisionGuard Pulse Card */}
                                <div className="rounded-2xl bg-[#070C16] p-7 text-slate-100 shadow-[0_24px_60px_-24px_rgba(0,0,0,0.65)] ring-1 ring-white/10 lg:col-span-4">
                                    <div className="flex h-full flex-col justify-between gap-6">
                                        <div className="flex items-start justify-between gap-3">
                                            <div>
                                                <p className="font-mono text-[11px] text-amber-300">COHORT PULSE</p>
                                                <h3 className="mt-1 font-display text-2xl font-semibold text-white tabular-nums">
                                                    {avgGrade !== null ? `${Number(avgGrade).toFixed(1)}% Avg` : 'Awaiting Grades'}
                                                </h3>
                                            </div>
                                            <span className="flex h-10 w-10 items-center justify-center rounded-full bg-amber-500/15 text-amber-300">
                                                <AlertTriangle className="h-5 w-5" />
                                            </span>
                                        </div>

                                        <div className="grid grid-cols-2 gap-3 rounded-xl bg-white/5 p-4 font-mono text-xs tabular-nums">
                                            <div>
                                                <p className="text-[10px] text-slate-400">LATE SUBMISSIONS</p>
                                                <p className="mt-1 text-lg font-semibold text-amber-300">{lateSubmissions}</p>
                                            </div>
                                            <div>
                                                <p className="text-[10px] text-slate-400">STAGED AI PATCHES</p>
                                                <p className="mt-1 text-lg font-semibold text-sky-300">{pendingPatches}</p>
                                            </div>
                                        </div>

                                        <p className="text-xs text-slate-400">
                                            The average uses points earned across all graded work divided by total available points.
                                        </p>
                                    </div>
                                </div>

                                {/* 3-Col Circular Donut Grading Ratio Card */}
                                <SpotlightSurface className="!rounded-2xl p-6 lg:col-span-3">
                                    <div className="flex items-center justify-between">
                                        <h3 className="font-display text-base font-semibold text-vl-ink">Grading Mix</h3>
                                        <span className="rounded-full bg-vl-surface-raised px-2.5 py-0.5 font-mono text-[10px] text-vl-ink-muted tabular-nums">
                                            {pendingGrading + gradedCount} items
                                        </span>
                                    </div>

                                    <div className="relative mt-2 h-36 w-full">
                                        <ResponsiveContainer width="100%" height="100%">
                                            <PieChart>
                                                <Pie
                                                    data={donutData}
                                                    dataKey="value"
                                                    nameKey="name"
                                                    cx="50%"
                                                    cy="50%"
                                                    innerRadius={42}
                                                    outerRadius={60}
                                                    paddingAngle={4}
                                                    cornerRadius={8}
                                                    stroke="none"
                                                >
                                                    {donutData.map((entry) => (
                                                        <Cell key={entry.name} fill={entry.color} />
                                                    ))}
                                                </Pie>
                                                <Tooltip contentStyle={tooltipStyle} />
                                            </PieChart>
                                        </ResponsiveContainer>
                                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                                            <span className="font-display text-xl font-semibold text-vl-ink tabular-nums">
                                                {pendingGrading}
                                            </span>
                                            <span className="text-[10px] text-vl-ink-muted">Queued</span>
                                        </div>
                                    </div>

                                    <div className="mt-2 flex flex-wrap justify-center gap-1.5 text-[11px]">
                                        {[
                                            { label: 'Graded', val: gradedCount, dot: 'bg-teal-400' },
                                            { label: 'On time', val: pendingGrading - lateSubmissions, dot: 'bg-sky-400' },
                                            { label: 'Late', val: lateSubmissions, dot: 'bg-amber-400' },
                                        ].map((item) => (
                                            <span
                                                key={item.label}
                                                className="inline-flex items-center gap-1 rounded-full bg-vl-bg/75 px-2.5 py-0.5 text-vl-ink-secondary tabular-nums"
                                            >
                                                <span className={cn('h-1.5 w-1.5 rounded-full', item.dot)} />
                                                {item.label}: {item.val}
                                            </span>
                                        ))}
                                    </div>
                                </SpotlightSurface>
                            </div>

                            {/* Row 3 — Submissions Queue & Courses List */}
                            <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                                <SpotlightSurface accent="sky" className="!rounded-2xl p-6 lg:col-span-7">
                                    <div className="mb-5 flex items-center justify-between">
                                        <h3 className="font-display text-lg font-semibold text-vl-ink">
                                            Recent Submissions
                                        </h3>
                                        <Link
                                            href="/submissions"
                                            className="inline-flex items-center gap-1 rounded-full bg-vl-surface-raised px-3.5 py-1.5 text-xs font-medium text-sky-500 hover:bg-sky-500/15 transition-colors"
                                        >
                                            Open queue <ArrowRight className="h-3.5 w-3.5" />
                                        </Link>
                                    </div>

                                    {recentSubmissions.length === 0 ? (
                                        <p className="py-10 text-center text-sm text-vl-ink-muted">
                                            No recent student submissions.
                                        </p>
                                    ) : (
                                        <div className="space-y-2.5">
                                            {recentSubmissions.map((sub) => (
                                                <Link
                                                    key={sub.id}
                                                    href={`/submissions/${sub.id}`}
                                                    className="flex items-center justify-between gap-4 rounded-xl bg-vl-bg/75 px-5 py-3 hover:bg-vl-surface-raised/85 transition-colors"
                                                >
                                                    <div className="min-w-0">
                                                        <p className="truncate text-sm font-semibold text-vl-ink">
                                                            {sub.student?.name ?? 'Student'} — {sub.assignment?.title ?? 'Assignment'}
                                                        </p>
                                                        <p className="truncate text-xs text-vl-ink-muted">
                                                            {sub.assignment?.course?.title ?? ''}
                                                        </p>
                                                    </div>
                                                    <StatusPill
                                                        tone={
                                                            sub.status === 'graded'
                                                                ? 'teal'
                                                                : sub.status === 'late'
                                                                ? 'rose'
                                                                : 'amber'
                                                        }
                                                    >
                                                        {sub.status}
                                                    </StatusPill>
                                                </Link>
                                            ))}
                                        </div>
                                    )}
                                </SpotlightSurface>

                                <SpotlightSurface className="!rounded-2xl p-6 lg:col-span-5">
                                    <div className="mb-5 flex items-center justify-between">
                                        <h3 className="font-display text-lg font-semibold text-vl-ink">Your Courses</h3>
                                        <span className="flex h-8 w-8 items-center justify-center rounded-full bg-sky-500/15 text-sky-400">
                                            <BookOpen className="h-4 w-4" />
                                        </span>
                                    </div>
                                    <div className="space-y-2.5">
                                        {courses.length === 0 ? (
                                            <p className="py-6 text-center text-xs text-vl-ink-muted">
                                                No courses created yet.
                                            </p>
                                        ) : (
                                            courses.map((course) => (
                                                <Link
                                                    key={course.id}
                                                    href={`/courses/${course.slug}`}
                                                    className="flex items-center justify-between gap-3 rounded-xl bg-vl-bg/75 px-4 py-3.5 hover:bg-vl-surface-raised/85 transition-colors"
                                                >
                                                    <div className="min-w-0">
                                                        <p className="truncate text-sm font-semibold text-vl-ink">
                                                            {course.title}
                                                        </p>
                                                        <p className="font-mono text-[11px] text-vl-ink-muted">
                                                            Code: {course.enrollment_code ?? '—'}
                                                        </p>
                                                    </div>
                                                    <span className="shrink-0 rounded-full bg-sky-500/15 px-3 py-1 font-mono text-xs font-semibold text-sky-500 dark:text-sky-300 tabular-nums">
                                                        {course.students_count ?? 0} seats
                                                    </span>
                                                </Link>
                                            ))
                                        )}
                                    </div>
                                </SpotlightSurface>
                            </div>
                        </motion.div>
                    )}
                </AnimatePresence>
            </div>
        </PortalLayout>
    );
}
