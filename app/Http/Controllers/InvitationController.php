<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CourseInvitation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CourseInvitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    public function setup(Request $request, CourseInvitation $invitation, string $revision, CourseInvitations $service): Response|RedirectResponse
    {
        return DB::transaction(function () use ($request, $invitation, $revision, $service) {
            $invite = CourseInvitation::lockForUpdate()->findOrFail($invitation->id);
            abort_unless($invite->revision === $revision && $invite->pending() && $invite->course->is_active, 410);
            if ($request->user()) {
                abort_unless(strtolower($request->user()->email) === $invite->email, 403);

                return redirect()->route('dashboard');
            }
            if (User::whereRaw('lower(email) = ?', [$invite->email])->exists()) {
                return redirect()->route('login')->with('status', 'Sign in to review this course invitation on your dashboard.');
            }
            if (! $request->isMethod('post')) {
                return Inertia::render('Auth/Register', ['invitation' => [
                    'email' => $invite->email, 'course' => $invite->course->title, 'url' => $request->fullUrl(),
                ]]);
            }
            $data = $request->validate(['name' => 'required|string|max:255', 'password' => ['required', 'confirmed', Password::defaults()]]);
            $user = new User(['name' => $data['name'], 'email' => $invite->email, 'role' => 'student', 'student_id' => 'STU-'.Str::upper(Str::random(10)), 'password' => $data['password']]);
            $user->email_verified_at = now();
            $user->save();
            $service->accept($invite, $user);

            return redirect()->route('login')->with('status', 'Account created and course joined. Sign in to continue.');
        });
    }

    public function respond(Request $request, CourseInvitation $invitation, string $action, CourseInvitations $service): RedirectResponse
    {
        if (in_array($action, ['resend', 'revoke'], true)) {
            $this->authorize('manageStudents', $invitation->course);
            if ($action === 'resend') {
                abort_unless($invitation->state === 'pending', 410);
                $result = $service->send($invitation->course, $invitation->email, true);

                return back()->with('status', "Invitation status — $result");
            }
        } else {
            abort_unless($request->user()->isStudent() && $request->user()->hasVerifiedEmail()
                && strtolower($request->user()->email) === $invitation->email, 403);
        }
        DB::transaction(function () use ($invitation, $action, $service, $request) {
            $invite = CourseInvitation::lockForUpdate()->findOrFail($invitation->id);
            abort_unless($invite->state === 'pending', 410);
            if ($action === 'accept') {
                $service->accept($invite, $request->user());
            } else {
                $invite->state = $action === 'revoke' ? 'revoked' : 'declined';
                $invite->save();
                AuditService::log('course.'.$invite->state, 'CourseInvitation', $invite->id);
            }
        });

        return back()->with('success','Invitation updated.');
    }
}
