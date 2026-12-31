<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiPendingPatch;
use App\Models\Workspace;
use App\Services\AiSandbox;
use App\Services\AiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AiController extends Controller
{
    private AiService $aiService;
    private AiSandbox $aiSandbox;

    public function __construct(AiService $aiService, AiSandbox $aiSandbox)
    {
        $this->aiService = $aiService;
        $this->aiSandbox = $aiSandbox;
    }

    /**
     * Resolve a workspace by numeric ID (with optional ws- prefix) or slug.
     */
    private function resolveWorkspace(?string $identifier): ?Workspace
    {
        if ($identifier === null || trim($identifier) === '') {
            return null;
        }

        $trimmed = trim($identifier);
        $stripped = str_starts_with($trimmed, 'ws-') ? substr($trimmed, 3) : $trimmed;

        if (ctype_digit($stripped)) {
            $workspace = Workspace::find((int) $stripped);
            if ($workspace !== null) {
                return $workspace;
            }
        }

        return Workspace::where('slug', $trimmed)->first();
    }

    /**
     * OpenAI-compatible completions endpoint for Continue.
     */
    public function chatCompletions(Request $request)
    {
        $workspaceHeader = $request->header('X-Workspace-Id');

        if ($workspaceHeader !== null && trim($workspaceHeader) !== '') {
            $workspace = $this->resolveWorkspace($workspaceHeader);
        } else {
            return response()->json(['error' => 'Specify a workspace.'], 422);
        }

        if (!$workspace) {
            return response()->json(['error' => 'Workspace not found'], 404);
        }

        $this->authorize('access', $workspace);

        abort_unless($workspace->permitsAi(), 403);
        if (!config('visionlab.ai.api_key') && !env('ANTHROPIC_API_KEY')) {
            return response()->json(['error' => ['message' => 'AI provider is not configured.']], 503);
        }

        $request->validate([
            'messages' => 'required|array|min:1|max:80',
            'messages.*.role' => 'required|in:user,assistant,system',
            'messages.*.content' => 'required|string|max:64000',
            'stream' => 'sometimes|boolean',
        ]);
        $messages = $request->input('messages');
        $stream = $request->input('stream', true);
        $mode = $request->header('X-Ai-Mode', 'AGENT'); // CHAT, PLAN, AGENT
        abort_unless(in_array($mode, ['AGENT', 'CHAT', 'PLAN'], true), 422);
        $requestedModel = config('visionlab.ai.model');
        abort_if($request->filled('model') && $request->input('model') !== $requestedModel, 422, 'Unknown provider model.');

        if ($stream) {
            $response = new StreamedResponse(function () use ($workspace, $messages, $mode, $requestedModel) {
                if (!app()->runningUnitTests() && ob_get_level() > 0) {
                    ob_end_clean();
                }

                foreach ($this->aiService->handleChatCompletion($workspace, $messages, $mode, true, Auth::id(), $requestedModel) as $chunk) {
                    echo $chunk;
                    if (!app()->runningUnitTests()) {
                        flush();
                    }
                }
            });

            $response->headers->set('Content-Type', 'text/event-stream');
            $response->headers->set('Cache-Control', 'no-cache');
            $response->headers->set('Connection', 'keep-alive');
            $response->headers->set('X-Accel-Buffering', 'no');

            return $response;
        }

        $response = $this->aiService->collectCompletion(
            $this->aiService->handleChatCompletion($workspace, $messages, $mode, false, Auth::id(), $requestedModel)
        );
        return response()->json($response, isset($response['error'])
            ? (str_contains($response['error']['message'], 'limit') ? 429 : 502) : 200);
    }

    /**
     * Get pending patches for an authorized workspace.
     */
    public function pendingPatches(Request $request)
    {
        $workspaceId = $request->query('workspace_id');
        if (!$workspaceId) {
            return response()->json(['error' => 'workspace_id is required'], 400);
        }

        $workspace = $this->resolveWorkspace((string) $workspaceId);
        if (!$workspace) {
            return response()->json(['error' => 'Workspace not found'], 404);
        }

        $this->authorize('view', $workspace);

        $patches = AiPendingPatch::where('workspace_id', $workspace->id)
            ->where('status', 'pending')
            ->get();

        return response()->json($patches);
    }

    /**
     * Approve a proposed patch.
     */
    public function approvePatch(Request $request, AiPendingPatch $patch)
    {
        $workspace = $patch->workspace;
        if (!$workspace) {
            return response()->json(['error' => 'Workspace not found'], 404);
        }

        $this->authorize('writeFiles', $workspace);

        if ($patch->status !== 'pending') {
            return response()->json(['message' => 'Patch is no longer pending.'], 400);
        }

        abort_unless($workspace->permitsAi(), 403);
        $success = $this->aiSandbox->applyPatch($patch);

        if ($success) {
            return response()->json(['message' => 'Patch applied successfully.']);
        }

        return response()->json(['message' => 'The file or review has changed. Refresh and review again.'], 409);
    }

    /**
     * Reject a proposed patch.
     */
    public function rejectPatch(Request $request, AiPendingPatch $patch)
    {
        $workspace = $patch->workspace;
        if (!$workspace) {
            return response()->json(['error' => 'Workspace not found'], 404);
        }

        $this->authorize('writeFiles', $workspace);

        if ($patch->status !== 'pending') {
            return response()->json(['message' => 'Patch is no longer pending.'], 400);
        }

        $changed = AiPendingPatch::whereKey($patch->id)->where('status', 'pending')->update([
            'status' => 'rejected',
            'reviewer_id' => Auth::id(),
            'reviewed_at' => now(),
        ]);

        abort_unless($changed, 409);
        return response()->json(['message' => 'Patch rejected.']);
    }

    /**
     * Background execution of an AI Plan.
     */
    public function executePlan(Request $request)
    {
        $workspaceId = $request->input('workspaceId') ?? $request->header('X-Workspace-Id');

        if ($workspaceId !== null && trim((string) $workspaceId) !== '') {
            $workspace = $this->resolveWorkspace((string) $workspaceId);
        } else {
            return response()->json(['error' => 'Specify a workspace.'], 422);
        }

        if (!$workspace) {
            return response()->json(['error' => 'Workspace not found'], 404);
        }

        $this->authorize('writeFiles', $workspace);

        abort_unless($workspace->permitsAi(), 403);
        $data = $request->validate(['plan' => 'required|string|max:24000', 'approved' => 'accepted']);
        abort_unless(config('visionlab.ai.api_key'), 503, 'AI provider unavailable.');
        $session = \App\Models\AiChatSession::create([
            'user_id' => Auth::id(), 'workspace_id' => $workspace->id, 'workspace_ref' => 'ws-'.$workspace->id,
            'mode' => 'AGENT', 'title' => 'Approved plan',
            'context_metadata' => ['plan' => $data['plan'], 'status' => 'queued', 'approved_at' => now()->toIso8601String()],
        ]);
        \App\Jobs\ExecutePlanJob::dispatch($session->id);
        return $this->planStatus($session->refresh());
    }

    public function planStatus(\App\Models\AiChatSession $session)
    {
        abort_unless($session->user_id === Auth::id() && isset($session->context_metadata['plan']), 404);
        $this->authorize('writeFiles', Workspace::findOrFail($session->workspace_id));
        $status = $session->context_metadata['status'];
        return response()->json([
            'session_id' => $session->id, 'status' => $status,
            'result' => $session->context_metadata['result'] ?? null,
            'patch_ids' => AiPendingPatch::where('session_id', $session->id)->pluck('id'),
        ], in_array($status, ['queued', 'running'], true) ? 202 : 200);
    }
}
