<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Submission;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardFiguresTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_uses_all_grades_and_points_and_keeps_recent_previews_short(): void
    {
        $teacher = User::factory()->instructor()->create();
        $student = User::factory()->student()->create();
        $course = Course::factory()->create(['instructor_id' => $teacher->id]);
        $course->enrollments()->create(['student_id' => $student->id, 'status' => 'active']);

        foreach ([[20, 20], [50, 100], [10, 20], [0, 20]] as [$earned, $possible]) {
            $assignment = Assignment::factory()->create(['max_points' => $possible, 'course_id' => $course->id]);
            Submission::create([
                'assignment_id' => $assignment->id,
                'student_id' => $student->id,
                'status' => 'graded',
                'grade' => $earned,
            ]);
        }

        Workspace::factory()->count(4)->running()->create(['student_id' => $student->id, 'course_id' => $course->id]);

        $this->actingAs($teacher)->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('avgGrade', 50)->where('gradedCount', 4));

        $this->actingAs($student)->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('courseCount', 1)->where('gradedCount', 4)->has('gradedSubmissions', 3)
                ->where('activeWorkspaceCount', 4)->has('activeWorkspaces', 3));
    }

    public function test_month_end_chart_does_not_skip_short_months(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31));
        $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('aiActionsTrend.labels', [
                'Jul 2026', 'Aug 2026', 'Sep 2026', 'Oct 2026', 'Nov 2026', 'Dec 2026',
            ]));
    }

    public function test_instructor_can_open_course_roster_without_extensions(): void
    {
        $teacher = User::factory()->instructor()->create();
        $course = Course::factory()->create(['instructor_id' => $teacher->id]);

        $this->actingAs($teacher)->get("/courses/{$course->slug}/roster")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Courses/Roster')->has('courseExtensionIds', 0));
    }
}
