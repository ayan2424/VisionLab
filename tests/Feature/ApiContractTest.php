<?php

namespace Tests\Feature;

use App\Support\ApiContract;
use Tests\TestCase;

class ApiContractTest extends TestCase
{
    public function test_documented_endpoints_are_registered(): void
    {
        $contract = ApiContract::export();
        $this->assertSame($contract, file_get_contents(public_path('api-docs/openapi.yaml')));
        $paths = json_decode($contract, true)['paths'];
        foreach (['/up', '/healthz', '/api/health', '/api/workspace/{workspace}/video/start', '/api/ai/patches/execute-plan'] as $uri) {
            $this->assertArrayHasKey($uri, $paths);
        }
        $this->assertArrayNotHasKey('/api/healthz', $paths);
    }
}
