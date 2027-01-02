import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { PublicLayout } from '@/layouts/PublicLayout';

const platform = [
    ['Start a project', 'Choose Python, JavaScript, TypeScript, PHP, Go or SQLite. Each managed starter includes a sample file and a command to run in the terminal.'],
    ['Work together', 'Discuss a problem in workspace chat. Where your institution has set up video, start a call from the editor.'],
    ['Review an edit', 'When Vision AI is available, attach your selection or a file, then ask for help. Read the proposed changes and decide which ones to apply.'],
    ['Hand in coursework', 'Open the assignment to check the due date and submission requirements. Saving a file keeps your draft. Submitting hands it in for grading.'],
    ['Give feedback', 'Use the submission queue to find work awaiting review. Record grades and feedback so students can see how they did.'],
    ['Manage a department', 'Invite people, assign roles, choose workspace limits and review recent administrative activity.'],
];

export default function Features() {
    return <PublicLayout title="Platform">
        <div className="lab-wrap lab-page">
            <p className="lab-eyebrow">Platform</p>
            <div className="lab-split">
                <h1>From the first lab to the final grade.</h1>
                <div><p className="lab-lead">The editor and your course share a workspace. Students can run code, ask for help and return to their assignments without setting up a local toolchain.</p>
                    <Link href="/docs" className="lab-more">Read the student guide <ArrowRight/></Link></div>
            </div>
            <div className="platform-list">
                {platform.map(([title,copy],i) => <section key={title}>
                    <span>0{i+1}</span><h2>{title}</h2><p>{copy}</p>
                </section>)}
            </div>
        </div>
    </PublicLayout>;
}
