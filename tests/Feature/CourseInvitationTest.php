<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CourseInvitationTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_creates_no_account_or_membership_until_one_time_setup(): void
    {
        Notification::fake();
        $course = Course::factory()->create(['is_active' => true]);
        $staff = User::factory()->admin()->create();
        $file = "email,role\none@example.org,student\ntwo@example.org,student\nONE@example.org,student\nstaff@example.org,admin\n{$staff->email},student\nbad,student\n";
        $submit = fn () => $this->post("/courses/$course->slug/import-csv", ['csv_file' => UploadedFile::fake()->createWithContent('list.csv', $file)]);
        $this->actingAs($course->instructor);
        $submit()->assertSessionHasNoErrors();
        $submit()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('users', ['email' => 'one@example.org']);
        $this->assertDatabaseCount('course_invitations', 2);
        $this->assertDatabaseCount('enrollments', 0);
        Notification::assertCount(2);
        $invite = CourseInvitation::whereEmail('one@example.org')->firstOrFail();
        $link = $invite->setupUrl();
        $this->assertNotSame($link, CourseInvitation::whereEmail('two@example.org')->firstOrFail()->setupUrl());
        auth()->logout();
        $this->get($link)->assertOk();
        $data = ['name' => 'Student', 'role' => 'admin', 'email' => 'other@example.org', 'password' => 'SafeFixture000!', 'password_confirmation' => 'SafeFixture000!'];
        $this->post($link, $data)->assertSessionHasNoErrors()->assertRedirect();
        $user = User::whereEmail('one@example.org')->firstOrFail();
        $this->assertTrue($user->isStudent() && $user->hasVerifiedEmail() && $course->isEnrolled($user));
        auth()->logout();
        $this->post($link, $data)->assertGone();
        $link = CourseInvitation::whereEmail('two@example.org')->firstOrFail()->setupUrl();
        $this->travel(9)->days();
        $this->post($link, $data)->assertForbidden();
    }

    public function test_repeat_invite_needs_intended_recipient_and_explicit_consent(): void
    {
        Notification::fake();
        $course = Course::factory()->create(['is_active' => true]);
        $student = User::factory()->create();
        $this->actingAs($course->instructor);
        foreach (range(1, 2) as $_) {
            $this->post("/courses/$course->slug/invite", ['email' => $student->email])->assertSessionHasNoErrors();
        }
        $invite = CourseInvitation::sole();
        Notification::assertCount(1);
        $this->assertFalse($course->isEnrolled($student));
        $url = "/invitations/$invite->id/accept";
        $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
        $this->actingAs($student)->post($url)->assertRedirect();
        $this->assertTrue($course->isEnrolled($student));
        $this->post($url)->assertGone();
    }
}
