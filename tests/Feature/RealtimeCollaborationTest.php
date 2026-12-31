<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RealtimeCollaborationTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_uses_verified_identity_and_scoped_catch_up(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\ChatMessageSent::class]);
        $workspace = Workspace::factory()->create();
        $url = '/workspace/'.$workspace->slug.'/chat';
        $id = $this->actingAs($workspace->owner)->postJson($url, ['message' => 'First', 'user_id' => 0])
            ->assertCreated()->json('id');
        $this->postJson($url, ['message' => 'Second'])->assertCreated();
        $this->actingAs($workspace->course->instructor)->getJson('/api'.$url.'?after='.$id)
            ->assertJsonCount(1)->assertJsonPath('0.message', 'Second')->assertJsonPath('0.user_name', $workspace->owner->name);
        $this->actingAs(User::factory()->student()->create())->getJson($url)->assertForbidden();
        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\ChatMessageSent::class, 2);
        $workspace->update(['assignment_id' => \App\Models\Assignment::factory()->create(['mode' => 'exam'])->id]);
        $this->actingAs($workspace->owner)->postJson($url, ['message' => 'Blocked'])->assertForbidden();
    }

    public function test_user_can_auth_reverb_presence_channel()
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => '1234567890abcdef1234',
            'broadcasting.connections.pusher.secret' => '1234567890abcdef1234',
            'broadcasting.connections.pusher.app_id' => '12345',
        ]);

        $owner = User::factory()->student()->create();
        $intruder = User::factory()->student()->create();
        $workspace = Workspace::factory()->create(['student_id' => $owner->id]);

        $response = $this->actingAs($owner)->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-workspace.' . $workspace->id,
            'socket_id' => '12345.67890',
        ]);

        $response->assertStatus(200)
                 ->assertJsonStructure(['auth', 'channel_data']);

        $denied = $this->actingAs($intruder)->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-workspace.' . $workspace->id,
            'socket_id' => '12345.67890',
        ]);

        $denied->assertStatus(403);
    }
}
