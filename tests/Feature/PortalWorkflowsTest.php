<?php

namespace Tests\Feature;

use App\Models\{Assignment, AuditLog, Course, FeeChallan, Submission, SystemConfig, User, WorkspaceQuota};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PortalWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_self_registration_requires_a_real_flag_and_only_creates_students(): void
    {
        SystemConfig::setVal('flag_registration_open', true, 'boolean');
        $this->get('/register')->assertInertia(fn (Assert $p) => $p->component('Auth/Register'));
        $this->post('/register', ['name' => 'New Student', 'email' => 'test@example.org',
            'role' => 'admin', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertRedirect('/dashboard');
        $this->assertDatabaseHas('users', ['email' => 'test@example.org', 'role' => 'student']);
    }

    public function test_inquiry_survives_disabled_mail_and_is_only_visible_to_admin(): void
    {
        config(['mail.from.address' => null]);
        $this->post('/contact', ['name' => 'Campus Staff', 'email' => 'test@example.org', 'institution' => 'College',
            'message' => 'Can we schedule a test?'])->assertSessionHas('status');
        $this->actingAs(User::factory()->student()->create())->get('/admin/inquiries')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/admin/inquiries')
            ->assertInertia(fn (Assert $p) => $p->where('inquiries.data.0.message', 'Can we schedule a test?')
                ->where('inquiries.data.0.sent_at', null));
    }

    public function test_quota_audit_is_searchable_by_actor_with_before_and_after_values(): void
    {
        $admin = User::factory()->admin()->create();
        $quota = WorkspaceQuota::create(['scope' => 'global', 'name' => 'Lab', 'memory_mb' => 500, 'cpu_shares' => 512,
            'disk_mb' => 1024, 'timeout_minutes' => 60, 'max_workspaces' => 3]);
        $this->actingAs($admin)->post('/admin/quotas', ['quotas' => [array_merge($quota->toArray(), ['memory_mb' => 1000])]])
            ->assertSessionHasNoErrors();
        $this->get('/admin/audits?user_id='.$admin->id)->assertInertia(fn (Assert $p) =>
            $p->where('audits.total', 1)->where('audits.data.0.old_state.memory_mb', 500)
                ->where('audits.data.0.new_state.memory_mb', 1000));
    }

    public function test_edit_unpaid_voucher_and_preserve_paid_voucher(): void
    {
        $admin = User::factory()->admin()->create();
        $data = ['user_id' => User::factory()->student()->create()->id, 'challan_number' => 'L-1',
            'amount' => 20, 'due_date' => today()->toDateString()];
        $this->actingAs($admin)->post('/admin/challans', $data)->assertSessionHasNoErrors();
        $item = FeeChallan::sole();
        $url = '/admin/challans/'.$item->id;
        $this->get($url.'/edit')->assertOk();
        $data['amount'] = 40;
        $this->put($url, $data)->assertSessionHasNoErrors();
        $this->assertEquals(40, $item->refresh()->amount);
        $item->update(['status' => 'paid']);
        $this->delete($url)->assertStatus(409);
        $this->put($url, $data)->assertStatus(409);
        $this->assertModelExists($item);
    }

    public function test_grading_queue_pagination_keeps_course_and_status(): void
    {
        $teacher = User::factory()->instructor()->create();
        $course = Course::factory()->create(['instructor_id' => $teacher->id]);
        $assignment = Assignment::factory()->create(['course_id' => $course->id]);
        foreach (User::factory()->student()->count(31)->create() as $user) {
            Submission::create(['student_id' => $user->id, 'assignment_id' => $assignment->id,
                'status' => 'submitted', 'submitted_at' => now()]);
        }
        $this->actingAs($teacher)->get('/grading/queue?status=pending&course='.$course->id.'&page=2')
            ->assertInertia(fn (Assert $p) => $p->has('submissions.data', 1)
                ->where('submissions.prev_page_url', fn ($url) => str_contains($url, 'status=pending') && str_contains($url, 'course='.$course->id)));
    }
}
