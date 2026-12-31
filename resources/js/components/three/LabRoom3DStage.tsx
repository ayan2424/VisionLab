import React, { useEffect, useMemo, useRef, useState } from 'react';
import * as THREE from 'three';
import { Canvas, useFrame } from '@react-three/fiber';
import { ContactShadows, Environment, Lightformer, OrbitControls, RoundedBox } from '@react-three/drei';
import { AnimatePresence, motion } from 'motion/react';
import {
    ArrowUpRight,
    Bot,
    Send,
    Sparkles,
    Terminal,
    X,
} from 'lucide-react';
import { cn } from '@/lib/cn';

export interface LabSeatTelemetry {
    id: string;
    seatLabel: string;
    studentName: string;
    workspaceSlug: string;
    course: string;
    language: string;
    status: 'running' | 'reviewing_patch' | 'exam_locked';
    cpu: string;
    memory: string;
    pending: number;
    assistantEnabled: boolean;
    lastHeartbeat: string | null;
    position: [number, number, number];
    shirtColor: string;
}

type Reading = Omit<LabSeatTelemetry, 'position' | 'shirtColor' | 'seatLabel'>;
type Room = { seats: Reading[]; pages: number; offline: number; observed: string };
const palette = ['#0EA5E9', '#F59E0B', '#14B8A6', '#2563EB', '#0284C7', '#0D9488'];

/* ── Live Wall Telemetry Screen Texture (1024×512) ───────────────────────── */
function createWallBoardTexture(activeCount: number, patchCount: number): THREE.CanvasTexture {
    const canvas = document.createElement('canvas');
    canvas.width = 1024;
    canvas.height = 512;
    const ctx = canvas.getContext('2d')!;

    ctx.fillStyle = '#070C16';
    ctx.fillRect(0, 0, 1024, 512);

    ctx.fillStyle = '#38BDF8';
    ctx.font = '700 22px "JetBrains Mono", monospace';
    ctx.fillText('VISIONLAB CLASSROOM', 44, 60);

    ctx.fillStyle = '#2DD4BF';
    ctx.font = '700 64px "Satoshi", sans-serif';
    ctx.fillText(`${activeCount} Active Seats`, 44, 152);

    ctx.fillStyle = '#FBBF24';
    ctx.font = '600 28px "JetBrains Mono", monospace';
    ctx.fillText(`${patchCount} Pending AI Patches`, 44, 206);

    for (let i = 0; i < 6; i++) {
        ctx.fillStyle = i < activeCount ? '#2DD4BF' : '#223048';
        ctx.beginPath();
        ctx.roundRect(48 + i * 152, 310, 126, 96, 12);
        ctx.fill();
    }

    const tex = new THREE.CanvasTexture(canvas);
    tex.colorSpace = THREE.SRGBColorSpace;
    tex.needsUpdate = true;
    return tex;
}

