import type { ReactNode } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import { BrandLogo, FlashToast, ThemeToggle } from '@/components/ui/Primitives';
import type { SharedProps } from '@/types';

export function AuthLayout({title, children}: {title: string; children: ReactNode}) {
    const {props} = usePage<SharedProps>();
    return <main className="signin">
        <Head title={title}/>
        <FlashToast flash={props.flash}/>
        <header><Link href="/" aria-label="VisionLab home"><BrandLogo/></Link>
            <Link href="/docs">Help</Link><ThemeToggle/></header>
        <div className="signin-photo" aria-hidden="true"/>
        <section>{children}</section>
    </main>;
}
