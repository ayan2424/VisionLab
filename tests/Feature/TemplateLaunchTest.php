<?php

namespace Tests\Feature;

use App\Models\{User, WorkspaceTemplate};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TemplateLaunchTest extends TestCase
{
    use RefreshDatabase;

    public function test_template_marks_the_launch_task_as_manual_and_retains_card_preferences(): void
    {
        $template = new WorkspaceTemplate([
            'start_command' => 'python main.py',
            'ui_parameters' => json_encode(['icon' => 'python', 'theme' => 'light']),
        ]);
        $this->assertSame(['icon' => 'python', 'theme' => 'light'], $template->appearance());
        $task = $template->launchTask()['tasks'][0];
        $this->assertSame('python main.py', $task['command']);
        $this->assertArrayNotHasKey('runOptions', $task);
        $template->start_command = null;
        $this->assertNull($template->launchTask());
    }

    public function test_deactivated_template_cannot_be_launched_by_id(): void
    {
        $template = WorkspaceTemplate::create(['name' => 'Inactive', 'language' => 'python', 'is_active' => false]);
        $this->actingAs(User::factory()->student()->create())->postJson('/workspace', [
            'name' => 'Student project', 'template_id' => $template->id,
        ])->assertJsonValidationErrors('template_id');
    }
}
