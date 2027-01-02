<?php

namespace App\Http\Controllers;

use App\Models\AiPendingPatch;
use App\Models\Workspace;
use App\Services\CodeServerManager;
use App\Services\NixEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;

class WorkspaceController extends Controller
{
    private CodeServerManager $codeServerManager;

    public function __construct(CodeServerManager $codeServerManager)
    {
        $this->codeServerManager = $codeServerManager;
    }

    /** List all student workspaces */
    public function index(Request $request)
    {
        $user = Auth::user();
        
        $workspaces = Workspace::where('student_id', $user->id)
            ->where('status', '!=', 'archived')
            ->orderBy('created_at', 'desc')
            ->get();
            
        $quota = \App\Models\WorkspaceQuota::resolveFor($user->id);

        return Inertia::render('Workspace/Index', [
            'workspaces' => $workspaces,
            'quota'      => $quota,
        ]);
    }

    /** Show workspace creation form */
    public function create()
    {
        $this->authorize('create', Workspace::class);
        $templates = \App\Models\WorkspaceTemplate::where('is_active', true)->get();

        return Inertia::render('Workspace/Create', [
            'managed' => NixEnvironment::enabled(),
            'templates' => $templates->map(fn ($template) => [
                'environment' => NixEnvironment::enabled() ? NixEnvironment::describe($template->language, $template) : null,
                ...$template->only('id', 'name', 'description', 'language'),
                'appearance' => $template->appearance(),
                'hasTask' => $template->launchTask() !== null,
            ]),
        ]);
    }

    /** Create personal workspace */
    public function store(Request $request)
    {
        $this->authorize('create', Workspace::class);
        $request->validate([
            'name'        => 'required|string|max:100|regex:/^[a-zA-Z0-9\-_ ]+$/',
            'template_id' => 'required|exists:workspace_templates,id,is_active,1',
        ]);

        $user = Auth::user();
        
        // Enforce Workspace Limits
        $quota = \App\Models\WorkspaceQuota::resolveFor($user->id);
        $activeWorkspacesCount = Workspace::where('student_id', $user->id)
            ->where('status', '!=', 'archived')
            ->count();
            
        if ($activeWorkspacesCount >= $quota->max_workspaces) {
            return redirect()->back()->with('error', "You have reached your limit of {$quota->max_workspaces} active workspaces. Please delete an existing workspace to create a new one.");
        }

        $template = \App\Models\WorkspaceTemplate::where('is_active', true)->findOrFail($request->template_id);
        if (NixEnvironment::enabled() && !NixEnvironment::describe($template->language, $template)) {
            return back()->withErrors(['template_id' => 'This template requires a separate environment build. Choose a ready profile.']);
        }

        $workspace = Workspace::create([
            'student_id'  => $user->id,
            'name'        => trim($request->name),
            'course_id'   => null,
            'language'    => $template->language,
            'template_id' => $template->id,
            'port'        => null,
            'token'       => Str::random(64),
            'status'      => 'pending',
        ]);

        return redirect()->route('workspace.show', $workspace->slug)->with('success', 'Workspace provisioning started! Connecting to IDE...');
    }

    /** Named workspace by ID */
    public function show(Request $request, Workspace $workspace)
    {
        $this->authorize('view', $workspace);
        $user = $request->user();

        return Inertia::render('Workspace/Ide', [
            'workspace'          => $workspace->fresh(),
            'workspaceName'      => $workspace->name,
            'roomSlug'           => 'ws-' . $workspace->id,
            'nativeStudio'       => config('visionlab.ide_engine') === 'vision-dev' && config('visionlab.ide_gateway'),
            'videoEnabled'       => WorkspaceCallController::enabled($workspace),
            'reverbConfig'       => self::reverbConfig(),
            'vscodeUrl'          => null,
            'needsBoot'          => true,
            'isAssignmentLocked' => $workspace->assignment ? (bool) $workspace->assignment->is_locked : false,
        ]);
    }

