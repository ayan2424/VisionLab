<?php

namespace Tests\Feature;

use App\Models\SystemConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReactFrontendTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_document_mounts_react_and_encodes_initial_props(): void
    {
        $name = 'Test "A" & <sample>';
        $user = User::factory()->student()->create(['name' => $name]);
        $response = $this->actingAs($user)->get('/dashboard')->assertOk();

        $response->assertSee('id="app" data-page="', false)
            ->assertSee('name="csrf-token"', false)
            ->assertDontSee($name, false);

        $this->assertSame(1, preg_match('/data-page="([^"]+)"/', $response->getContent(), $match));
        $page = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($name, $page['props']['auth']['user']['name']);
    }

    public function test_unmatched_web_route_renders_a_react_page_and_keeps_404(): void
    {
        $this->get('/missing-campus-page')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 404));
        $this->get('/missing-campus-page', ['X-Inertia' => 'true'])
            ->assertNotFound()->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'Error')->assertJsonPath('props.status', 404);
    }

    public function test_web_errors_keep_status_and_headers_without_rendering_exception_details(): void
    {
        foreach ([403, 419, 429, 500, 503] as $status) {
            Route::get("/test-status-{$status}", fn () => abort($status, 'Internal exception detail', ['Retry-After' => '90']));
            $this->get("/test-status-{$status}")
                ->assertStatus($status)->assertHeader('Retry-After', '90')
                ->assertDontSee('Internal exception detail')
                ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', $status));
        }
    }

    public function test_maintenance_uses_react_for_web_and_json_for_programmatic_clients(): void
    {
        SystemConfig::setVal('maintenance_mode', true, 'boolean');
        $this->get('/')->assertStatus(503)
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 503));
        $this->getJson('/')->assertStatus(503)->assertJsonStructure(['message']);
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));
        $this->actingAs(User::factory()->admin()->create())->get('/')->assertOk();
    }

    public function test_health_and_api_requests_keep_machine_readable_responses(): void
    {
        $this->get('/up')->assertOk()->assertJsonPath('status', 'ok');
        $this->getJson('/api/nonexistent')->assertNotFound()->assertJsonStructure(['message']);
    }
}
