import { Pagination, type PageLink } from '@/components/Pagination';
import { PortalLayout } from '@/layouts/PortalLayout';
import { SpotlightSurface } from '@/components/ui/Primitives';

type Inquiry = { receipt: string; name: string; email: string; institution: string; role?: string;
    message: string; cohort_size?: string; created_at: string; sent_at?: string };

export default function Inquiries({ inquiries }: { inquiries: { data: Inquiry[]; links: PageLink[] } }) {
    return <PortalLayout title="Pilot inquiries" pageTitle="Pilot inquiries" adminMode>
        <div className="space-y-4">
            {!inquiries.data.length && <p>No requests yet.</p>}
            {inquiries.data.map(item => <SpotlightSurface key={item.receipt} className="space-y-3 p-6">
                <h2 className="text-lg font-semibold">{item.institution} · {item.name}</h2>
                <p className="text-sm">{item.email} · {item.role} · {item.cohort_size}</p>
                <p className="whitespace-pre-wrap break-words">{item.message}</p>
                <p className="break-all text-xs text-vl-ink-muted">{item.receipt} · {item.created_at} · {item.sent_at ? 'Sent to mail service' : 'Awaiting manual follow-up'}</p>
            </SpotlightSurface>)}
            <Pagination links={inquiries.links} />
        </div>
    </PortalLayout>;
}
