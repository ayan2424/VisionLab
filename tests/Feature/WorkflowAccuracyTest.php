<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LibraryBook;
use App\Models\NotificationPreference;
use App\Models\Submission;
use App\Models\User;
use App\Notifications\AssignmentDueReminderNotification as Reminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WorkflowAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private function enroll(Course $course, string $status = 'active'): User
    {
        $user = User::factory()->create();
        Enrollment::create(['student_id' => $user->id, 'course_id' => $course->id, 'status' => $status]);

        return $user;
    }

    public function test_reminders_respect_enrollment_preferences_receipts_and_deadline_changes(): void
    {
        Notification::fake();
        $course = Course::factory()->create(['is_active' => true]);
        $assignment = Assignment::factory()->create(['course_id' => $course->id, 'due_date' => now()->addHours(18)]);
        $student = $this->enroll($course);
        $this->enroll($course, 'dropped');
        $this->enroll($course, 'invited');
        $silent = $this->enroll($course);
        NotificationPreference::create(['user_id' => $silent->id, 'event_prefs' => ['assignment_due' => false]]);
        Submission::create(['student_id' => $this->enroll($course)->id, 'assignment_id' => $assignment->id, 'status' => 'late', 'submitted_at' => now()]);
        $this->artisan('assignments:due-reminders')->assertSuccessful();
        $this->travel(6)->hours();
        $this->artisan('assignments:due-reminders')->assertSuccessful();
        Notification::assertCount(1);
        Notification::assertSentTo($student, Reminder::class, function ($notice) use ($student, $assignment) {
            $mail = $notice->toMail($student);

            return str_contains(implode(' ', $mail->introLines), $assignment->title) && $mail->actionUrl === route('assignments.show', $assignment);
        });
        $assignment->update(['due_date' => now()->addHours(15)]);
        $this->artisan('assignments:due-reminders')->assertSuccessful();
        Notification::assertCount(2);
    }

    public function test_unstarted_work_and_handins_are_counted_independently_of_preview(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $student = $this->enroll($course);
        $tasks = Assignment::factory()->count(7)->create(['course_id' => $course->id]);
        $this->actingAs($student)->get('/dashboard')->assertInertia(fn ($p) => $p->where('pendingSubmissions', 7)->has('upcomingAssignments', 5));
        foreach ($tasks->take(2) as $a) {
            Submission::create(['student_id' => $student->id, 'assignment_id' => $a->id, 'status' => 'submitted', 'submitted_at' => now()]);
        }
        $this->get('/dashboard')->assertInertia(fn ($p) => $p->where('pendingSubmissions', 5)->has('upcomingAssignments', 5)
            ->where('upcomingAssignments', fn ($items) => collect($items)->pluck('id')->intersect($tasks->take(2)->pluck('id'))->isEmpty()));
    }

    public function test_today_streak_uses_receipt_time_and_excludes_drafts(): void
    {
        $student = User::factory()->create();
        Submission::create(['student_id' => $student->id, 'assignment_id' => Assignment::factory()->create()->id, 'status' => 'in_progress']);
        $this->actingAs($student)->getJson('/api/contributions')->assertJsonPath('total_contributions', 0);
        foreach ([0, 1, 4] as $offset) {
            Submission::create(['student_id' => $student->id, 'assignment_id' => Assignment::factory()->create()->id, 'status' => 'submitted', 'submitted_at' => now()->subDays($offset)]);
        }
        $this->getJson('/api/contributions')->assertJsonPath('current_streak', 2)->assertJsonPath('max_streak', 2)->assertJsonPath('total_contributions', 3);
    }

    public function test_export_preserves_all_course_records(): void
    {
        $student = User::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
        $url = "/admin/users/$student->id/export";
        $this->getJson($url)->assertJsonCount(0, 'courses');
        $courses = Course::factory()->count(3)->create();
        foreach ($courses as $index => $course) {
            Enrollment::create(['student_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
            $this->getJson($url)->assertJsonCount($index + 1, 'courses')->assertJsonFragment(['title' => $course->title]);
        }
    }

    public function test_book_availability_cannot_exceed_total(): void
    {
        $data = ['title' => 'Lab manual', 'author' => 'Instructor', 'total_copies' => 1, 'available_copies' => 2];
        $this->actingAs(User::factory()->admin()->create())->post('/admin/library', $data)->assertSessionHasErrors('available_copies');
        $this->assertDatabaseCount('library_books', 0);
        $book = LibraryBook::create(array_merge($data, ['available_copies' => 1]));
        $this->put("/admin/library/$book->id", $data)->assertSessionHasErrors('available_copies');
        $this->assertEquals(1, $book->fresh()->available_copies);
    }

    public function test_timezone_and_overnight_quiet_hours_apply_to_deadlines(): void
    {
        Notification::fake();
        $this->travelTo(Carbon::parse('2027-03-10 19:30:00', 'UTC'));
        $course = Course::factory()->create(['is_active' => true]);
        $student = $this->enroll($course);
        Assignment::factory()->create(['course_id' => $course->id, 'due_date' => now()->addHours(16)]);
        $this->actingAs($student)->put('/profile/reminders', [
            'timezone' => 'Asia/Karachi', 'start' => '22:00', 'end' => '07:00', 'enabled' => true, 'email' => true, 'streak' => false, 'push' => false,
        ])->assertSessionHasNoErrors();
        $this->artisan('assignments:due-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $this->travel(7)->hours();
        $this->artisan('visionlab:due-reminders')->assertSuccessful();
        Notification::assertCount(1);
    }
}