/* ── Individual Interactive 3D Lab Workstation + Stylized Student Avatar ─── */
function LabDeskUnit({
    seat,
    selected,
    isDark,
    onSelect,
}: {
    seat: LabSeatTelemetry;
    selected: boolean;
    isDark: boolean;
    onSelect: (seat: LabSeatTelemetry) => void;
}) {
    const [hovered, setHovered] = useState(false);
    const beaconRef = useRef<THREE.Mesh>(null);

    const statusColor =
        seat.status === 'reviewing_patch'
            ? '#FBBF24'
            : seat.status === 'exam_locked'
            ? '#2DD4BF'
            : '#38BDF8';

    useFrame((state) => {
        if (beaconRef.current) {
            const scale = selected ? 1.25 + Math.sin(state.clock.elapsedTime * 4) * 0.15 : 1;
            beaconRef.current.scale.setScalar(scale);
        }
    });

    return (
        <group
            position={seat.position}
            onClick={(e) => {
                e.stopPropagation();
                onSelect(seat);
            }}
            onPointerOver={(e) => {
                e.stopPropagation();
                setHovered(true);
                document.body.style.cursor = 'pointer';
            }}
            onPointerOut={() => {
                setHovered(false);
                document.body.style.cursor = 'auto';
            }}
        >
            {/* Selection Floor Halo Ring */}
            {(selected || hovered) && (
                <mesh rotation={[-Math.PI / 2, 0, 0]} position={[0, 0.015, 0.05]}>
                    <ringGeometry args={[0.56, 0.68, 48]} />
                    <meshBasicMaterial color={statusColor} transparent opacity={selected ? 0.85 : 0.45} />
                </mesh>
            )}

            {/* Sculpted Architectural Desk Top */}
            <RoundedBox args={[1.18, 0.07, 0.66]} radius={0.03} smoothness={4} position={[0, 0.56, 0]}>
                <meshStandardMaterial
                    color={isDark ? '#1E293B' : '#FFFFFF'}
                    roughness={0.35}
                    metalness={0.12}
                />
            </RoundedBox>

            {/* Desk Legs */}
            {[-0.5, 0.5].map((lx) => (
                <mesh key={lx} position={[lx, 0.28, 0]}>
                    <boxGeometry args={[0.055, 0.54, 0.52]} />
                    <meshStandardMaterial color={isDark ? '#0F172A' : '#CBD5E1'} metalness={0.6} roughness={0.35} />
                </mesh>
            ))}

            {/* Laptop on Desk */}
            <RoundedBox args={[0.42, 0.025, 0.28]} radius={0.01} position={[0, 0.61, -0.02]}>
                <meshStandardMaterial color="#334155" metalness={0.85} roughness={0.25} />
            </RoundedBox>
            <group position={[0, 0.74, -0.15]} rotation={[-0.22, 0, 0]}>
                <RoundedBox args={[0.42, 0.26, 0.02]} radius={0.01}>
                    <meshStandardMaterial color="#1E293B" metalness={0.8} roughness={0.25} />
                </RoundedBox>
                <mesh position={[0, 0, 0.012]}>
                    <planeGeometry args={[0.37, 0.21]} />
                    <meshStandardMaterial
                        color="#05080F"
                        emissive={statusColor}
                        emissiveIntensity={selected ? 1.5 : 0.85}
                    />
                </mesh>
            </group>

            {/* Stylized Clean Student Figure Seated at Desk */}
            <group position={[0, 0, 0.34]}>
                {/* Chair Base */}
                <RoundedBox args={[0.42, 0.06, 0.4]} radius={0.025} position={[0, 0.34, 0]}>
                    <meshStandardMaterial color="#1E293B" roughness={0.5} />
                </RoundedBox>
                <RoundedBox args={[0.4, 0.38, 0.06]} radius={0.025} position={[0, 0.54, 0.18]}>
                    <meshStandardMaterial color="#1E293B" roughness={0.5} />
                </RoundedBox>

                {/* Torso */}
                <RoundedBox args={[0.34, 0.38, 0.22]} radius={0.09} position={[0, 0.56, -0.02]}>
                    <meshStandardMaterial color={seat.shirtColor} roughness={0.55} />
                </RoundedBox>

                {/* Head */}
                <mesh position={[0, 0.9, -0.02]}>
                    <sphereGeometry args={[0.145, 24, 24]} />
                    <meshStandardMaterial color="#E2B89B" roughness={0.62} />
                </mesh>
                {/* Hair Cap */}
                <mesh position={[0, 0.95, 0.01]} rotation={[-0.25, 0, 0]}>
                    <sphereGeometry args={[0.15, 20, 16, 0, Math.PI * 2, 0, Math.PI * 0.56]} />
                    <meshStandardMaterial color="#1E293B" roughness={0.75} />
                </mesh>
            </group>

            {/* Floating Status Beacon Orb above Seat */}
            <mesh ref={beaconRef} position={[0.46, 0.92, -0.14]}>
                <sphereGeometry args={[0.055, 16, 16]} />
                <meshStandardMaterial
                    color={statusColor}
                    emissive={statusColor}
                    emissiveIntensity={2.0}
                    toneMapped={false}
                />
            </mesh>
        </group>
    );
}

