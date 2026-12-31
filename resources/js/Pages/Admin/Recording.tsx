import { useForm } from '@inertiajs/react';
import { PortalLayout } from '@/layouts/PortalLayout';

export default function Recording({ recording }: { recording: { id: number; room_slug: string; status: string } }) {
    const form = useForm({ status: '' });
    const decide = (status: string) => {
        form.transform(() => ({ status }));
        form.post('/admin/recordings/' + recording.id);
    };
    return <PortalLayout title="Recording review" pageTitle="Recording review" adminMode>
        <section className="mx-auto max-w-4xl space-y-5 rounded-2xl border border-vl-border/20 bg-vl-surface p-6">
            <h2 className="text-xl font-semibold">Workspace recording #{recording.id}</h2>
            <p className="break-all text-sm text-vl-ink-secondary">Room {recording.room_slug} · {recording.status.replaceAll('_', ' ')}</p>
            {['approved', 'pending_approval'].includes(recording.status) &&
                <video className="aspect-video w-full rounded-lg bg-black" controls preload="metadata" src={'/recordings/' + recording.id + '/playback'} />}
            {recording.status === 'pending_approval' && <div className="flex gap-4">
                <button disabled={form.processing} className="rounded-lg bg-teal-700 px-4 py-2 text-white" onClick={() => decide('approved')}>Approve for workspace</button>
                <button disabled={form.processing} className="rounded-lg border border-rose-500 px-4 py-2 text-rose-500" onClick={() => decide('rejected')}>Reject</button>
            </div>}
        </section>
    </PortalLayout>;
}
