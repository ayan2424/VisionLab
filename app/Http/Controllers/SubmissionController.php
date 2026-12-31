<?php

namespace App\Http\Controllers;

use App\Events\SubmissionGraded;
use App\Http\Requests\GradeSubmissionRequest;
use App\Models\Assignment;
use App\Models\Workspace;
use App\Services\AssignmentSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\Submission;
use Illuminate\Http\Request;
use App\Http\Requests\SubmitAssignmentRequest;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class SubmissionController extends Controller
{
    public function start(Assignment $assignment)
    {
        $user = Auth::user();
        if (!$user->isStudent()) {
            abort(403, 'Only students can start assignments.');
        }

        $this->authorize('start', $assignment);

        $submission = Submission::firstOrCreate(
            ['assignment_id' => $assignment->id, 'student_id' => $user->id],
            ['status' => 'in_progress']
        );

        if ($submission->wasRecentlyCreated) {
            \App\Models\AnalyticsEvent::track('assignment_started', [], $user->id, 'assignment', $assignment->id);
            if (class_exists(\App\Services\GamificationService::class)) {
                \App\Services\GamificationService::awardXpAndEvaluate($user, 10, 'Started Assignment: ' . $assignment->title, $submission);
            }
        }

        if ($submission->status === 'not_started') {
            $submission->update(['status' => 'in_progress']);
        }

        // Provision a dedicated workspace for this assignment
        $workspace = \App\Models\Workspace::firstOrCreate(
            [
                'student_id' => $user->id,
                'assignment_id' => $assignment->id,
                'course_id' => $assignment->course_id,
            ],
            [
                'name' => 'assignment-' . $assignment->id . '-' . $user->id,
                'language' => $assignment->starter_language ?? 'python',
                'template_id' => $assignment->template_id,
                'token' => \Illuminate\Support\Str::random(64),
                'status' => 'pending',
                'type' => 'governed', // Governed by teacher
            ]
        );

        if (!$submission->workspace_id && !$submission->submitted_at) {
            $submission->update(['workspace_id' => $workspace->id]);
        }

        return redirect()->route('submissions.ide', $assignment->id);
    }

    public function submit(SubmitAssignmentRequest $request, Assignment $assignment, AssignmentSnapshot $snapshot)
    {
        $student = $request->user();
        $submission = $assignment->submissions()->where('student_id', $student->id)->firstOrFail();
        $this->authorize('submit', $submission);
        $workspaces = Workspace::where('student_id', $student->id)
            ->where('assignment_id', $assignment->id)->where('course_id', $assignment->course_id)
            ->when($submission->workspace_id, fn ($q, $id) => $q->whereKey($id))->limit(2)->get();
        if ($workspaces->count() !== 1) {
            throw ValidationException::withMessages(['snapshot' => 'No unique lab found. Open the assignment lab and retry.']);
        }
        $workspace = $workspaces->first();
        $files = $snapshot->capture($workspace);
        DB::transaction(function () use ($submission, $workspace, $files, $request) {
            $locked = Submission::lockForUpdate()->findOrFail($submission->id);
            $this->authorize('submit', $locked);
            abort_if($locked->workspace_id && $locked->workspace_id !== $workspace->id, 409);
            $locked->update([
                'submitted_files' => $files, 'workspace_id' => $workspace->id,
                'submission_notes' => $request->validated('submission_notes'),
                'code_snapshot' => null,
                'status' => $locked->assignment->isPastDue() ? 'late' : 'submitted',
                'submitted_at' => now(),
            ]);
        });

        return redirect()->route('assignments.show', $assignment)->with('success', 'Submission received.');
    }

    public function saveSnapshot(Request $request, Assignment $assignment)
    {
        $user = Auth::user();
        if (!$user->isStudent()) abort(403);

        $request->validate(['code_snapshot' => 'nullable|string|max:65535']);

        $submission = Submission::where('assignment_id', $assignment->id)
                                ->where('student_id', $user->id)
                                ->firstOrFail();
                                
        $this->authorize('submit', $submission);

        abort_unless(Submission::whereKey($submission->id)->whereNull('submitted_at')
            ->where('status', 'in_progress')->update(['code_snapshot' => $request->code_snapshot ?? '']), 409);

        return response()->json(['success' => true]);
    }

    public function ide(Assignment $assignment)
    {
        $user = Auth::user();
        if (!$user->isStudent()) abort(403, 'Students only.');

        $submission = Submission::where('assignment_id', $assignment->id)
                                ->where('student_id', $user->id)
                                ->firstOrFail();

        $this->authorize('view', $submission);

        $course = $assignment->course;

        // Fetch the dedicated workspace
        $workspace = \App\Models\Workspace::where('assignment_id', $assignment->id)
            ->where('student_id', $user->id)
            ->firstOrFail();

        // Start workspace container
        $serverInfo = app(\App\Services\CodeServerManager::class)->startWorkspace($workspace);

        if (is_array($serverInfo) && isset($serverInfo['port'])) {
            $cookiePath = str_starts_with($serverInfo['url'], '/ide/')
                ? '/ide/' . $serverInfo['port']
                : '/';
            cookie()->queue(
                'key',
                $serverInfo['token'],
                525600,
                $cookiePath
            );
        }

        return Inertia::render('Workspace/Ide', [
            'isAssignmentLocked' => (bool) $assignment->is_locked,
            'user'            => $user,
            'workspace'       => $workspace->fresh(),
            'workspaceName'   => $assignment->title,
            'roomSlug'        => 'assign-' . $assignment->id . '-' . $user->id,
            'reverbConfig'    => \App\Http\Controllers\WorkspaceController::reverbConfig(),
            'vscodeUrl'       => $serverInfo['url'] ?? null,
            'needsBoot'       => !is_array($serverInfo) || empty($serverInfo['url']),
            'assignment'      => $assignment,
            'submission'      => $submission,
        ]);
    }

    public function show(Submission $submission)
    {
        $this->authorize('view', $submission);

        $user = Auth::user();

        $assignment = $submission->assignment()->with('course')->firstOrFail();
        $course     = $assignment->course;

        $canGrade = ($user->isAdmin() || ($user->isInstructor() && $course->instructor_id === $user->id))
                    && $submission->submitted_at && in_array($submission->status, ['submitted', 'late', 'graded']);

        // Previous / next submission for the same assignment (for instructor navigation)
        $siblings        = Submission::where('assignment_id', $assignment->id)
                                     ->whereIn('status', ['submitted', 'late', 'graded'])
                                     ->orderBy('submitted_at')
                                     ->pluck('id');

        $currentIndex    = $siblings->search($submission->id);
        $prevSubmission  = $currentIndex > 0 ? Submission::with('student')->find($siblings[$currentIndex - 1]) : null;
        $nextSubmission  = ($currentIndex !== false && $currentIndex < $siblings->count() - 1)
                            ? Submission::with('student')->find($siblings[$currentIndex + 1])
                            : null;

        $submission->load(['student', 'forensics'])->makeVisible(['submitted_files', 'submission_notes']);
        return Inertia::render('Submissions/Show', compact(
            'submission', 'assignment', 'course',
            'canGrade', 'prevSubmission', 'nextSubmission'
        ));
    }

    public function grade(GradeSubmissionRequest $request, Submission $submission)
    {
        $user      = Auth::user();
        abort_unless($submission->submitted_at && in_array($submission->status, ['submitted', 'late', 'graded'], true), 409);
        $validated = $request->validated();

        $submission = DB::transaction(function () use ($submission, $validated, $user) {
            $record = Submission::lockForUpdate()->findOrFail($submission->id);
            $student = $record->student()->lockForUpdate()->firstOrFail();
            $record->update([
                'grade' => $validated['grade'], 'feedback' => $validated['feedback'] ?? null,
                'status' => 'graded', 'graded_by' => $user->id,
            ]);
            $previous = $student->xpTransactions()->where('source_type', Submission::class)
                ->where('source_id', $record->id)->where('reason', 'like', 'Graded Assignment%')->sum('amount');
            $percent = 100 * $record->grade / max(1, $record->assignment->max_points);
            $target = (int) round($percent * ($record->isLate() ? 1 : 2));
            if ($target !== (int) $previous) {
                $reason = 'Graded Assignment'.($record->isLate() ? ' (LATE)' : '').': '.$record->assignment->title;
                \App\Services\GamificationService::awardXpAndEvaluate($student, $target - (int) $previous, $reason, $record);
            }
            return $record;
        });

        // Broadcast real-time notification to student
        try {
            broadcast(new SubmissionGraded($submission->fresh(['assignment', 'grader'])));
        } catch (\Throwable $e) {
            // Non-fatal — Reverb may not be running in all environments
        }

        // Redirect: if came from submission show page, go back there; otherwise back
        if ($request->headers->get('referer') && str_contains($request->headers->get('referer'), '/submissions/')) {
            return redirect()->route('submissions.show', $submission)
                             ->with('success', 'Grade saved successfully!');
        }

        return back()->with('success', 'Submission graded successfully!');
    }

    public function queue(Request $request)
    {
        $user = Auth::user();
        if (! ($user->isInstructor() || $user->isAdmin())) {
            abort(403);
        }

        $courseFilter = $request->query('course');
        $statusFilter = $request->query('status', 'pending');

        // Build base query
        $query = Submission::with(['student', 'assignment.course'])->whereNotNull('submitted_at')
            ->whereHas('assignment.course', function ($q) use ($user) {
                if ($user->isInstructor()) {
                    $q->where('instructor_id', $user->id);
                }
            });

        if ($courseFilter) {
            $query->whereHas('assignment', fn ($q) => $q->where('course_id', $courseFilter));
        }

        if ($statusFilter === 'pending') {
            $query->whereIn('status', ['submitted', 'late']);
        } elseif ($statusFilter === 'graded') {
            $query->where('status', 'graded');
        } else {
            $query->whereIn('status', ['submitted', 'late', 'graded']);
        }

        $submissions = $query->latest('submitted_at')->orderByDesc('id')->paginate(30)->withQueryString();

        // Group by assignment_id for display
        $grouped = [];
        foreach ($submissions as $sub) {
            $aid = $sub->assignment_id;
            if (! isset($grouped[$aid])) {
                $grouped[$aid] = ['assignment' => $sub->assignment, 'submissions' => collect()];
            }
            $grouped[$aid]['submissions']->push($sub);
        }

        // Courses for filter tabs
        $courses = \App\Models\Course::when(
            $user->isInstructor(),
            fn ($q) => $q->where('instructor_id', $user->id)
        )->orderBy('title')->get();

        // Stats
        $statsBase = Submission::whereNotNull('submitted_at')->whereHas('assignment.course', function ($q) use ($user) {
            if ($user->isInstructor()) {
                $q->where('instructor_id', $user->id);
            }
        });

        if ($courseFilter) {
            $statsBase->whereHas('assignment', fn ($q) => $q->where('course_id', $courseFilter));
        }
        $stats = [
            'pending' => (clone $statsBase)->whereIn('status', ['submitted', 'late'])->count(),
            'late'    => (clone $statsBase)->where('status', 'late')->count(),
            'graded'  => (clone $statsBase)->where('status', 'graded')->count(),
            'total'   => (clone $statsBase)->whereIn('status', ['submitted', 'late', 'graded'])->count(),
        ];

        $pendingCount = $stats['pending'];

        // Per-course pending counts for filter tabs
        $perCoursePending = Submission::selectRaw('assignments.course_id, COUNT(*) as cnt')
            ->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')
            ->join('courses', 'courses.id', '=', 'assignments.course_id')
            ->when($user->isInstructor(), fn ($q) => $q->where('courses.instructor_id', $user->id))
            ->whereNotNull('submissions.submitted_at')->whereIn('submissions.status', ['submitted', 'late'])
            ->groupBy('assignments.course_id')
            ->pluck('cnt', 'course_id')
            ->toArray();

        return Inertia::render('Submissions/Queue', compact(
            'submissions', 'courses',
            'courseFilter', 'statusFilter', 'stats', 'pendingCount', 'perCoursePending'
        ));
    }
}
