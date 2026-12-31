import { csrfHeaders } from '@/lib/csrf';
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';

interface Item {
    id: string;
    data: { recording_id?: number; action?: string; message?: string; submission_id?: number; assignment?: string; grade?: number; max_points?: number };
}
interface Inbox { items: Item[]; count: number; publicKey: string | null }

async function send(url: string, body = {}, method = 'POST') {
    const response = await fetch(url, {
        method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...csrfHeaders() },
        body: JSON.stringify(body),
    });
    if (!response.ok) throw new Error('Unable to save notification settings.');
}

export function useInbox(userId: number) {
    const [inbox, setInbox] = useState<Inbox>({ items: [], count: 0, publicKey: null });
    const [stale, setStale] = useState(false);
    const [reload, setReload] = useState(0);
    useEffect(() => {
        const controller = new AbortController();
        const refresh = async () => {
            if (document.hidden) return;
            try {
                const response = await fetch('/inbox', { headers: { Accept: 'application/json' }, signal: controller.signal });
                if (!response.ok) throw new Error();
                setInbox(await response.json());
                setStale(false);
            } catch { if (!controller.signal.aborted) setStale(true); }
        };
        refresh();
        const timer = window.setInterval(refresh, 20000);
        window.addEventListener('online', refresh);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            controller.abort();
            window.clearInterval(timer);
            window.removeEventListener('online', refresh);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [userId, reload]);
    return { ...inbox, stale, refresh: () => setReload(x => x + 1) };
}

export function InboxList({ inbox }: { inbox: ReturnType<typeof useInbox> }) {
    const [enabled, setEnabled] = useState(false);
    const [error, setError] = useState('');
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    useEffect(() => {
        if (supported) navigator.serviceWorker.getRegistration().then(reg => reg?.pushManager.getSubscription())
            .then(sub => setEnabled(Boolean(sub))).catch(() => setError('Could not check push settings.'));
    }, [supported]);

    async function toggle() {
        setError('');
        try {
            const registration = await navigator.serviceWorker.getRegistration();
            if (!registration || !inbox.publicKey) throw new Error();
            if (enabled) {
                const sub = await registration.pushManager.getSubscription();
                if (sub) {
                    await send('/push-subscriptions', { endpoint: sub.endpoint }, 'DELETE');
                    await sub.unsubscribe();
                }
                setEnabled(false);
            } else {
                if (await Notification.requestPermission() !== 'granted') throw new Error();
                const sub = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: inbox.publicKey });
                await send('/push-subscriptions', { ...sub.toJSON(), contentEncoding: PushManager.supportedContentEncodings?.[0] ?? 'aes128gcm' });
                setEnabled(true);
            }
        } catch { setError('Check notification permissions and retry.'); }
    }

    return <>
        {supported && inbox.publicKey && <button type="button" onClick={toggle} className="px-4 py-3 text-xs text-sky-500">
            {enabled ? 'Disable browser notifications' : 'Enable browser notifications'}
        </button>}
        {(error || inbox.stale) && <p role="status" className="px-4 py-2 text-xs">{error || 'Updates temporarily unavailable.'}</p>}
        {inbox.items.map(({ id, data }) => <button key={id} className="block w-full px-4 py-3 text-left text-sm" onClick={async () => {
            try {
                await send('/inbox/' + id + '/read');
                inbox.refresh();
                if (data.recording_id && data.action === 'recording_pending_approval') router.visit('/admin/recordings/' + data.recording_id);
                if (data.recording_id && data.action === 'recording_approved') window.location.assign('/recordings/' + data.recording_id + '/playback');
                if (data.submission_id) router.visit('/submissions/' + data.submission_id);
            } catch { setError('Could not mark this item as read.'); }
        }}>
            {data.message || [data.assignment, data.grade + ' / ' + data.max_points].join(' · ')}
        </button>)}
    </>;
}
