import { useEffect, useRef, useState } from 'react';
import { MessageCircle } from 'lucide-react';
import { csrfHeaders } from '@/lib/csrf';

interface Message { id: number; user_name: string; message: string }

export function WorkspaceChat({ slug }: { slug: string }) {
    const [open, setOpen] = useState(false);
    const [messages, setMessages] = useState<Message[]>([]);
    const [draft, setDraft] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(false);
    const [online, setOnline] = useState<boolean | null>(null);
    const [refresh, setRefresh] = useState(0);
    const feed = useRef<HTMLDivElement>(null);
    const last = useRef<number | null>(null);
    const url = '/workspace/' + encodeURIComponent(slug) + '/chat';

    useEffect(() => {
        if (!open) return;
        const controller = new AbortController();
        let timer: number;
        const read = async () => {
            try {
                const response = await fetch(url + (last.current ? '?after=' + last.current : ''), {
                    headers: { Accept: 'application/json' }, signal: controller.signal,
                });
                if (!response.ok) throw new Error();
                const rows: Message[] = await response.json();
                if (controller.signal.aborted) return;
                if (rows.length) {
                    last.current = rows[rows.length - 1].id;
                    setMessages(current => current.concat(rows).slice(-200));
                }
                setOnline(true);
            } catch {
                if (!controller.signal.aborted) setOnline(false);
            } finally {
                if (!controller.signal.aborted) timer = window.setTimeout(read, 5000);
            }
        };
        read();
        return () => { controller.abort(); window.clearTimeout(timer); };
    }, [open, url, refresh]);

    useEffect(() => {
        if (feed.current) feed.current.scrollTop = feed.current.scrollHeight;
    }, [messages, open]);

    async function send(event: React.FormEvent) {
        event.preventDefault();
        if (!draft.trim() || sending) return;
        setSending(true);
        try {
            const response = await fetch(url, {
                method: 'POST', headers: { ...csrfHeaders(), 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ message: draft }),
            });
            if (response.status !== 201) throw new Error();
            setDraft('');
            setError(false);
            setRefresh(x => x + 1);
        } catch { setError(true); }
        finally { setSending(false); }
    }

    return <>
        <button aria-label="Workspace chat" aria-expanded={open} onClick={() => setOpen(x => !x)} className="p-1">
            <MessageCircle className="h-4 w-4" />
        </button>
        {open && <aside className="fixed bottom-4 left-4 z-50 w-[min(92vw,340px)] space-y-3 rounded-xl border border-vl-border/30 bg-vl-surface p-4 shadow-lg">
            <div className="flex justify-between text-sm font-semibold">Workspace chat<button onClick={() => setOpen(false)}>Close</button></div>
            <div ref={feed} className="h-[min(42vh,320px)] space-y-3 overflow-y-auto" aria-live="polite">
                {online && !messages.length && <p>No messages yet.</p>}
                {messages.map(row => <p className="whitespace-pre-wrap break-words" key={row.id}>
                    <strong className="block text-sky-500">{row.user_name}</strong>{row.message}
                </p>)}
            </div>
            {online === false && <p role="status">Chat unavailable. Retrying…</p>}
            {error && <p role="alert">Message not confirmed. Check the chat before retrying.</p>}
            <form className="flex gap-2" onSubmit={send}>
                <input aria-label="Message" className="vl-input min-w-0 flex-1" placeholder="Message" maxLength={1500}
                    value={draft} onChange={event => setDraft(event.target.value)} disabled={sending} />
                <button className="text-sky-500" disabled={sending || !draft.trim()}>Send</button>
            </form>
        </aside>}
    </>;
}