/* ── Complete 3D Isometric University Coding Lab Scene ───────────────────── */
function IsometricLabScene({
    seats,
    selectedSeat,
    isDark,
    onSelectSeat,
}: {
    seats: LabSeatTelemetry[];
    selectedSeat: LabSeatTelemetry;
    isDark: boolean;
    onSelectSeat: (seat: LabSeatTelemetry) => void;
}) {
    const wallTexture = useMemo(
        () =>
            createWallBoardTexture(
                seats.length,
                seats.reduce((n, seat) => n + seat.pending, 0)
            ),
        [seats]
    );

    useEffect(() => {
        return () => wallTexture.dispose();
    }, [wallTexture]);

    const floorColor = isDark ? '#0D1524' : '#E7D5C0';
    const wallColor = isDark ? '#0A111E' : '#F8FAFC';

    return (
        <group position={[0.25, -0.75, 0]}>
            {/* Studio Architectural Floor Slab */}
            <RoundedBox args={[8.6, 0.18, 5.4]} radius={0.08} smoothness={4} position={[0, -0.09, 0.7]}>
                <meshStandardMaterial color={floorColor} roughness={0.62} metalness={0.08} />
            </RoundedBox>

            {/* Back Architectural Wall */}
            <RoundedBox args={[8.6, 2.55, 0.16]} radius={0.06} smoothness={4} position={[0, 1.22, -1.92]}>
                <meshStandardMaterial color={wallColor} roughness={0.55} />
            </RoundedBox>

            {/* Wall-Mounted Live Telemetry Wall Screen */}
            <group position={[-0.75, 1.38, -1.8]}>
                <RoundedBox args={[3.5, 1.65, 0.08]} radius={0.05} smoothness={4}>
                    <meshStandardMaterial color="#05080F" metalness={0.6} roughness={0.25} />
                </RoundedBox>
                <mesh position={[0, 0, 0.046]}>
                    <planeGeometry args={[3.32, 1.5]} />
                    <meshBasicMaterial map={wallTexture} toneMapped={false} />
                </mesh>
            </group>

            {/* Secondary Instructor / Exam Proctor Wall Monitor */}
            <group position={[2.45, 1.42, -1.8]}>
                <RoundedBox args={[1.65, 1.12, 0.08]} radius={0.05} smoothness={4}>
                    <meshStandardMaterial color="#05080F" metalness={0.6} roughness={0.25} />
                </RoundedBox>
                <mesh position={[0, 0, 0.046]}>
                    <planeGeometry args={[1.5, 0.96]} />
                    <meshStandardMaterial color="#091322" emissive="#0EA5E9" emissiveIntensity={0.55} />
                </mesh>
            </group>

            {/* 6 Interactive Student Coding Desks */}
            {seats.map((seat) => (
                <LabDeskUnit
                    key={seat.id}
                    seat={seat}
                    selected={selectedSeat.id === seat.id}
                    isDark={isDark}
                    onSelect={onSelectSeat}
                />
            ))}

            {/* Right-Side Seminar Collaboration Round Table (Like Video 3!) */}
            <group position={[2.75, 0, 1.25]}>
                {/* Round Studio Rug */}
                <mesh rotation={[-Math.PI / 2, 0, 0]} position={[0, 0.01, 0]}>
                    <circleGeometry args={[1.18, 48]} />
                    <meshStandardMaterial color={isDark ? '#142034' : '#F1F5F9'} roughness={0.85} />
                </mesh>
                {/* Round Table */}
                <mesh position={[0, 0.56, 0]}>
                    <cylinderGeometry args={[0.76, 0.76, 0.06, 40]} />
                    <meshStandardMaterial color={isDark ? '#1E293B' : '#FFFFFF'} roughness={0.35} />
                </mesh>
                <mesh position={[0, 0.28, 0]}>
                    <cylinderGeometry args={[0.1, 0.16, 0.54, 24]} />
                    <meshStandardMaterial color="#334155" metalness={0.75} roughness={0.25} />
                </mesh>
                {/* Glowing Center Seminar Hub Ring */}
                <mesh rotation={[-Math.PI / 2, 0, 0]} position={[0, 0.595, 0]}>
                    <ringGeometry args={[0.16, 0.22, 32]} />
                    <meshStandardMaterial color="#2DD4BF" emissive="#2DD4BF" emissiveIntensity={1.6} toneMapped={false} />
                </mesh>
                {/* 6 Perimeter Stools */}
                {[0, 1, 2, 3, 4, 5].map((i) => {
                    const a = (i / 6) * Math.PI * 2;
                    return (
                        <mesh key={i} position={[Math.cos(a) * 0.96, 0.24, Math.sin(a) * 0.96]}>
                            <cylinderGeometry args={[0.16, 0.16, 0.44, 20]} />
                            <meshStandardMaterial color={isDark ? '#0F172A' : '#334155'} roughness={0.5} />
                        </mesh>
                    );
                })}
            </group>
        </group>
    );
}

