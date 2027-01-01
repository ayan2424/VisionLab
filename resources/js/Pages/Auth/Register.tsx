import { Link, useForm } from '@inertiajs/react';
import { AuthLayout } from '@/layouts/AuthLayout';

export default function Register({ invitation }: { invitation?: { email: string; course: string; url: string } }) {
    const form = useForm({ name: '', email: invitation?.email ?? '', password: '', password_confirmation: '' });
    return (
        <AuthLayout title="Create student account">
            <form className="space-y-5" onSubmit={e => { e.preventDefault(); form.post(invitation?.url ?? '/register'); }}>
                {invitation && <p className="text-sm text-vl-ink-secondary">You’re invited to {invitation.course}. Creating your account will join this course.</p>}
                <h1 className="font-display text-3xl font-semibold">Create student account</h1>
                {(['name', 'email', 'password', 'password_confirmation'] as const).map(field => (
                    <label className="block space-y-2" key={field}>
                        <span className="text-sm capitalize">{field.replace('_', ' ')}</span>
                        <input readOnly={field === 'email' && !!invitation} required className="vl-input w-full" type={field.startsWith('password') ? 'password' : field === 'email' ? 'email' : 'text'}
                            autoComplete={field.startsWith('password') ? 'new-password' : field} value={form.data[field]}
                            onChange={e => form.setData(field, e.target.value)} />
                        {form.errors[field] && <span role="alert" className="text-sm text-rose-500">{form.errors[field]}</span>}
                    </label>
                ))}
                <button disabled={form.processing} className="vl-btn-primary w-full">{invitation ? 'Create account and join' : 'Create account'}</button>
                <Link href="/login" className="block text-center text-sm text-sky-500">Back to sign in</Link>
            </form>
        </AuthLayout>
    );
}
