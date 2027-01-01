<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AdminUserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query();

        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role = $request->get('role')) {
            $query->where('role', $role);
        }

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        $users = $query->latest()->paginate(20)->withQueryString();

        return Inertia::render('Admin/Users/Index', [
            'users'   => $users,
            'filters' => $request->only(['search', 'role', 'status']),
        ]);
    }

    public function create()
    {
        $courses = \App\Models\Course::with(['batches' => function($q) {
            $q->where('is_active', true);
        }])->where('is_active', true)->get();
        return Inertia::render('Admin/Users/Form', compact('courses'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:100',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'role'     => 'required|in:admin,instructor,student',
            'status'   => 'required|in:active,suspended',
            'course_id'       => 'nullable|exists:courses,id',
            'course_batch_id' => 'nullable|exists:course_batches,id',
        ]);

        $studentId = null;
        if ($validated['role'] === 'student') {
            do {
                $studentId = 'STU-' . strtoupper(\Illuminate\Support\Str::random(6));
            } while (User::where('student_id', $studentId)->exists());
        }

        $user = User::create([
            'name'       => $validated['name'],
            'email'      => $validated['email'],
            'password'   => \Illuminate\Support\Facades\Hash::make($validated['password']),
            'role'       => $validated['role'],
            'status'     => $validated['status'],
            'student_id' => $studentId,
        ]);

        if ($validated['role'] === 'student' && !empty($validated['course_id'])) {
            $batchTiming = null;
            $startDate = null;

            if (!empty($validated['course_batch_id'])) {
                $batch = \App\Models\CourseBatch::find($validated['course_batch_id']);
                if ($batch) {
                    $batchTiming = $batch->timing;
                    $startDate = $batch->start_date;
                }
            }

            \App\Models\Enrollment::create([
                'course_id'    => $validated['course_id'],
                'student_id'   => $user->id,
                'status'       => 'active',
                'enrolled_at'  => now(),
                'batch_timing' => $batchTiming,
                'start_date'   => $startDate,
            ]);
        }

        return redirect()->route('admin.users.index')
                         ->with('success', "User {$user->name} created successfully." . ($studentId ? " Assigned ID: {$studentId}" : ""));
    }

    public function edit(User $user)
    {
        return Inertia::render('Admin/Users/Form', compact('user'));
    }

    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'email'      => 'required|email|unique:users,email,' . $user->id,
            'role'       => 'required|in:admin,instructor,student',
            'status'     => 'required|in:active,suspended',
            'student_id' => 'nullable|string|unique:users,student_id,' . $user->id,
        ]);

        if ($user->id === auth()->id() && ($validated['status'] !== 'active' || $validated['role'] !== 'admin')) {
            return back()->withErrors(['status' => 'Another administrator must change your access.']);
        }
        $user->fill($validated);
        $changedAccess = $user->isDirty(['email', 'role', 'status']);
        $emailChanged = $user->isDirty('email');
        if ($emailChanged) $user->email_verified_at = null;
        if ($changedAccess) $user->portfolio_key = null;
        $user->save();
        if ($changedAccess) {
            app(\App\Services\AccountSecurity::class)->revoke($user);
            if ($user->isSuspended()) \App\Jobs\WorkspaceSuspendedUser::dispatch($user->id);
        }

        return redirect()->route('admin.users.index')
                         ->with('success', "User {$user->name} updated.");
    }

    public function suspend(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->withErrors(['error' => 'You cannot suspend yourself.']);
        }
        $user->update(['status' => 'suspended']);
        app(\App\Services\AccountSecurity::class)->revoke($user);
        \App\Jobs\WorkspaceSuspendedUser::dispatch($user->id);

        return back()->with('success', "{$user->name} has been suspended, API tokens revoked, and running workspaces scheduled to stop.");
    }

    public function activate(User $user)
    {
        $user->update(['status' => 'active']);
        return back()->with('success', "{$user->name} account activated.");
    }

    public function destroy(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->withErrors(['error' => 'You cannot delete yourself.']);
        }
        $user->delete();
        return redirect()->route('admin.users.index')->with('success', 'User deleted.');
    }

    public function impersonate(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->withErrors(['error' => 'You cannot impersonate yourself.']);
        }

        abort_unless($user->isStudent() && $user->isActive() && $user->hasVerifiedEmail(), 403);
        session(['impersonator_id' => auth()->id(), 'admin_version' => (int) auth()->user()->session_version, 'account_version' => (int) $user->session_version]);
        auth()->login($user);

        return redirect()->route('dashboard')->with('success', "You are now impersonating {$user->name}.");
    }

    public function stopImpersonating()
    {
        if (session()->has('impersonator_id')) {
            $adminId = session('impersonator_id');
            session()->forget('impersonator_id');
            
            $admin = User::find($adminId);
            if ($admin && $admin->isAdmin() && $admin->isActive() && (int) $admin->session_version === session()->pull('admin_version')) {
                session(['account_version' => (int) $admin->session_version]);
                auth()->login($admin);
                return redirect()->route('admin.users.index')->with('success', 'Welcome back. Impersonation stopped.');
            }
        }

        return redirect()->route('dashboard');
    }

    public function exportGdpr(User $user)
    {
        $data = [
            'profile' => $user->only(['id', 'name', 'email', 'role', 'status', 'created_at']),
            'courses' => $user->enrollments()->with('course:id,title,slug')->get()
                ->map(fn ($enrollment) => $enrollment->course->only(['id', 'title', 'slug']) + ['status' => $enrollment->status]),
            'workspaces' => $user->workspaces()->select('id', 'name', 'slug', 'created_at')->get(),
            'submissions' => \App\Models\Submission::where('student_id', $user->id)->get(),
        ];

        $data['totals'] = collect($data)->except('profile')->map(fn ($rows) => count($rows));
        \App\Services\AuditService::log('user.exported', 'User', $user->id, newState: $data['totals']->all());

        return response()->json($data, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'attachment; filename="gdpr_export_' . $user->id . '.json"'
        ]);
    }
}
