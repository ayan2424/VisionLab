import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import { PublicLayout } from '@/layouts/PublicLayout';

export default function About() {
    return <PublicLayout title="About VisionLab">
        <article className="lab-wrap lab-page">
            <p className="lab-eyebrow">About VisionLab</p>
            <div className="lab-split">
                <h1>More class time for programming.</h1>
                <p className="lab-lead">A student with a borrowed laptop should be able to run the same project as a classmate in the computer lab. That’s the problem VisionLab was built to solve.</p>
            </div>
            <img className="campus-image" src="/images/redesign/cs-research-lab.jpg" width="1600" height="900" alt="Students reviewing code together at a workstation"/>
            <section className="lab-section lab-split">
                <h2>Built around the course.</h2>
                <div>
                    <p className="lab-lead">Instructors choose the work and set deadlines. Students write, run and submit their code in a browser. The course keeps submissions, grades and feedback together.</p>
                    <p className="lab-lead mt-6">Departments manage who has access, which tools are available and how much computing capacity a workspace can use.</p>
                    <Link href="/contact" className="lab-more">Discuss a campus pilot <ArrowUpRight/></Link>
                </div>
            </section>
        </article>
    </PublicLayout>;
}
