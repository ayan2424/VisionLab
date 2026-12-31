<?php

namespace Tests\Feature;

use App\Models\{AiChatSession, User, Workspace};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['visionlab.ai.api_key' => 'test-only', 'visionlab.ai.daily_limit' => 2]);
        $student = User::factory()->student()->create(['status' => 'active']);
        $ws = Workspace::factory()->create(['student_id' => $student->id]);
        $this->actingAs($student)->withHeader('X-Workspace-Id', (string) $ws->id);
        $events = [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 5]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'first ']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'second']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]],
            ['type' => 'message_stop'],
        ];
        $body = collect($events)->map(fn ($event) => 'data: '.json_encode($event)."\n\n")->implode('');
        Http::fake(['api.anthropic.com/*' => fn () => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
    }

    public function test_stream_deltas_nonstream_response_and_exact_quota(): void
    {
        $url = route('api.ai.chat.completions');
        $messages = [['role' => 'user', 'content' => 'Explain the functions']];
        $text = $this->postJson($url, compact('messages'))->assertOk()->streamedContent();
        $this->assertStringContainsString('"content":"first "', $text);
        $this->assertStringContainsString('"content":"second"', $text);
        $this->assertStringEndsWith("data: [DONE]\n\n", $text);
        $payload = ['messages' => $messages, 'stream' => false];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('choices.0.message.content', 'first second');
        $this->postJson($url, $payload)->assertStatus(429);
        $this->assertDatabaseCount('ai_actions_log', 2);
        $this->assertEquals(14, AiChatSession::sum('token_total'));
        Http::assertSentCount(2);
    }

    public function test_approved_plan_reaches_the_worker_and_keeps_a_private_receipt(): void
    {
        $this->postJson(route('api.ai.patches.execute-plan'), ['plan' => 'Reorganize notes', 'approved' => true])
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('result', 'first second');
        Http::assertSent(fn ($request) => str_contains($request->body(), 'Reorganize notes'));
        $session = AiChatSession::sole();
        $this->getJson(route('api.ai.patches.plans.status', $session))->assertJsonPath('status', 'completed');
        $this->actingAs(User::factory()->student()->create())->getJson(route('api.ai.patches.plans.status', $session))->assertNotFound();
    }
}
