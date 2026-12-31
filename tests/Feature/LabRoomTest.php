<?php

namespace Tests\Feature;

use App\Models\{Course, SystemConfig, User, Workspace};
use App\Services\CodeServerManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LabRoomTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_room_scopes_course_and_never_invents_seats(): void
    {
        $manager = $this->mock(CodeServerManager::class);
        $teacher = User::factory()->instructor()->create();
        $this->actingAs($teacher)->getJson('/lab-room')->assertJsonCount(0, 'seats');
        $course = Course::factory()->create(['instructor_id' => $teacher->id]);
        $lab = Workspace::factory()->running()->create(['course_id' => $course->id]);
        Workspace::factory()->running()->create();
        Workspace::factory()->stopped()->create(['course_id' => $course->id]);
        $manager->shouldReceive('getStatus')->twice()->andReturn(['running' => true], ['running' => false]);
        $manager->shouldReceive('getStats')->once()->andReturn(['CPUPerc' => '7.12%', 'MemUsage' => '42 MiB']);
        $this->getJson('/lab-room')->assertOk()->assertJsonCount(1, 'seats')
            ->assertJsonPath('seats.0.studentName', $lab->owner->name)
            ->assertJsonPath('seats.0.cpu', '7.12%')->assertJsonMissingPath('seats.0.token');
        $this->getJson('/lab-room')->assertJsonCount(0, 'seats')->assertJsonPath('offline', 1);
        $this->actingAs($lab->owner)->getJson('/lab-room')->assertForbidden();
    }

    public function test_questions_use_measurements_and_provider_response_without_student_identifiers(): void
    {
        $manager = $this->mock(CodeServerManager::class);
        $teacher = User::factory()->instructor()->create();
        $lab = Workspace::factory()->running()->create(['course_id' => Course::factory()->create(['instructor_id' => $teacher->id])->id]);
        $url = '/lab-room/'.$lab->slug.'/ask';
        $question = ['question' => 'How is CPU usage?'];
        $this->actingAs(User::factory()->instructor()->create())->postJson($url, $question)->assertNotFound();
        config(['visionlab.ai.api_key' => '']);
        $this->actingAs($teacher)->postJson($url, $question)->assertStatus(503);
        config(['visionlab.ai.api_key' => 'testing']);
        $manager->shouldReceive('getStatus')->once()->andReturn(['running' => true]);
        $manager->shouldReceive('getStats')->once()->andReturn(['CPUPerc' => '31.21%']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Provider reply']]])]);
        $this->postJson($url, $question)->assertOk()->assertJsonPath('reply', 'Provider reply');
        Http::assertSent(fn ($r) => str_contains($r->body(), '31.21%') && str_contains($r->body(), 'How is CPU usage?')
            && !str_contains($r->body(), $lab->owner->name));
        SystemConfig::setVal('flag_ai_enabled', false, 'boolean');
        $this->postJson($url, $question)->assertForbidden();
        Http::assertSentCount(1);
    }
}
