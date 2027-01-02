import { Link } from '@inertiajs/react';
import { PublicLayout } from '@/layouts/PublicLayout';
import { ArrowRight } from 'lucide-react';

const chapters = [
    ['quickstart', 'Start your first lab', 'Open the portal with your campus account. If you have a course code, select Join course and enter it. Otherwise, check your dashboard for an invitation.', 'Choose Workspaces, then New workspace. Give the project a name and select the environment your instructor recommends. The first start can take a moment.', 'In the editor, open Nix. Check the command under Project task, then select Run starter. Only trust projects you know. Output appears in the terminal.'],
    ['saving', 'Save and submit', 'Save with Ctrl+S on Windows or Linux, or ⌘S on a Mac. Open Cloud to check the files saved in your workspace. You can search by name or folder.', 'Open your assignment and check the instructions, points and deadline. Complete the submission step and check the resulting status. Saving in the editor alone does not submit an assignment.'],
    ['ai-governance', 'Use Vision AI', 'If available in your workspace, open Vision AI. Choose Ask for an explanation, Plan for a sequence of steps or Agent for a proposed change.', 'Use Attach selection or Attach file to include code. Review the prompt for passwords and personal information before sending. You can clear your draft at any time.', 'Review the proposed edits before applying them. If an edit is incorrect, reject it. Some courses and exams restrict AI.'],
    ['extensions', 'Manage extensions', 'Administrators can manage approved editor extensions under Extensions. Verify the publisher and review the requested permissions before distributing a package.', 'Students should ask the course instructor if a required extension is missing. Include the course, workspace name and extension identifier.'],
    ['forensics', 'During an exam', 'Follow the rules shown in your assignment. Your instructor can restrict collaboration and AI tools. If access changes during a session, save your work and contact your instructor.'],
    ['access', 'Troubleshoot access', 'If the editor displays an access error, sign in again and open the workspace from the dashboard. A saved editor URL can point to an earlier session.', 'If the problem continues, tell your instructor the workspace name, the time and the error shown. Never share session cookies or access links.'],
];
export default function Docs() {
    return <PublicLayout title="Documentation">
        <div className="lab-wrap lab-page">
            <p className="lab-eyebrow">Documentation</p><h1>Working in VisionLab</h1>
            <div className="lab-manual">
                <nav aria-label="On this page">{chapters.map(([id,title]) => <a href={'#'+id} key={id}>{title}</a>)}</nav>
                <article>{chapters.map(([id,title,...steps]) => <section key={id} id={id}>
                    <h2>{title}</h2>{steps.map(step => <p key={step}>{step}</p>)}
                </section>)}
                <Link className="lab-more" href="/dashboard">Open your dashboard <ArrowRight/></Link></article>
            </div>
        </div>
    </PublicLayout>;
}