/* ── Exported Interactive 3D Coding Lab Component with Floating HUD & AI Drawer ── */
export default function LabRoom3DStage({ isDark }: { isDark: boolean }) {
    const [page, setPage] = useState(1);
    const [room, setRoom] = useState<Room | null>(null);
    const [error, setError] = useState(false);
    const [selected, setSelected] = useState('');
    useEffect(() => {
        const controller = new AbortController();
        let timer: number;
        setRoom(null);
        const refresh = async () => {
            try {
                const result = await fetch('/lab-room?page=' + page, {
                    signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store',
                });
                if (!result.ok) throw new Error();
                const response: Room = await result.json();
                if (controller.signal.aborted) return;
                if (page > response.pages) setPage(response.pages);
                else setRoom(response);
                setError(false);
            } catch {
                if (!controller.signal.aborted) { setRoom(null); setError(true); }
            } finally {
                if (!controller.signal.aborted) timer = window.setTimeout(refresh, 15000);
            }
        };
        refresh();
        return () => { controller.abort(); window.clearTimeout(timer); };
    }, [page]);

    if (!room) return <p role="status" className="p-8">{error ? 'Lab readings unavailable. Retrying…' : 'Checking workspaces…'}</p>;
    const seats = room.seats.map<LabSeatTelemetry>((seat, i) => ({
        ...seat, seatLabel: 'Seat ' + ((page - 1) * 6 + i + 1),
        position: [-2.4 + (i % 3) * 1.6, 0, i < 3 ? 0.35 : 1.95], shirtColor: palette[i],
    }));
    const active = seats.find(s => s.id === selected) ?? seats[0];
    return <section className="space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
            <p>Checked {new Date(room.observed).toLocaleTimeString()} · {room.offline} unavailable</p>
            {room.pages > 1 && <div className="flex items-center gap-3">
                <button className="vl-btn-secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
                {page} / {room.pages}
                <button className="vl-btn-secondary" disabled={page >= room.pages} onClick={() => setPage(page + 1)}>Next</button>
            </div>}
        </div>
        {active ? <>
            <div className="flex flex-wrap gap-2" aria-label="Workspaces">
                {seats.map(seat => <button key={seat.id} className={active.id === seat.id ? 'vl-btn-primary' : 'vl-btn-secondary'}
                    aria-pressed={active.id === seat.id} onClick={() => setSelected(seat.id)}>{seat.seatLabel} · {seat.studentName}</button>)}
            </div>
            <RoomStage key={active.id} isDark={isDark} seats={seats} selectedSeat={active} setSelectedSeat={seat => setSelected(seat.id)} />
        </> : <p className="rounded-xl bg-vl-surface p-8">{room.offline ? 'No editors could be reached on this page.' : 'No running student workspaces.'}</p>}
    </section>;
}

