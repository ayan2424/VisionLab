<?php

namespace App\Jobs;

use App\Models\AiChatSession;
use App\Models\Workspace;
use App\Services\AiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ExecutePlanJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $sessionId) {}

    public function handle(AiService $ai): void
    {
        $session = AiChatSession::findOrFail($this->sessionId);
        $data = $session->context_metadata;
        if (($data['status'] ?? null) !== 'queued') {
            return;
        }
        $lab = Workspace::findOrFail($session->workspace_id);
        $data['status'] = 'running';
        $session->update(['context_metadata' => $data]);
        if (!$lab->permitsAi() || !$session->user?->can('writeFiles', $lab) || $session->user->status !== 'active') {
            $this->failed();
            return;
        }
        $response = $ai->collectCompletion($ai->handleChatCompletion($lab, [[
            'role' => 'user', 'content' => "Follow this approved plan. Propose edits for human review.\n".$data['plan'],
        ]], 'AGENT', false, $session->user_id, config('visionlab.ai.model'), $session));
        $data['status'] = isset($response['error']) ? 'failed' : 'completed';
        $data['result'] = $response['error']['message'] ?? $response['choices'][0]['message']['content'];
        $session->update(['context_metadata' => $data]);
    }

    public function failed(?\Throwable $error = null): void
    {
        $session = AiChatSession::find($this->sessionId);
        if ($session) {
            $session->update(['context_metadata' => array_merge($session->context_metadata, ['status' => 'failed'])]);
        }
    }
}
