import { useEffect, useState } from 'react';
import { csrfHeaders } from '@/lib/csrf';

type Call = { room_name: string; jitsi_domain: string; jwt: string; can_end: boolean };

export function WorkspaceCall({ slug }: { slug: string }) {
    const [call, setCall] = useState<Call | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const url = '/workspace/' + encodeURIComponent(slug) + '/video/';

    useEffect(() => {
        if (!call) return;
        const controller = new AbortController();
        const timer = setInterval(async () => {
            try {
                const response = await fetch(url + 'status', {
                    headers: { Accept: 'application/json' }, signal: controller.signal,
                });
                if (!response.ok) throw new Error();
                if ((await response.json()).room_name !== call.room_name) setCall(null);
            } catch {
                if (!controller.signal.aborted) {
                    setCall(null);
                    setError('Unable to verify room access. Rejoin to retry.');
                }
            }
        }, 10000);
        return () => { controller.abort(); clearInterval(timer); };
    }, [call, url]);

    async function changeRoom() {
        setBusy(true);
        setError('');
        try {
            const res = await fetch(url + (call ? 'end' : 'start'), {
                method: 'POST', headers: { ...csrfHeaders(), Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({ room_name: call?.room_name }),
            });
            if (!res.ok) throw new Error();
            const data = await res.json();
            setCall(data.active ? data : null);
        } catch { setError('Could not update the call. Check access and retry.'); }
        finally { setBusy(false); }
    }

    return <>
        {!call && <button disabled={busy} className="rounded bg-sky-600 px-3 py-1 text-white" onClick={changeRoom}>
            {busy ? 'Opening…' : 'Start or join call'}
        </button>}
        {call && <aside aria-label="Workspace video call" className="fixed right-3 top-12 z-50 w-[min(94vw,520px)] overflow-hidden rounded-xl border border-slate-700 bg-slate-950 shadow-xl">
            <div className="flex items-center justify-end gap-4 p-3 text-white">
                <button onClick={() => setCall(null)}>Leave</button>
                {call.can_end && <button className="text-rose-300" disabled={busy} onClick={changeRoom}>End workspace call</button>}
            </div>
            <iframe className="h-[min(68vh,480px)] w-full" title="Jitsi video call" allow="camera; microphone; fullscreen; display-capture"
                referrerPolicy="no-referrer" src={'https://' + call.jitsi_domain + '/' + call.room_name + '?jwt=' + encodeURIComponent(call.jwt)} />
        </aside>}
        {error && <button onClick={() => setError('')} role="alert" className="fixed bottom-5 right-5 z-50 rounded-lg bg-red-950 p-3 text-white">{error} ×</button>}
    </>;
}
