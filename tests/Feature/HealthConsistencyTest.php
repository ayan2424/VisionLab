<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\{Redis, Http, Storage};
use Tests\TestCase;

class HealthConsistencyTest extends TestCase
{
    public function test_both_readiness_routes_require_the_configured_reverb_service(): void
    {
        Storage::fake('local');
        Redis::shouldReceive('connection->ping')->times(4)->andReturn(true);
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options' => [
            'host' => 'reverb.test', 'scheme' => 'http', 'port' => 8080,
        ], 'visionlab.jitsi.jwt_secret' => '']);
        Http::fake(['http://reverb.test:8080/up' => Http::sequence()
            ->pushStatus(503)->push(['health' => 'OK'])->pushStatus(503)->push(['health' => 'OK'])]);
        foreach (['/healthz', '/api/health'] as $path) {
            $this->getJson($path)->assertStatus(503)->assertJsonPath('checks.reverb', false)
                ->assertJsonPath('status', 'degraded');
            $this->getJson($path)->assertOk()->assertJsonPath('checks.reverb', true)
                ->assertJsonPath('checks.jitsi_config', false)->assertJsonPath('status', 'operational');
        }
        Storage::disk('local')->assertDirectoryEmpty('/');
    }
}
