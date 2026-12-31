import { Link } from '@inertiajs/react';
import { PortalLayout } from '@/layouts/PortalLayout';
import { SpotlightSurface } from '@/components/ui/Primitives';

interface Props { title: string; basePath: string; record: Record<string, string | boolean | number | null> }

export default function RecordDetails({ title, basePath, record }: Props) {
    return (
        <PortalLayout title={title} pageTitle={title + ' details'} adminMode>
            <SpotlightSurface className="mx-auto max-w-3xl space-y-6 p-6">
                <h2 className="text-xl font-semibold">{title} #{record.id}</h2>
                <dl className="grid gap-4 sm:grid-cols-2">
                    {Object.entries(record).map(([key, value]) => (
                        <div key={key}>
                            <dt className="text-sm capitalize text-vl-ink-muted">{key.replace(/_/g, ' ')}</dt>
                            <dd className="break-words">{typeof value === 'boolean' ? (value ? 'Yes' : 'No') : value ?? '—'}</dd>
                        </div>
                    ))}
                </dl>
                <div className="flex gap-3">
                    <Link className="vl-btn-secondary" href={basePath}>Back to list</Link>
                    <Link className="vl-btn-primary" href={basePath + '/' + record.id + '/edit'}>Edit</Link>
                </div>
            </SpotlightSurface>
        </PortalLayout>
    );
}