    /** Start a workspace container */
    public function start(Workspace $workspace): JsonResponse
    {
        $this->authorize('access', $workspace);

        // Extend execution time to 10 minutes to allow heavy Nix bootstrap scripts to complete
        set_time_limit(600);

        $result = $this->codeServerManager->bootVerified($workspace);

        if (!$result) {
            return response()->json(['status' => 'error', 'message' => 'The IDE is unavailable. Check the workspace runtime and retry.'], 503);
        }

        // Gamification & Analytics Hooks
        $user = \Illuminate\Support\Facades\Auth::user();
        if ($result['new_session'] && $user && $user->isStudent()) {
            \App\Models\AnalyticsEvent::track('workspace_started', [], $user->id, 'workspace', $workspace->id);
            if (class_exists(\App\Services\GamificationService::class)) {
                // Award minimal XP for activity (encourages usage without major inflation)
                \App\Services\GamificationService::awardXpAndEvaluate($user, 2, 'Launched Workspace: ' . $workspace->name, $workspace);
            }
        }

        if (config('visionlab.ide_gateway')) {
            return response()->json(['status' => 'running', 'url' => $result['url'], 'port' => $result['port']]);
        }

        // Send authentication cookie along with the response headers
        $cookiePath = str_starts_with($result['url'], '/ide/') 
            ? '/ide/' . $result['port'] 
            : '/';
            
        $cookie = cookie('key', $result['token'], 525600, $cookiePath);

        return response()->json([
            'status' => 'running',
            'url'    => $result['url'],
            'port'   => $result['port'],
        ])->cookie($cookie);
    }

