import { Link } from '@inertiajs/react';

export interface PageLink { url: string | null; label: string; active: boolean }

export function Pagination({ links }: { links?: PageLink[] }) {
    if (!links || links.length <= 3) return null;
    return (
        <nav aria-label="Pages" className="flex flex-wrap justify-center gap-2">
            {links.map(({ url, label, active }, index) => {
                const text = index === 0 ? 'Previous' : index === links.length - 1 ? 'Next' : label;
                return url ? (
                    <Link key={index} href={url} aria-current={active ? 'page' : undefined}
                        className={active ? 'vl-btn-primary' : 'vl-btn-secondary'}>{text}</Link>
                ) : <span key={index} className="p-2 text-sm text-vl-ink-muted">{text}</span>;
            })}
        </nav>
    );
}
