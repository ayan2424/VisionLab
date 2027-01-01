<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortfolioPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_publication_is_explicit_selective_and_revocable(): void
    {
        $student = User::factory()->create(['student_id' => 'ACADEMIC-PRIVATE', 'phone' => 'PRIVATE-CONTACT']);
        $project = Workspace::factory()->create(['student_id' => $student->id, 'name' => 'Sorting example']);
        $this->get('/u/ACADEMIC-PRIVATE')->assertNotFound();
        $this->actingAs($student)->put('/profile/portfolio', ['published' => true, 'projects' => [$project->id]])->assertSessionHasNoErrors();
        $url = '/u/'.$student->fresh()->portfolio_key;
        auth()->logout();
        $page = $this->get($url)->assertOk()->assertSee('Sorting example')->assertDontSee('ACADEMIC-PRIVATE')->assertDontSee('PRIVATE-CONTACT')->assertDontSee($student->email)->assertDontSee($project->token);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->actingAs($student)->put('/profile/portfolio', ['published' => false])->assertRedirect();
        auth()->logout();
        $this->get($url)->assertNotFound();
    }

    public function test_other_students_projects_and_staff_publication_are_rejected(): void
    {
        $data = ['published' => true, 'projects' => [Workspace::factory()->create()->id]];
        $this->actingAs(User::factory()->create())->put('/profile/portfolio', $data)->assertSessionHasErrors('projects');
        $this->actingAs(User::factory()->admin()->create())->put('/profile/portfolio', $data)->assertForbidden();
    }
}
