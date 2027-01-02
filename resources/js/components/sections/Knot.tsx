import { useEffect, useRef } from 'react';
import { useTheme } from '@/components/ThemeProvider';

type Point = [number, number, number];
const tau = 2 * Math.PI;
const { sin, cos, hypot } = Math;
function curve(t: number): Point {
    return [sin(t) + 2 * sin(2 * t), cos(t) - 2 * cos(2 * t), -sin(3 * t)];
}

// Draw the cross sections of a trefoil in depth order. The opaque interior
// hides the far side of each turn. There is no WebGL or idle render loop.
function trefoil(canvas: HTMLCanvasElement, dark: boolean, angle: number) {
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    const width = canvas.clientWidth;
    const scale = Math.min(2, window.devicePixelRatio || 1);
    canvas.width = width * scale;
    canvas.height = canvas.clientHeight * scale;
    const radius = canvas.width / 7.72;
    ctx.setTransform(radius, 0, 0, radius, canvas.width / 2, canvas.height / 2);
    const project = ([x, y, z]: Point): Point => {
        const a = -0.34;
        const b = 0.27;
        const p = x * cos(a) - z * sin(a), q = x * sin(a) + z * cos(a);
        const h = y * cos(b) - q * sin(b);
        return [p * cos(angle) - h * sin(angle), h * cos(angle) + p * sin(angle), y * sin(b) + q * cos(b)];
    };
    const rings = Array.from({length: 372}, (_, i) => {
        const t = i * tau / 372;
        const center = project(curve(t));
        const a = project(curve(t - .001)), b = project(curve(t + .001));
        const dx = b[0] - a[0], dy = b[1] - a[1], dz = b[2] - a[2];
        const tilt = Math.abs(dz / hypot(dx, dy, dz));
        const size = .73 + .065 * cos(3 * t + 1);
        return { center, tilt, size, rotate: Math.atan2(dy, dx) };
    }).sort((a,b) => a.center[2] - b.center[2]);
    const middle = (Math.max(...rings.map(r => r.center[1])) + Math.min(...rings.map(r => r.center[1]))) / 2;
    const left = (Math.max(...rings.map(r => r.center[0])) + Math.min(...rings.map(r => r.center[0]))) / 2;
    ctx.translate(-left, -middle);
    for (const {center: [x,y,z], size, rotate, tilt} of rings) {
        const lit = Math.min(1, Math.max(.12, (z + 2.6) / 4.25));
        const glow = ctx.createLinearGradient(x - size * .8, y - size, x + size * .7, y + size);
        glow.addColorStop(0, 'rgb(255 201 134)');
        glow.addColorStop(.33, 'rgb(255 121 36)');
        glow.addColorStop(.68, 'rgb(255 80 8)');
        glow.addColorStop(1, 'rgb(181 48 5)');
        ctx.beginPath();
        ctx.ellipse(x, y, size * tilt, size, rotate, 0, tau);
        ctx.fillStyle = dark ? '#180e09' : '#fff2e9';
        ctx.fill();
        ctx.globalAlpha = lit;
        ctx.strokeStyle = glow;
        ctx.lineWidth = dark ? .018 : .021;
        ctx.stroke();
        ctx.globalAlpha = 1;
    }
}

export function Knot() {
    const ref = useRef<HTMLCanvasElement>(null);
    const { isDark } = useTheme();
    const angle = useRef(-.55);
    useEffect(() => {
        const canvas = ref.current!;
        const resize = new ResizeObserver(() => trefoil(canvas, isDark, angle.current));
        resize.observe(canvas);
        return () => resize.disconnect();
    }, [isDark]);

    return <canvas className="vl-knot" ref={ref} role="img" aria-label="An orange trefoil drawn from a parametric curve"
        onPointerDown={e => e.currentTarget.setPointerCapture(e.pointerId)}
        onPointerMove={e => {
            if (!e.currentTarget.hasPointerCapture(e.pointerId)) return;
            angle.current += e.movementX * .008;
            trefoil(e.currentTarget, isDark, angle.current);
        }}/>;
}
