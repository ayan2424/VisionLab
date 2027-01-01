import React from 'react';
import { useForm } from '@inertiajs/react';
import { KeyRound, Save, ShieldAlert, User } from 'lucide-react';
import { PortalLayout } from '@/layouts/PortalLayout';
import { SpotlightSurface } from '@/components/ui/Primitives';

interface ProfileEditProps {
    reminders: { enabled: boolean; email: boolean; push: boolean; streak: boolean; timezone: string; start: string; end: string };
    timezones: string[];
    mfa: { enabled: boolean; setup: string | null; backup: string | null };
    user: {
        id: number;
        name: string;
        email: string;
        role: string;
        student_id?: string | null;
    };
}

export default function ProfileEdit({ user, mfa, reminders, timezones }: ProfileEditProps) {
    const prefs = useForm(reminders);
    const security = useForm({ current_password: '', code: '' });
    const secure = (url: string) => security.post(url, {
        preserveScroll: true,
        onFinish: () => security.reset(),
    });
    const staff = ['admin', 'instructor'].includes(user.role);
    const profileForm = useForm({
        name: user.name,
        email: user.email,
    });

    const passwordForm = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const deleteForm = useForm({
        password: '',
    });

    return (
        <PortalLayout title="Account Settings" pageTitle="Profile & Security">
            <div className="mx-auto max-w-3xl space-y-6">
                <SpotlightSurface className="space-y-4 p-6">
                    <h2 className="font-display text-lg font-semibold">Account security</h2>
                    {staff && <p className="text-sm text-vl-ink-secondary">
                        {mfa.enabled ? 'Two-step verification is on. Use a new code each time you sign in.' : 'Add an authenticator app to protect your staff account.'}
                    </p>}
                    {mfa.setup && <div className="space-y-2 text-sm">
                        <p>Enter this setup key in your authenticator app, then confirm the six-digit code within 10 minutes.</p>
                        <code className="block break-all rounded-xl bg-vl-bg p-3">{mfa.setup}</code>
                    </div>}
                    {mfa.backup && <div role="status" className="space-y-2 text-sm">
                        <p>Save this single-use recovery code now. Using it to sign in resets your authenticator and revokes other sessions.</p>
                        <code className="block break-all rounded-xl bg-vl-bg p-3">{mfa.backup}</code>
                    </div>}
                    <label className="block text-sm">Current password for security changes
                        <input type="password" autoComplete="current-password" value={security.data.current_password}
                            onChange={e => security.setData('current_password', e.target.value)} className="vl-input mt-2 w-full" />
                    </label>
                    {(mfa.enabled || mfa.setup) && <label className="block text-sm">Authenticator code
                        <input autoComplete="one-time-code" value={security.data.code}
                            onChange={e => security.setData('code', e.target.value)} className="vl-input mt-2 w-full" />
                    </label>}
                    {Object.values(security.errors).map(error => <p role="alert" key={error} className="text-sm text-rose-500">{error}</p>)}
                    <div className="flex flex-wrap gap-3">
                        {staff && <button className="vl-btn-primary" disabled={security.processing}
                            onClick={() => secure('/profile/mfa/' + (mfa.enabled ? 'disable' : mfa.setup ? 'confirm' : 'start'))}>
                            {mfa.enabled ? 'Disable authenticator' : mfa.setup ? 'Confirm code' : 'Set up authenticator'}
                        </button>}
                        <button className="vl-btn-secondary" disabled={security.processing} onClick={() => secure('/profile/revoke')}>Sign out everywhere and revoke tokens</button>
                    </div>
                </SpotlightSurface>
                {user.role === 'student' && <SpotlightSurface className="space-y-4 p-6">
                    <h2 className="font-display text-lg font-semibold">Reminders</h2>
                    <p className="text-sm text-vl-ink-secondary">Get a reminder in the 24 hours before a deadline. Push notifications require browser permission.</p>
                    <form className="space-y-4" onSubmit={e => { e.preventDefault(); prefs.put('/profile/reminders', { preserveScroll: true }); }}>
                        <div className="grid gap-x-4 sm:grid-cols-2">
                            {([['enabled', 'Assignment deadlines'], ['streak', 'Login streak reminders'], ['email', 'Deadline emails'], ['push', 'Browser reminders']] as const).map(([key, label]) =>
                                <label key={key} className="flex min-h-11 items-center gap-3 text-sm"><input type="checkbox" checked={prefs.data[key]} onChange={e => prefs.setData(key, e.target.checked)} />{label}</label>)}
                        </div>
                        <label className="block text-sm">Time zone
                            <select className="vl-input mt-2 w-full" value={prefs.data.timezone} onChange={e => prefs.setData('timezone', e.target.value)}>
                                {timezones.map(zone => <option key={zone}>{zone}</option>)}
                            </select>
                        </label>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {(['start', 'end'] as const).map(key => <label key={key} className="block text-sm">Quiet hours {key}
                                <input className="vl-input mt-2 w-full" type="time" value={prefs.data[key]} onChange={e => prefs.setData(key, e.target.value)} />
                            </label>)}
                        </div>
                        {Object.values(prefs.errors).map(error => <p key={error} role="alert" className="text-sm text-rose-500">{error}</p>)}
                        <button className="vl-btn-secondary" disabled={prefs.processing}>Save reminders</button>
                        {prefs.recentlySuccessful && <p role="status">Reminders saved</p>}
                    </form>
                </SpotlightSurface>}
                {/* Profile Details */}
                <SpotlightSurface accent="sky" className="!rounded-2xl p-7 space-y-5">
                    <div className="flex items-center gap-3">
                        <span className="flex h-10 w-10 items-center justify-center rounded-full bg-sky-500/15 text-sky-500">
                            <User className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className="font-display text-lg font-semibold text-vl-ink">Profile Information</h2>
                            <p className="text-xs text-vl-ink-secondary">
                                Update your institutional display name and email address.
                            </p>
                        </div>
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            profileForm.patch('/profile');
                        }}
                        className="space-y-4"
                    >
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <label htmlFor="name" className="block text-xs font-medium text-vl-ink-secondary">
                                    Full Name
                                </label>
                                <input
                                    id="name"
                                    type="text"
                                    required
                                    value={profileForm.data.name}
                                    onChange={(e) => profileForm.setData('name', e.target.value)}
                                    className="vl-input w-full"
                                />
                                {profileForm.errors.name && <p className="text-xs text-rose-500">{profileForm.errors.name}</p>}
                            </div>
                            <div className="space-y-1.5">
                                <label htmlFor="email" className="block text-xs font-medium text-vl-ink-secondary">
                                    Email Address
                                </label>
                                <input
                                    id="email"
                                    type="email"
                                    required
                                    value={profileForm.data.email}
                                    onChange={(e) => profileForm.setData('email', e.target.value)}
                                    className="vl-input w-full"
                                />
                                {profileForm.errors.email && <p className="text-xs text-rose-500">{profileForm.errors.email}</p>}
                            </div>
                        </div>

                        <button type="submit" disabled={profileForm.processing} className="vl-btn-primary">
                            <Save className="h-4 w-4" />
                            {profileForm.processing ? 'Saving...' : 'Save Changes'}
                        </button>
                    </form>
                </SpotlightSurface>

                {/* Password Update */}
                <SpotlightSurface accent="teal" className="!rounded-2xl p-7 space-y-5">
                    <div className="flex items-center gap-3">
                        <span className="flex h-10 w-10 items-center justify-center rounded-full bg-teal-500/15 text-teal-500">
                            <KeyRound className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className="font-display text-lg font-semibold text-vl-ink">Update Password</h2>
                            <p className="text-xs text-vl-ink-secondary">
                                Use a long, unique password to protect your cloud containers.
                            </p>
                        </div>
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            passwordForm.put('/password', {
                                onSuccess: () => passwordForm.reset(),
                            });
                        }}
                        className="space-y-4"
                    >
                        <div className="space-y-1.5">
                            <label htmlFor="current_password" className="block text-xs font-medium text-vl-ink-secondary">
                                Current Password
                            </label>
                            <input
                                id="current_password"
                                type="password"
                                required
                                value={passwordForm.data.current_password}
                                onChange={(e) => passwordForm.setData('current_password', e.target.value)}
                                className="vl-input w-full"
                            />
                            {passwordForm.errors.current_password && (
                                <p className="text-xs text-rose-500">{passwordForm.errors.current_password}</p>
                            )}
                        </div>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <label htmlFor="new_password" className="block text-xs font-medium text-vl-ink-secondary">
                                    New Password
                                </label>
                                <input
                                    id="new_password"
                                    type="password"
                                    required
                                    value={passwordForm.data.password}
                                    onChange={(e) => passwordForm.setData('password', e.target.value)}
                                    className="vl-input w-full"
                                />
                                {passwordForm.errors.password && (
                                    <p className="text-xs text-rose-500">{passwordForm.errors.password}</p>
                                )}
                            </div>
                            <div className="space-y-1.5">
                                <label htmlFor="password_confirmation" className="block text-xs font-medium text-vl-ink-secondary">
                                    Confirm New Password
                                </label>
                                <input
                                    id="password_confirmation"
                                    type="password"
                                    required
                                    value={passwordForm.data.password_confirmation}
                                    onChange={(e) => passwordForm.setData('password_confirmation', e.target.value)}
                                    className="vl-input w-full"
                                />
                            </div>
                        </div>

                        <button type="submit" disabled={passwordForm.processing} className="vl-btn-primary">
                            {passwordForm.processing ? 'Updating...' : 'Update Password'}
                        </button>
                    </form>
                </SpotlightSurface>

                {/* Danger Zone */}
                <SpotlightSurface className="!rounded-2xl p-7 space-y-4">
                    <div className="flex items-center gap-3">
                        <span className="flex h-10 w-10 items-center justify-center rounded-full bg-rose-500/15 text-rose-500">
                            <ShieldAlert className="h-5 w-5" />
                        </span>
                        <div>
                            <h2 className="font-display text-lg font-semibold text-vl-ink">Delete Account</h2>
                            <p className="text-xs text-vl-ink-secondary">
                                Permanently delete your account and associated workspace records.
                            </p>
                        </div>
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!window.confirm('Permanently delete your account? This cannot be undone.')) return;
                            deleteForm.delete('/profile');
                        }}
                        className="flex flex-wrap items-center gap-3"
                    >
                        <input
                            type="password"
                            required
                            placeholder="Confirm current password"
                            value={deleteForm.data.password}
                            onChange={(e) => deleteForm.setData('password', e.target.value)}
                            className="vl-input flex-1 min-w-[220px]"
                        />
                        <button
                            type="submit"
                            disabled={deleteForm.processing}
                            className="inline-flex items-center gap-2 rounded-full bg-rose-500 px-5 py-2.5 text-xs font-semibold text-white hover:bg-rose-600 transition-colors"
                        >
                            Delete Account
                        </button>
                    </form>
                </SpotlightSurface>
            </div>
        </PortalLayout>
    );
}