    /** Authorize editor HTTP requests and WebSocket upgrades against the current portal session. */
    public function editorAccess(int $port): JsonResponse
    {
        abort_unless(config('visionlab.ide_gateway') && $port >= 9000 && $port <= 9999, 404);
        $workspace = Workspace::where('port', $port)->where('status', 'running')->whereNotNull('container_id')->firstOrFail();
        $this->authorize('access', $workspace);

        return response()->json([
            'workspace' => $workspace->id,
            'slug' => $workspace->slug,
            'ai' => $workspace->permitsAi() && filled(config('visionlab.ai.api_key')),
            'video' => WorkspaceCallController::enabled($workspace),
            'environment' => $workspace->quota_data['environment'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Ping workspace status */
    public function ping(Workspace $workspace): JsonResponse
    {
        $this->authorize('access', $workspace);
        
        $isReady = $this->codeServerManager->isWorkspaceReady($workspace);
        
        \Log::info("Ping workspace {$workspace->id}: ready={$isReady}, port={$workspace->port}, docker=".$this->codeServerManager->isDockerAvailable());
        
        return response()->json(['ready' => $isReady]);
    }

    /** Stop a workspace container */
    public function stop(Workspace $workspace): JsonResponse
    {
        $this->authorize('manage', $workspace);

        if (!$this->codeServerManager->stopWorkspace($workspace)) {
            return response()->json(['status' => 'error', 'message' => 'The lab could not be stopped.'], 503);
        }
        return response()->json(['status' => 'stopped']);
    }

    /** Destroy a workspace container and its persistent storage */
    public function destroy(Workspace $workspace)
    {
        $this->authorize('manage', $workspace);

        if (!$this->codeServerManager->deleteWorkspace($workspace)) {
            return back()->withErrors(['workspace' => 'Storage cleanup failed. The lab is retained for retry.']);
        }
        $workspace->delete();

        return redirect()->route('workspace.index')->with('success', 'Workspace and its files have been permanently deleted.');
    }

    /** Restart a workspace container */
    public function restart(Workspace $workspace): JsonResponse
    {
        $this->authorize('manage', $workspace);
        return $this->reboot($workspace);
    }

    /** Show the environment rebuild preloader page */
    public function rebuildView(Workspace $workspace)
    {
        $this->authorize('access', $workspace);
        return Inertia::render('Workspace/Action', ['workspace' => $workspace, 'mode' => 'rebuild']);
    }

    /** Process the rebuild request safely */
    public function processRebuild(Workspace $workspace): JsonResponse
    {
        $this->authorize('manage', $workspace);
        return $this->reboot($workspace);
    }

    /** Show the environment restart preloader page */
    public function restartView(Workspace $workspace)
    {
        $this->authorize('access', $workspace);
        return Inertia::render('Workspace/Action', ['workspace' => $workspace, 'mode' => 'restart']);
    }

    /** Process the restart request safely */
    public function processRestart(Workspace $workspace): JsonResponse
    {
        $this->authorize('manage', $workspace);
        return $this->reboot($workspace);
    }

    private function reboot(Workspace $workspace): JsonResponse
    {
        set_time_limit(600);
        if (!$this->codeServerManager->bootVerified($workspace, true)) {
            return response()->json(['status' => 'error', 'message' => 'The IDE did not become ready.'], 503);
        }
        return response()->json(['status' => 'running']);
    }

    public function heartbeat(Workspace $workspace): JsonResponse
    {
        $this->authorize('manage', $workspace);
        $active = $workspace->isRunning() && $this->codeServerManager->heartbeat($workspace);
        return response()->json(['active' => $active], $active ? 200 : 409);
    }

    /** Get workspace status */
    public function status(Workspace $workspace): JsonResponse
    {
        $this->authorize('view', $workspace);

        $status = $this->codeServerManager->getStatus($workspace);
        $stats  = $this->codeServerManager->getStats($workspace);

        $pendingPatchesCount = AiPendingPatch::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'pending')
            ->count();

        return response()->json([
            'status'                => $workspace->fresh()->status,
            'running'               => $status['running'],
            'url'                   => $status['url'],
            'stats'                 => $stats,
            'rebuild_requested' => (bool) $workspace->rebuild_requested_at,
            'pending_patches_count' => $pendingPatchesCount,
            'heartbeat'             => $workspace->heartbeat_at?->diffForHumans(),
        ]);
    }

    // ── File I/O API ────────────────────────────────────────────────────

    /** List files in workspace */
    public function files(Workspace $workspace, Request $request): JsonResponse
    {
        $this->authorize('readFiles', $workspace);

        $path  = $request->query('path', '');
        $files = $this->codeServerManager->listFiles($workspace, $path);

        return response()->json($files);
    }

    /** Read a file */
    public function readFile(Workspace $workspace, Request $request): JsonResponse
    {
        $this->authorize('readFiles', $workspace);

        $path    = $request->query('path', '');
        $content = $this->codeServerManager->readFile($workspace, $path);

        if ($content === null) {
            return response()->json(['error' => 'File not found or access denied'], 404);
        }

        return response()->json(['path' => $path, 'content' => $content]);
    }

    /** Download a file */
    public function downloadFile(Workspace $workspace, Request $request)
    {
        $this->authorize('readFiles', $workspace);

        $path = $request->query('path', '');
        
        // Prevent path traversal
        if (str_contains(str_replace('\\', '/', $path), '..')) {
            abort(403, 'Invalid path');
        }

        $content = $this->codeServerManager->readFile($workspace, $path);

        if ($content === null) {
            abort(404, 'File not found or access denied');
        }

        $filename = basename($path);
        if (empty($filename)) {
            $filename = 'download.txt';
        }

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, $filename);
    }

    /** Write a file */
    public function writeFile(Workspace $workspace, Request $request): JsonResponse
    {
        $this->authorize('writeFiles', $workspace);

        $request->validate([
            'path'    => 'required|string|max:500',
            'content' => 'required|string|max:1048576', // 1MB max
        ]);

        $success = $this->codeServerManager->writeFile(
            $workspace,
            $request->input('path'),
            $request->input('content')
        );

        if (!$success) {
            return response()->json(['error' => 'Write failed — path may be invalid'], 403);
        }

        return response()->json(['status' => 'written']);
    }

    /** Create a file or directory */
    public function createFile(Workspace $workspace, Request $request): JsonResponse
    {
        $this->authorize('writeFiles', $workspace);

        $request->validate([
            'path'         => 'required|string|max:500',
            'is_directory' => 'sometimes|boolean',
        ]);

        $success = $this->codeServerManager->createFile(
            $workspace,
            $request->input('path'),
            $request->boolean('is_directory')
        );

        if (!$success) {
            return response()->json(['error' => 'Creation failed'], 400);
        }

        return response()->json(['status' => 'created']);
    }

    /** Delete a file or directory */
    public function deleteFile(Workspace $workspace, Request $request): JsonResponse
    {
        $this->authorize('writeFiles', $workspace);

        $request->validate(['path' => 'required|string|max:500']);

        $success = $this->codeServerManager->deleteFile($workspace, $request->input('path'));

        return response()->json(['status' => $success ? 'deleted' : 'failed']);
    }

    /** Rename a file or directory */
    public function renameFile(Workspace $workspace, Request $request): JsonResponse
    {
        $this->authorize('writeFiles', $workspace);

        $request->validate([
            'old_path' => 'required|string|max:500',
            'new_path' => 'required|string|max:500',
        ]);

        $success = $this->codeServerManager->renameFile(
            $workspace,
            $request->input('old_path'),
            $request->input('new_path')
        );

        return response()->json(['status' => $success ? 'renamed' : 'failed']);
    }

    // ══════════════════════════════════════════════════════════════════════

    public static function reverbConfig(): array
    {
        if (config('visionlab.ide_gateway')) {
            $url = parse_url(url('/'));

            return [
                'key' => config('broadcasting.connections.reverb.key'),
                'host' => $url['host'],
                'port' => $url['port'] ?? ($url['scheme'] === 'https' ? 443 : 80),
                'scheme' => $url['scheme'],
            ];
        }

        $host   = request()->getHost() ?: env('REVERB_HOST', 'localhost');
        $scheme = request()->isSecure() ? 'https' : env('REVERB_SCHEME', 'http');
        $port   = request()->isSecure() ? 443 : (int) env('REVERB_PORT', 8080);

        $key = env('REVERB_APP_KEY', 'visioncode-key');

        return compact('key', 'host', 'port', 'scheme');
    }
}
