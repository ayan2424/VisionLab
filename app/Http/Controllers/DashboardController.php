<?php

namespace App\Http\Controllers;

use App\Models\AiPendingPatch;
use App\Models\Assignment;
use App\Models\Announcement;
use App\Models\Course;
use App\Models\Submission;
use App\Models\UserBadge;
use App\Models\Workspace;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        if ($user->isInstructor()) {
            return $this->instructorDashboard($user);
        }

        if (!$user->isStudent()) {
            return redirect()->route('profile.edit')->with('status', 'Contact your campus administrator to assign a learning or teaching role.');
        }

        return $this->studentDashboard($user);
    }

    private function studentDashboard($user)
    {
        $enrolled = Course::whereHas('enrollments', function ($q) use ($user) {
            $q->where('student_id', $user->id)->where('status', 'active');
        });
        $courseCount = $enrolled->count();
        $courses = $enrolled->with('instructor')->withCount('students')->latest()->take(6)->get();

        // Upcoming deadlines across all enrolled courses
        $upcomingAssignments = Assignment::whereHas('course.enrollments', function ($q) use ($user) {
            $q->where('student_id', $user->id)->where('status', 'active');
        })
        ->where('due_date', '>', now())
        ->orderBy('due_date')
        ->take(5)
        ->with('course')
        ->get();

        // Recent announcements with unread indicator
        $recentAnnouncements = Announcement::whereHas('course.enrollments', function ($q) use ($user) {
            $q->where('student_id', $user->id)->where('status', 'active');
        })
        ->with(['course', 'author'])
        ->latest()
        ->take(5)
        ->get()
        ->each(function ($announcement) use ($user) {
            $announcement->is_unread = !$announcement->isReadBy($user);
        });

        $unreadAnnouncementCount = Announcement::whereHas('course.enrollments', function ($q) use ($user) {
            $q->where('student_id', $user->id)->where('status', 'active');
        })->whereDoesntHave('reads', function ($q) use ($user) {
            $q->where('user_id', $user->id);
        })->count();

        // Submission stats
        $pendingSubmissions = Submission::where('student_id', $user->id)
                                        ->whereIn('status', ['in_progress', 'not_started'])
                                        ->count();

        $graded = Submission::where('student_id', $user->id)->where('status', 'graded');
        $gradedCount = $graded->count();
        $gradedSubmissions = $graded
            ->latest('updated_at')
            ->take(3)
            ->with('assignment.course')
            ->get();

        // Streak and badges
        $streak = $user->current_streak ?? 0;
        $badges = UserBadge::where('user_id', $user->id)->latest('earned_at')->take(5)->get();

        // Active workspaces
        $running = Workspace::where('student_id', $user->id)->where('status', 'running');
        $activeWorkspaceCount = $running->count();
        $activeWorkspaces = $running
            ->with('course')
            ->take(3)
            ->get();

        $data = compact(
            'courses', 'upcomingAssignments', 'recentAnnouncements',
            'unreadAnnouncementCount', 'pendingSubmissions', 'gradedSubmissions',
            'streak', 'badges', 'activeWorkspaces', 'activeWorkspaceCount', 'courseCount', 'gradedCount'
        );

        $data['invites'] = \App\Models\CourseInvitation::where('email', strtolower($user->email))
            ->where('state', 'pending')->where('expires_at', '>', now())
            ->whereHas('course', fn ($q) => $q->where('is_active', true))
            ->with('course:id,title')->get(['id', 'course_id', 'expires_at']);
        $data['metricHistory'] = \App\Support\DashboardHistory::observe($user, [
            'containers' => $activeWorkspaceCount, 'pending' => $pendingSubmissions,
            'streak' => $streak, 'notices' => $unreadAnnouncementCount,
        ]);
        return Inertia::render('Dashboard/Student', $data);
    }

    private function instructorDashboard($user)
    {
        $courses = Course::where('instructor_id', $user->id)
                         ->withCount('students')
                         ->latest()
                         ->get();

        // Pending grading count (submitted + late)
        $pendingGrading = Submission::whereHas('assignment.course', function ($q) use ($user) {
            $q->where('instructor_id', $user->id);
        })->whereIn('status', ['submitted', 'late'])->count();

        $totalStudents = $courses->sum('students_count');

        // Recent submissions awaiting review
        $recentSubmissions = Submission::whereHas('assignment.course', function ($q) use ($user) {
            $q->where('instructor_id', $user->id);
        })->with(['student', 'assignment.course'])->latest()->take(10)->get();

        // Late submission count
        $lateSubmissions = Submission::whereHas('assignment.course', function ($q) use ($user) {
            $q->where('instructor_id', $user->id);
        })->where('status', 'late')->count();

        // Active workspaces in instructor's courses
        $activeWorkspaceCount = Workspace::whereHas('course', function ($q) use ($user) {
            $q->where('instructor_id', $user->id);
        })->where('status', 'running')->count();

        // Weight by available points, matching the student progress page.
        $gradeTotals = Submission::whereHas('assignment.course', function ($q) use ($user) {
            $q->where('instructor_id', $user->id);
        })->where('submissions.status', 'graded')
            ->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')
            ->whereNotNull('submissions.grade')
            ->where('assignments.max_points', '>', 0)
            ->selectRaw('COUNT(*) as graded_count, SUM(submissions.grade) as earned, SUM(assignments.max_points) as possible')
            ->first();

        $gradedCount = (int) $gradeTotals->graded_count;
        $avgGrade = $gradeTotals->possible > 0 ? 100 * $gradeTotals->earned / $gradeTotals->possible : null;

        // AI activity — pending patches across instructor's courses
        $pendingPatches = AiPendingPatch::where('status', 'pending')
            ->whereHas('workspace.course', function ($q) use ($user) {
                $q->where('instructor_id', $user->id);
            })->count();

        $data = compact(
            'courses', 'pendingGrading', 'totalStudents', 'recentSubmissions',
            'lateSubmissions', 'activeWorkspaceCount', 'gradedCount', 'avgGrade', 'pendingPatches'
        );

        $data['metricHistory'] = \App\Support\DashboardHistory::observe($user, [
            'grading' => $pendingGrading, 'students' => $totalStudents,
            'containers' => $activeWorkspaceCount, 'patches' => $pendingPatches,
        ]);
        return Inertia::render('Dashboard/Instructor', $data);
    }
}
