<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\UserBadge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's gamified profile (Heatmap and Badges).
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        
        // Ensure user level/rank is up to date (for students)
        if ($user->isStudent()) {
            $user->recalculateLevelAndRank();
            $user->save();
        }
        
        $badges = UserBadge::where('user_id', $user->id)
            ->orderByDesc('earned_at')
            ->get();

        // Fetch leaderboard (Top 10 active students by XP)
        $leaderboard = \App\Models\User::where('role', 'student')
            ->where('status', 'active')
            ->orderBy('xp', 'desc')
            ->take(10)
            ->get(['id', 'name', 'xp', 'level', 'rank_title']);
            
        // Fetch recent XP transactions for the user
        $transactions = $user->xpTransactions()->latest()->take(20)->get();
        
        // Compute progress to next level
        $currentLevelXp = pow($user->level - 1, 2) * 100;
        $nextLevelXp = pow($user->level, 2) * 100;
        $progressPercent = 0;
        if ($nextLevelXp > $currentLevelXp) {
            $progressPercent = min(100, max(0, (($user->xp - $currentLevelXp) / ($nextLevelXp - $currentLevelXp)) * 100));
        }

        return Inertia::render('Profile/Index', [
            'user' => $user,
            'portfolio' => [
                'key' => $user->portfolio_key,
                'projects' => collect($user->portfolio_projects)->pluck('id'),
                'activity' => (bool) $user->portfolio_activity,
                'choices' => $user->workspaces()->get(['id', 'name', 'language']),
            ],
            'badges' => $badges,
            'leaderboard' => $leaderboard,
            'transactions' => $transactions,
            'nextLevelXp' => $nextLevelXp,
            'progressPercent' => $progressPercent,
        ]);
    }

    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $pending = session('mfa_enrollment');
        if ($request->session()->has('impersonator_id')) {
            $pending = null;
        }
        $prefs = $request->user()->notificationPreference;
        return Inertia::render('Profile/Edit', [
            'reminders' => [
                'enabled' => $prefs?->isEventEnabled('assignment_due') ?? true,
                'streak' => (bool) ($prefs?->event_prefs['login_streak'] ?? false),
                'email' => $prefs?->isChannelEnabled('mail') ?? true,
                'push' => $prefs?->isChannelEnabled('push') ?? true,
                'timezone' => $prefs?->timezone ?? config('app.timezone'),
                'start' => substr((string) $prefs?->quiet_hours_start, 0, 5),
                'end' => substr((string) $prefs?->quiet_hours_end, 0, 5),
            ],
            'timezones' => timezone_identifiers_list(),
            'mfa' => [
                'enabled' => (bool) $request->user()->mfa_secret,
                'setup' => $pending && $pending['id'] === $request->user()->id && $pending['expires'] > now()->timestamp ? $pending['secret'] : null,
                'backup' => session('mfa_backup'),
            ],
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function reminders(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'timezone' => 'required|timezone',
            'enabled' => 'required|boolean',
            'email' => 'required|boolean',
            'push' => 'required|boolean',
            'streak' => 'required|boolean',
            'start' => 'nullable|required_with:end|date_format:H:i',
            'end' => 'nullable|required_with:start|date_format:H:i',
        ]);
        $prefs = \App\Models\NotificationPreference::forUser($request->user()->id);
        $prefs->update([
            'timezone' => $data['timezone'],
            'event_prefs' => array_merge($prefs->event_prefs ?? [], ['assignment_due' => $data['enabled'], 'login_streak' => $data['streak']]),
            'channel_prefs' => array_merge($prefs->channel_prefs ?? [], ['mail' => $data['email'], 'push' => $data['push']]),
            'quiet_hours_start' => $data['start'] ?? null,
            'quiet_hours_end' => $data['end'] ?? null,
        ]);

        return back()->with('success', 'Reminder preferences saved.');
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
