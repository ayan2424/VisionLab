<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceTemplate;
use App\Services\NixEnvironment;
use Database\Seeders\NixTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NixEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['visionlab.ide_engine' => 'vision-dev', 'visionlab.nix_volume' => 'vision_test']);
        $this->seed(NixTemplateSeeder::class);
    }

    public function test_seeding_preserves_staff_changes_and_profiles_are_read_only(): void
    {
        $templates = WorkspaceTemplate::where('name', 'like', 'vision.dev · %');
        $templates->firstOrFail()->update(['is_active' => false]);
        $this->seed(NixTemplateSeeder::class);
        $this->assertSame(6, $templates->count());
        $this->assertSame(5, $templates->where('is_active', true)->count());
        foreach (NixEnvironment::templates() as $recipe) {
            $env = NixEnvironment::describe($recipe['language'], new WorkspaceTemplate($recipe));
            $this->assertContains('vision_test:/nix:ro', NixEnvironment::mount($env['profile']));
            $this->assertSame($recipe['start_command'], $env['command']);
        }
        config(['visionlab.nix_volume' => '/host/path']);
        $this->expectException(\RuntimeException::class);
        NixEnvironment::mount('node');
    }

    public function test_students_and_staff_can_create_private_labs(): void
    {
        $template = WorkspaceTemplate::where('name', 'vision.dev · Python')->firstOrFail();
        foreach (['student', 'instructor', 'admin'] as $role) {
            $owner = User::factory()->$role()->create();
            $this->actingAs($owner)->post('/workspace', [
                'name' => "Python $role", 'template_id' => $template->id,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $lab = Workspace::where('student_id', $owner->id)->sole();
            $this->assertSame('python', $lab->language);
            $this->assertTrue($owner->can('manage', $lab));
            $this->assertFalse(User::factory()->instructor()->create()->can('view', $lab));
        }
    }

    public function test_unbuilt_inputs_are_not_treated_as_prebuilt_tools(): void
    {
        $template = WorkspaceTemplate::where('name', 'vision.dev · Node.js')->firstOrFail();
        $this->actingAs(User::factory()->student()->create());
        foreach (['git_url', 'nix_config', 'bootstrap_script'] as $field) {
            $template->update([$field => 'custom']);
            $this->post('/workspace', ['name' => 'Lab', 'template_id' => $template->id])
                ->assertSessionHasErrors('template_id');
            $template->update([$field => null]);
        }
        $this->assertDatabaseCount('workspaces', 0);
    }
}
