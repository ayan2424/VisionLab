<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhook;
use App\Models\{User, Webhook};
use App\Notifications\AssignmentGradedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Queue};
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_only_returns_and_marks_the_owners_notifications(): void
    {
        $student = User::factory()->student()->create();
        $student->notify(new AssignmentGradedNotification('Lab', 'Class', 18, 20, 25));
        $url = '/inbox/'.$student->notifications()->sole()->id.'/read';
        $this->actingAs(User::factory()->student()->create())->postJson($url)->assertNotFound();
        $this->actingAs($student)->getJson('/inbox')->assertJsonPath('items.0.data.max_points', 20)->assertJsonPath('count', 1);
        $this->postJson($url)->assertNoContent();
        $this->getJson('/inbox')->assertJsonPath('count', 0);
    }

    public function test_only_selected_webhook_events_are_signed_and_dispatched_once(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response('', 204)]);
        Webhook::create(['url' => 'https://93.184.216.34/events', 'events' => ['user.suspended'],
            'secret' => 'test-only', 'is_active' => true]);
        $student = User::factory()->student()->create(['status' => 'active']);
        $student->update(['status' => 'suspended']);
        Queue::assertPushed(DeliverWebhook::class, 1);
        $item = DB::table('webhook_deliveries')->sole();
        $job = new DeliverWebhook($item->id);
        $job->handle();
        $job->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->hasHeader('X-VisionLab-Signature', 'sha256='.hash_hmac('sha256', $r->body(), 'test-only')));
        $this->assertDatabaseHas('webhook_deliveries', ['status' => 'delivered', 'attempts' => 1, 'response_code' => 204]);
    }

    public function test_subscriptions_are_validated_and_can_be_revoked(): void
    {
        $user = User::factory()->student()->create();
        $url = '/push-subscriptions';
        $body = ['endpoint' => 'https://example.test/push', 'keys' => [
            'p256dh' => 'B'.str_repeat('a', 86), 'auth' => str_repeat('b', 22),
        ]];
        $this->actingAs($user)->postJson($url, $body)->assertUnprocessable();
        $body['endpoint'] = 'https://fcm.googleapis.com/fcm/send/example';
        $this->postJson($url, $body)->assertOk();
        $this->assertSame($body['keys']['p256dh'], $user->routeNotificationForWebPush()->sole()->public_key);
        $this->deleteJson($url, $body)->assertNoContent();
        $this->assertCount(0, $user->routeNotificationForWebPush());
    }

    public function test_deployment_is_opt_in_and_does_not_claim_success_with_a_missing_runner(): void
    {
        $path = '/api/webhook/deploy';
        config(['services.github.deploy_runner' => null]);
        $this->postJson($path)->assertStatus(503);
        config(['services.github.deploy_runner' => '/nonexistent/runner', 'services.github.webhook_secret' => 'example']);
        $event = ['repository' => ['full_name' => 'ayan2424/VisionLab'], 'ref' => 'refs/heads/main', 'after' => str_repeat('a', 40)];
        $this->postJson($path, $event, ['X-Hub-Signature-256' => 'invalid'])->assertForbidden();
        $this->postJson($path, $event, ['X-GitHub-Event' => 'push',
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($event), 'example')])->assertStatus(503);
    }

    public function test_public_app_shell_links_to_the_installable_manifest(): void
    {
        $this->get('/')->assertSee('rel="manifest"', false);
        $this->assertFileExists(public_path('serviceworker.js'));
    }
}
