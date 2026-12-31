<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class WebhookController extends Controller
{
    public function deploy(Request $request)
    {
        $runner = config('services.github.deploy_runner');
        if (!$runner) return response()->json(['message' => 'Automatic deployment is disabled.'], 503);
        $secret = config('services.github.webhook_secret');
        
        if (!$secret) {
            Log::warning('GitHub webhook secret not configured.');
            return response()->json(['error' => 'Secret not configured'], 500);
        }

        $signature = $request->header('X-Hub-Signature-256');
        
        if (!$signature) {
            return response()->json(['error' => 'Signature missing'], 400);
        }

        $payload = $request->getContent();
        $hash = 'sha256=' . hash_hmac('sha256', $payload, $secret);

        if (!hash_equals($hash, $signature)) {
            Log::warning('GitHub webhook signature mismatch.');
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        // Only deploy on push to main branch
        $branch = $request->input('ref');
        if ($branch !== 'refs/heads/main') {
            return response()->json(['message' => 'Ignoring push to non-main branch']);
        }

        $commit = $request->input('after');
        if ($request->header('X-GitHub-Event') !== 'push' || $request->input('repository.full_name') !== 'ayan2424/VisionLab'
            || !is_string($commit) || !preg_match('/^[a-f0-9]{40}$/D', $commit)) {
            return response()->json(['message' => 'Unexpected event or repository.'], 422);
        }
        if (!str_starts_with($runner, '/') || !is_file($runner) || !is_executable($runner)) {
            return response()->json(['message' => 'Release runner is unavailable.'], 503);
        }

        // The operator-owned runner must verify the approved commit and its pinned image digests.
        $lock = \Illuminate\Support\Facades\Cache::lock('release:deploy', 660);
        if (!$lock->get()) return response()->json(['message' => 'Deployment in progress.'], 409);
        try {
            if (\Illuminate\Support\Facades\Cache::has('release:done:'.$commit)) {
                return response()->json(['message' => 'Already deployed.']);
            }
            $process = new Process([$runner, $commit]);
            $process->setTimeout(600)->disableOutput();
            if ($process->run() !== 0) {
                return response()->json(['message' => 'Release runner failed.'], 502);
            }
            \Illuminate\Support\Facades\Cache::put('release:done:'.$commit, true, now()->addDays(30));
            return response()->json(['message' => 'Deployment completed.', 'commit' => $commit]);
        } catch (\Throwable $error) {
            report($error);
            return response()->json(['message' => 'Release runner interrupted.'], 502);
        } finally {
            $lock->release();
        }
    }
}