function RoomStage({ isDark, seats, selectedSeat, setSelectedSeat }: {
    isDark: boolean; seats: LabSeatTelemetry[]; selectedSeat: LabSeatTelemetry;
    setSelectedSeat: (seat: LabSeatTelemetry) => void;
}) {
    const [aiOpen, setAiOpen] = useState(false);
    const [aiInput, setAiInput] = useState('');
    const [busy, setBusy] = useState(false);
    const [aiMessages, setAiMessages] = useState<Array<{ from: 'ai' | 'user'; text: string }>>([]);
    const handleAskAi = async (e: React.FormEvent) => {
        e.preventDefault();
        const question = aiInput.trim();
        if (busy || !question || !selectedSeat.assistantEnabled) return;
        setAiInput('');
        setBusy(true);
        setAiMessages(prev => [...prev, { from: 'user', text: question }]);
        const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
        try {
            const result = await fetch('/lab-room/' + encodeURIComponent(selectedSeat.workspaceSlug) + '/ask', {
                method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
                body: JSON.stringify({ question }),
            });
            const data = await result.json();
            if (!result.ok) throw new Error();
            setAiMessages(prev => [...prev, { from: 'ai', text: data.reply }]);
        } catch {
            setAiMessages(prev => [...prev, { from: 'ai', text: 'Could not get an answer. Check the lab connection and retry.' }]);
            setAiInput(question);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div
            className={cn(
                'relative w-full overflow-hidden rounded-xl ring-1 ring-vl-border/15 shadow-[0_32px_90px_-28px_rgba(0,0,0,0.65)]',
                isDark ? 'bg-[#070C16]' : 'bg-[#EEF3F9]',
                'h-[580px] sm:h-[640px]'
            )}
        >
            {/* Interactive 3D Isometric Classroom Canvas */}
            <Canvas
                dpr={[1, 1.75]}
                camera={{ position: [0.4, 4.9, 7.6], fov: 34, near: 0.1, far: 45 }}
                gl={{ antialias: true, powerPreference: 'high-performance' }}
            >
                <color attach="background" args={[isDark ? '#070C16' : '#EEF3F9']} />
                <ambientLight intensity={isDark ? 0.55 : 0.9} />
                <directionalLight position={[6, 9, 6]} intensity={isDark ? 1.65 : 1.9} color="#FFFFFF" />
                <directionalLight position={[-5, 6, 4]} intensity={0.75} color="#38BDF8" />

                <Environment resolution={128} frames={1}>
                    <Lightformer form="rect" intensity={2.4} position={[0, 6, 2]} scale={[10, 4, 1]} color="#FFFFFF" />
                    <Lightformer form="ring" intensity={1.8} position={[5, 3, 3]} scale={4} color="#38BDF8" />
                </Environment>

                <IsometricLabScene
                    seats={seats}
                    selectedSeat={selectedSeat}
                    isDark={isDark}
                    onSelectSeat={(s) => setSelectedSeat(s)}
                />

                <ContactShadows
                    position={[0.25, -0.84, 0.7]}
                    opacity={isDark ? 0.55 : 0.28}
                    scale={12}
                    blur={2.4}
                    far={3}
                />

                <OrbitControls
                    enablePan={false}
                    enableZoom={false}
                    minPolarAngle={Math.PI / 5}
                    maxPolarAngle={Math.PI / 2.4}
                    minAzimuthAngle={-Math.PI / 6}
                    maxAzimuthAngle={Math.PI / 6}
                />
            </Canvas>

            {/* Top Floating Pill HUD Bar (Like Video 3!) */}
            <div className="pointer-events-none absolute inset-x-4 top-4 z-20 flex flex-wrap items-center justify-between gap-3 sm:inset-x-6 sm:top-5">
                <div className="pointer-events-auto flex flex-wrap items-center gap-2 rounded-full bg-white/90 px-3.5 py-1.5 text-xs shadow-lg backdrop-blur-xl ring-1 ring-slate-900/10 dark:bg-[#0B1324]/90 dark:ring-white/15">
                    <span className="inline-flex h-2 w-2 rounded-full bg-teal-400 animate-pulse" />
                    <span className="font-display font-semibold text-slate-900 dark:text-white">
                        Lab workspaces
                    </span>
                    <span className="hidden sm:inline font-mono text-[11px] text-slate-500 dark:text-slate-400">
                        · Click any workstation seat to inspect
                    </span>
                </div>

                <div className="pointer-events-auto flex items-center gap-2">
                    <button
                        type="button"
                        onClick={() => setAiOpen((v) => !v)}
                        className="inline-flex items-center gap-2 rounded-full bg-gradient-to-b from-sky-500 to-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-lg hover:from-sky-400 hover:to-blue-500 transition-all"
                    >
                        <Sparkles className="h-3.5 w-3.5" />
                        Lab assistant
                    </button>
                </div>
            </div>

            {/* Bottom-Left Floating Frosted Glass Seat Inspector Card (Like Video 3!) */}
            <AnimatePresence mode="wait">
                <motion.div
                    key={selectedSeat.id}
                    initial={{ opacity: 0, y: 12, scale: 0.97 }}
                    animate={{ opacity: 1, y: 0, scale: 1 }}
                    exit={{ opacity: 0, y: 8, scale: 0.97 }}
                    transition={{ duration: 0.2, ease: [0.16, 1, 0.3, 1] }}
                    className="absolute bottom-4 left-4 z-20 w-[calc(100%-2rem)] max-w-[310px] rounded-2xl bg-white/90 p-5 text-slate-900 shadow-2xl backdrop-blur-2xl ring-1 ring-slate-900/10 dark:bg-[#0B1324]/90 dark:text-slate-100 dark:ring-white/15 sm:bottom-6 sm:left-6"
                >
                    <div className="flex items-start justify-between gap-2">
                        <div>
                            <p className="font-mono text-[10px] text-sky-600 dark:text-sky-400">
                                {selectedSeat.seatLabel} · {selectedSeat.workspaceSlug}
                            </p>
                            <h4 className="mt-0.5 font-display text-base font-semibold">
                                {selectedSeat.studentName}
                            </h4>
                            <p className="text-xs opacity-70">{selectedSeat.course}</p>
                        </div>
                        <span
                            className={cn(
                                'shrink-0 whitespace-nowrap rounded-full px-2.5 py-1 font-mono text-[10px] font-semibold',
                                selectedSeat.status === 'reviewing_patch' && 'bg-amber-500/15 text-amber-600 dark:text-amber-300',
                                selectedSeat.status === 'exam_locked' && 'bg-teal-500/15 text-teal-700 dark:text-teal-300',
                                selectedSeat.status === 'running' && 'bg-sky-500/15 text-sky-700 dark:text-sky-300'
                            )}
                        >
                            {selectedSeat.status === 'reviewing_patch'
                                ? 'AI Patch'
                                : selectedSeat.status === 'exam_locked'
                                ? 'Exam Lock'
                                : 'Running'}
                        </span>
                    </div>

                    <div className="mt-4 grid grid-cols-3 gap-2 rounded-xl bg-slate-900/[0.05] p-3 font-mono text-[11px] dark:bg-white/[0.05]">
                        <div>
                            <p className="text-[9px] opacity-60">CPU</p>
                            <p className="mt-0.5 font-semibold tabular-nums">{selectedSeat.cpu}</p>
                        </div>
                        <div>
                            <p className="text-[9px] opacity-60">RAM</p>
                            <p className="mt-0.5 font-semibold tabular-nums">{selectedSeat.memory}</p>
                        </div>
                        <div>
                            <p className="text-[9px] opacity-60">PATCHES</p>
                            <p className="mt-0.5 font-semibold text-teal-600 dark:text-teal-300 tabular-nums">
                                {selectedSeat.pending}
                            </p>
                        </div>
                    </div>

                    <div className="mt-3.5 flex items-center justify-between text-[11px]">
                        <span className="inline-flex items-center gap-1.5 opacity-75">
                            <Terminal className="h-3.5 w-3.5 text-sky-500" />
                            {selectedSeat.language}
                        </span>
                        <a href={'/workspace/' + selectedSeat.workspaceSlug} className="inline-flex items-center gap-1 font-medium text-sky-600 dark:text-sky-400">
                            View workspace <ArrowUpRight className="h-3 w-3" />
                        </a>
                    </div>
                </motion.div>
            </AnimatePresence>

            {/* Slide-Over AI Lab Assistant Glass Panel (Like Video 3!) */}
            <AnimatePresence>
                {aiOpen && (
                    <motion.div
                        initial={{ opacity: 0, x: 24 }}
                        animate={{ opacity: 1, x: 0 }}
                        exit={{ opacity: 0, x: 24 }}
                        transition={{ duration: 0.22, ease: [0.16, 1, 0.3, 1] }}
                        className="absolute right-4 bottom-4 top-16 z-30 flex w-[calc(100%-2rem)] max-w-[330px] flex-col overflow-hidden rounded-2xl bg-white/95 text-slate-900 shadow-2xl backdrop-blur-2xl ring-1 ring-slate-900/10 dark:bg-[#09101E]/95 dark:text-slate-100 dark:ring-white/15 sm:right-6 sm:bottom-6"
                    >
                        <div className="flex items-center justify-between border-b border-slate-900/10 px-5 py-3.5 dark:border-white/10">
                            <div className="flex items-center gap-2">
                                <span className="flex h-7 w-7 items-center justify-center rounded-full bg-sky-500/15 text-sky-500">
                                    <Bot className="h-4 w-4" />
                                </span>
                                <div>
                                    <p className="font-display text-xs font-semibold">Lab assistant</p>
                                    <p className="font-mono text-[10px] opacity-60">{selectedSeat.seatLabel} · Current readings</p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setAiOpen(false)}
                                aria-label="Close lab assistant"
                                className="rounded-full p-1.5 opacity-60 hover:bg-slate-900/10 hover:opacity-100 dark:hover:bg-white/10"
                            >
                                <X className="h-3.5 w-3.5" />
                            </button>
                        </div>

                        <div className="flex-1 space-y-3 overflow-y-auto p-4 text-xs leading-relaxed">
                            {!selectedSeat.assistantEnabled && <p>The assistant is disabled for this workspace or no provider is configured.</p>}
                            {aiMessages.map((msg, i) => (
                                <div
                                    key={i}
                                    className={cn(
                                        'rounded-xl px-4 py-3',
                                        msg.from === 'user'
                                            ? 'ml-6 bg-sky-500 text-white'
                                            : 'mr-4 bg-slate-900/[0.06] dark:bg-white/[0.07]'
                                    )}
                                >
                                    {msg.text}
                                </div>
                            ))}
                        </div>

                        <form
                            onSubmit={handleAskAi}
                            className="flex items-center gap-2 border-t border-slate-900/10 p-3 dark:border-white/10"
                        >
                            <input
                                type="text"
                                disabled={busy || !selectedSeat.assistantEnabled}
                                maxLength={1000}
                                value={aiInput}
                                onChange={(e) => setAiInput(e.target.value)}
                                placeholder={`Ask about ${selectedSeat.seatLabel}...`}
                                className="flex-1 rounded-full bg-slate-900/[0.06] px-4 py-2 text-xs focus:outline-none focus:ring-2 focus:ring-sky-400 dark:bg-white/[0.08]"
                            />
                            <button
                                type="submit"
                                disabled={busy || !selectedSeat.assistantEnabled}
                                aria-label={busy ? 'Waiting for assistant' : 'Send query'}
                                className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-sky-500 text-white hover:bg-sky-400 transition-colors"
                            >
                                <Send className="h-3.5 w-3.5" />
                            </button>
                        </form>
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}
