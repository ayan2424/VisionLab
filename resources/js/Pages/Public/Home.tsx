import { Link, usePage } from '@inertiajs/react';
import { ArrowDown, ArrowRight, ArrowUpRight, Plus } from 'lucide-react';
import { siGo, siJavascript, siPhp, siPython, siSqlite, siTypescript } from 'simple-icons';
import { PublicLayout } from '@/layouts/PublicLayout';
import { Knot } from '@/components/sections/Knot';
import type { SharedProps } from '@/types';

const answers = [
    ['How do I get an account?', 'Your institution creates your account. Use the email address your department registered. If you have a course code, sign in first, then choose Join course.'],
    ['Do I need to install anything?', 'Use a current desktop browser. Your editor, terminal and course tools run on the lab server. You need an internet connection while you work.'],
    ['What happens when I stop a workspace?', 'Save your files in the project folder first. They stay there when you restart the workspace. Running programs stop, so start them again from the terminal.'],
    ['Can I use AI in an assignment?', 'Your instructor decides which tools are available. Where enabled, Vision AI can explain code and propose edits. You review the changes before applying them.'],
];
const roles = [
    ['Students', 'Join your course, open the starter project and submit your work from the same workspace.'],
    ['Instructors', 'Set an assignment, follow submissions and return grades with feedback.'],
    ['Administrators', 'Manage accounts, set workspace limits and check which services are available.'],
];

export default function Home() {
    const user = usePage<SharedProps>().props.auth.user;
    return (
        <PublicLayout title="Browser coding labs for universities">
            <section className="lab-wrap lab-hero">
                <div className="lab-intro">
                    <p className="lab-eyebrow">For university classrooms</p>
                    <h1>Your coding lab,<br/>in the browser<span>.</span></h1>
                    <p className="lab-lead">Teach a course or start an assignment with a ready-to-run workspace. Everyone gets the same tools from the first class.</p>
                    <div className="lab-buttons">
                        <Link className="lab-link primary" href={user ? '/dashboard' : '/login'}>{user ? 'Open dashboard' : 'Sign in to VisionLab'} <ArrowUpRight/></Link>
                        <a href="#workspace" className="lab-link">See the workspace <ArrowDown/></a>
                    </div>
                </div>
                <div className="lab-art"><Knot/></div>
            </section>
            <div className="lab-stack">
                <div className="lab-wrap">
                    <span>Starter environments</span>
                    {[siPython, siJavascript, siTypescript, siPhp, siGo, siSqlite].map(icon => (
                        <div key={icon.title}><svg aria-hidden="true" viewBox="0 0 24 24"><path fill="currentColor" d={icon.path}/></svg>{icon.title}</div>
                    ))}
                </div>
            </div>
            <section id="workspace" className="lab-wrap lab-section">
                <div className="lab-split">
                    <div><p className="lab-eyebrow">Inside vision.dev</p><h2>From a blank file to a running program.</h2></div>
                    <div><p className="lab-lead">Pick a language and run the starter in the built-in terminal. Open your saved files next class and carry on where you left off.</p>
                    <Link className="lab-more" href="/docs">Read the quick start <ArrowRight/></Link></div>
                </div>
                <a className="lab-shot" href="/images/vision-workspace.png" target="_blank" rel="noopener" aria-label="Open full-size screenshot of the JavaScript lab">
                    <img loading="lazy" width="1440" height="940" alt="A JavaScript project running in the vision.dev terminal with its Nix environment open" src="/images/vision-workspace.png"/>
                </a>
            </section>
            <section className="lab-wrap lab-section lab-split">
                <div><p className="lab-eyebrow">Coursework</p><h2>One course, three perspectives.</h2></div>
                <div>{roles.map(([role, copy]) => <div className="lab-role" key={role}><h3>{role}</h3><p>{copy}</p></div>)}
                <Link className="lab-more" href="/features">Explore the platform <ArrowRight/></Link></div>
            </section>
            <section className="lab-wrap lab-section lab-split">
                <div><p className="lab-eyebrow">Getting started</p><h2>Common questions</h2></div>
                <div>{answers.map(([q,a]) => <details key={q}><summary>{q} <Plus size={18}/></summary><p>{a}</p></details>)}</div>
            </section>
        </PublicLayout>
    );
}
