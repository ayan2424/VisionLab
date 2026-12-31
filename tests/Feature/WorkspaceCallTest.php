<?php

namespace Tests\Feature;

use App\Events\WorkspaceCallChanged;
use App\Jobs\ProcessRecordingJob;
use App\Models\{Assignment, Recording, SystemConfig, User, Workspace};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event, Storage};
use Tests\TestCase;

class WorkspaceCallTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_authorized_users_can_open_one_shared_room_while_enabled(): void
    {
        config(['visionlab.jitsi' => ['domain' => 'meet.example.test', 'app_id' => 'lab', 'jwt_secret' => str_repeat('z', 32)]]);
        Event::fake([WorkspaceCallChanged::class]);
        $workspace = Workspace::factory()->create();
        $url = '/workspace/'.$workspace->slug.'/video';
        $this->actingAs($workspace->owner)->postJson($url.'/start')->assertForbidden();
        SystemConfig::setVal('flag_video_calls_enabled', true, 'boolean');
        $this->actingAs(User::factory()->student()->create())->postJson($url.'/start')->assertForbidden();
        $first = $this->actingAs($workspace->owner)->postJson($url.'/start')->assertOk()->json();
        $this->assertCount(3, explode('.', $first['jwt']));
        $this->actingAs($workspace->course->instructor)->postJson('/api'.$url.'/start')
            ->assertOk()->assertJsonPath('room_name', $first['room_name']);
        Event::assertDispatchedTimes(WorkspaceCallChanged::class, 1);
        $this->postJson($url.'/end', ['room_name' => $first['room_name']])->assertOk();
        $this->getJson($url.'/status')->assertJsonPath('room_name', null);
        $workspace->update(['assignment_id' => Assignment::factory()->create(['mode' => 'exam'])->id]);
        $this->postJson($url.'/start')->assertForbidden();
    }

    public function test_private_import_requires_admin_review_before_workspace_playback(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Storage::fake('local');
        $workspace = Workspace::factory()->create();
        $room = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\DB::table('workspace_calls')->insert([
            'room' => $room, 'workspace_id' => $workspace->id, 'starter_id' => $workspace->student_id,
            'created_at' => now()->subMinute(), 'expires_at' => now(), 'ended_at' => now(),
        ]);
        $this->artisan('recordings:import', ['room' => $room, 'file' => base_path('tests/Fixtures/screen.mp4')])->assertSuccessful();
        $recording = Recording::sole();
        $this->assertSame('pending_approval', $recording->status);
        $play = '/recordings/'.$recording->id.'/playback';
        $review = '/admin/recordings/'.$recording->id;
        $this->actingAs($workspace->owner)->get($play)->assertNotFound();
        $this->post($review, ['status' => 'approved'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get($play)->assertOk();
        $this->post($review, ['status' => 'approved'])->assertRedirect();
        $this->assertSame(1, $recording->auditLogs()->count());
        $this->actingAs($workspace->owner)->get($play)->assertOk();
        $this->actingAs(User::factory()->student()->create())->get($play)->assertForbidden();
    }

    public function test_an_absent_recording_never_advances_to_approval(): void
    {
        Storage::fake('local');
        $recording = Recording::create(['room_slug' => 'test', 'user_id' => User::factory()->create()->id, 'status' => 'processing']);
        try {
            (new ProcessRecordingJob($recording->id))->handle();
            $this->fail('Missing file accepted');
        } catch (\RuntimeException) {
            $this->assertSame('processing', $recording->refresh()->status);
        }
    }
}
