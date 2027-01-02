<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EditorAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_gateway_requires_current_authorized_session(): void
    {
        config(['visionlab.ide_gateway' => true]);
        $owner = User::factory()->create(['role' => 'student']);
        $workspace = Workspace::factory()->running()->create(['student_id' => $owner->id, 'port' => 9003]);

        $this->getJson('/editor-access/9003')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'student']))
            ->getJson('/editor-access/9003')->assertForbidden();
        $this->actingAs($owner)->getJson('/editor-access/9003')->assertOk()
            ->assertJsonPath('workspace', $workspace->id)
            ->assertJsonPath('slug', $workspace->slug)
            ->assertJsonStructure(['ai', 'video', 'environment'])
            ->assertJsonMissingPath('token');
        $workspace->update(['status' => 'stopped']);
        $this->getJson('/editor-access/9003')->assertNotFound();
    }

    public function test_gateway_must_be_enabled_and_only_serves_the_editor_port_range(): void
    {
        $owner = User::factory()->create(['role' => 'student']);
        $workspace = Workspace::factory()->running()->create(['student_id' => $owner->id, 'port' => 9003]);
        config(['visionlab.ide_gateway' => false]);
        $this->actingAs($owner)->getJson('/editor-access/9003')->assertNotFound();
        config(['visionlab.ide_gateway' => true]);
        $this->getJson('/editor-access/9004')->assertNotFound();
        $workspace->update(['port' => 10000]);
        $this->getJson('/editor-access/10000')->assertNotFound();
        $workspace->update(['port' => 9003, 'container_id' => null]);
        $this->getJson('/editor-access/9003')->assertNotFound();
    }

    public function test_editor_ai_uses_session_and_workspace_policy_before_accessing_provider(): void
    {
        config(['visionlab.ai.api_key' => null]);
        $owner = User::factory()->student()->create();
        $workspace = Workspace::factory()->running()->create(['student_id' => $owner->id]);
        $headers = ['X-Workspace-Id' => (string) $workspace->id];
        $messages = ['messages' => [['role' => 'user', 'content' => 'Explain the active file']], 'stream' => false];
        $reviews = '/editor-ai/pending?workspace_id='.$workspace->id;

        $this->getJson($reviews)->assertUnauthorized();
        $this->actingAs(User::factory()->student()->create());
        $this->getJson($reviews)->assertForbidden();
        $this->postJson('/editor-ai/chat', $messages, $headers)->assertForbidden();
        $this->actingAs($owner)->getJson($reviews)->assertOk()->assertExactJson([]);
        $this->postJson('/editor-ai/chat', $messages, $headers)
            ->assertStatus(503)->assertJsonPath('error.message', 'AI provider is not configured.');
    }
}
