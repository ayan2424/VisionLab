<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class HealthController extends Controller
{
    public function liveness(): JsonResponse
    {
        try {
            event(new DiagnosingHealth());

            return response()->json(['status' => 'ok']);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['status' => 'unavailable'], 500);
        }
    }

    /**
     * Perform 6 dependency probes for production observability.
     * Returns machine-readable JSON — used by uptime monitors & /healthz endpoint.
     */
    public function check(): JsonResponse
    {
        [$checks, $status] = $this->runProbes();

        $httpCode = $status === 'operational' ? 200 : 503;

        return response()->json([
            'status'    => $status,
            'database'  => $checks['database'] ? 'connected' : 'error',
            'timestamp' => now()->toIso8601String(),
            'checks'    => $checks,
        ], $httpCode)->header('Cache-Control', 'no-store');
    }

    /**
     * Returns the human-readable system status page.
     * Uses the same 6 probes as check() and renders via Inertia React.
     */
    public function status(): Response
    {
        [$checks, $status] = $this->runProbes();

        return Inertia::render('Admin/Status', compact('checks', 'status'));
    }

    /**
     * Shared probe runner — performs all 6 infrastructure checks.
     * Isolated here to prevent duplication between JSON & Blade responses.
     *
     * @return array{0: array<string, bool>, 1: string}
     */
    private function runProbes(): array
    {
        $checks = [
            'database'    => false,
            'redis'       => false,
            'reverb'      => false,
            'storage'     => false,
            'ai_config'   => false,
            'jitsi_config'=> false,
        ];

        try {
            $checks['database'] = DB::selectOne('select 1 as ok')->ok == 1;
        } catch (\Throwable) {}

        try {
            $checks['redis'] = (bool) Redis::connection()->ping();
        } catch (\Throwable) {}

        try {
            $options = config('broadcasting.connections.reverb.options');
            if (config('broadcasting.default') === 'reverb' && !empty($options['host'])) {
                $url = sprintf('%s://%s:%d/up', $options['scheme'], $options['host'], $options['port']);
                $response = Http::timeout(2)->connectTimeout(1)->withoutRedirecting()->get($url);
                $checks['reverb'] = $response->ok() && $response->json('health') === 'OK';
            }
        } catch (\Throwable) {}

        try {
            $disk = Storage::disk('local');
            $path = '.health-'.bin2hex(random_bytes(8));
            if ($disk->put($path, 'ok')) {
                try {
                    $checks['storage'] = $disk->get($path) === 'ok';
                } finally {
                    if (!$disk->delete($path)) $checks['storage'] = false;
                }
            }
        } catch (\Throwable) {
            $checks['storage'] = false;
        }

        $checks['ai_config'] = filled(config('visionlab.ai.provider')) && filled(config('visionlab.ai.api_key'));
        $checks['jitsi_config'] = filled(config('visionlab.jitsi.domain')) && filled(config('visionlab.jitsi.app_id'))
            && filled(config('visionlab.jitsi.jwt_secret'));
        $required = ['database', 'redis', 'storage'];
        if (config('broadcasting.default') === 'reverb') $required[] = 'reverb';
        $healthy = !in_array(false, array_intersect_key($checks, array_flip($required)), true);

        return [$checks, $healthy ? 'operational' : 'degraded'];
    }
}
