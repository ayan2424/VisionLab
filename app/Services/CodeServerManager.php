<?php

namespace App\Services;

use App\Models\Workspace;
use App\Models\WorkspaceQuota;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * CodeServerManager — Manages VisionLab IDE Docker containers per workspace.
 *
 * In production, spawns a Docker container per workspace using visionlab/workspace (VisionLab IDE).
 * Supports: resource quotas, extension injection, heartbeat, file I/O with
 * realpath-based path traversal protection.
 */
class CodeServerManager
{
    /** Port range for dynamically allocated VisionLab IDE instances */
    private const PORT_MIN = 9000;
    private const PORT_MAX = 9999;

    /** Docker image for VisionLab IDE */
    private const DOCKER_IMAGE = 'visionlab/workspace:latest';

    /** Static cache for Docker availability */
    private static ?bool $dockerAvailable = null;

    /**
     * Start a workspace container.
     *
     * @param Workspace $workspace The workspace to start
     * @return array{url: string, port: int, token: string, container_id: string|null}|null
     */
    public function startWorkspace(Workspace $workspace): ?array
    {
        if ($workspace->status === 'archived' || !$this->isDockerAvailable()) {
            return null;
        }

        if (in_array(config('visionlab.ide_engine'), ['vision-dev', 'code-server'], true)) {
            return $this->startStandardEditor($workspace);
        }

        // 0. Ensure volume exists and root directory has correct permissions BEFORE anything else
        $volumeName = "vl_ws_{$workspace->id}_data";
        $basePath = "/home/coder/{$workspace->slug}";

        $quota = $this->resolveQuota($workspace);
        $driver = config('visionlab.quota_volume_driver');
        $volume = [$this->dockerCmd(), 'volume', 'create'];
        if ($driver) {
            $size = $quota['disk_mb'].'m';
            array_push($volume, '--driver', $driver, '--opt', 'size='.$size);
        }
        if ((new Process([...$volume, $volumeName]))->run() !== 0) return null;
        if ($driver) {
            $inspect = new Process([$this->dockerCmd(), 'volume', 'inspect', $volumeName]);
            if ($inspect->run() !== 0) return null;
            $info = json_decode($inspect->getOutput(), true)[0] ?? [];
            // Existing volumes are never resized or replaced during boot.
            if (($info['Driver'] ?? null) !== $driver || ($info['Options']['size'] ?? null) !== $size) {
                Log::error('Workspace volume requires operator migration', ['workspace' => $workspace->id]);
                return null;
            }
        }

        $chownCmd = [
            $this->dockerCmd(), 'run', '--rm', '-v', "{$volumeName}:{$basePath}", 'alpine', 'chown', '1000:1000', $basePath
        ];
        $process = new Process($chownCmd);
        if ($process->run() !== 0) return null;

        // 1. Seed the default files and configs into the Docker volume (if not already seeded).
        $this->ensureWorkspaceDirectory($workspace);

        // Check if container already running
        $existingStatus = $this->getStatus($workspace);
        if ($existingStatus['running']) {
            // Fix: Sync DB state if it's out of sync
            if ($workspace->status !== 'running') {
                $workspace->update([
                    'status'       => 'starting',
                    'container_id' => $existingStatus['container_id'],
                    'port'         => $existingStatus['port'] ?? $workspace->port,
                ]);
            }
            return [
                'url'          => $existingStatus['url'],
                'port'         => $existingStatus['port'],
                'token'        => $existingStatus['token'],
                'container_id' => $existingStatus['container_id'],
            ];
        }

        $port  = $this->allocatePort();
        $token = $workspace->token;
        if (!$token) {
            $token = Str::random(32);
            $workspace->update(['token' => $token]);
        }
        $name  = 'vl_ws_' . $workspace->id;

        // Remove any stale container with the same name
        $this->removeContainer($name);


        $image = config('visionlab.container_image', 'visionlab/workspace:latest');
        
        $isLocalhost = app()->environment('local', 'testing') || (in_array(request()->getHost(), ['localhost', '127.0.0.1']) && request()->getPort() !== 80 && request()->getPort() !== 443);
        $proxyUrl = $isLocalhost 
            ? "http://127.0.0.1:{$port}/?folder=/home/coder/{$workspace->slug}" 
            : "/ide/{$port}/?folder=/home/coder/{$workspace->slug}";

        $authMode = 'none'; // Permanently disabled password auth as requested

        // Local setup of extensions path (still on host, mounted as ro)
        $extensionsPath = \Illuminate\Support\Facades\Storage::disk('local')->path('extensions');
        if (!is_dir($extensionsPath)) {
            mkdir($extensionsPath, 0755, true);
        }

        $extensionsPath = config('visionlab.extension_volume') ?: $extensionsPath;
        $disableMarketplace = false;
        // Global override check
        $globalAllowMarketplace = (bool) \App\Models\SystemConfig::getVal('global_allow_marketplace', true);
        if (!$globalAllowMarketplace) {
            $disableMarketplace = true;
        } elseif ($workspace->course_id && $workspace->course) {
            $disableMarketplace = !$workspace->course->allow_marketplace;
        }

        $cmd = [
            $this->dockerCmd(), 'run', '-d', '--init',
            '--name', $name,
            '--cap-drop', 'ALL',
            '--tmpfs', '/tmp',
            '--tmpfs', '/run',
            '--network', 'visionlab-workspace-net',
            '-v', "vl_ws_{$workspace->id}_data:/home/coder/{$workspace->slug}",
            '-v', "visionlab_nix_store:/nix",
            '-v', "{$extensionsPath}:/var/opt/extensions:ro",
            '-p', "127.0.0.1:{$port}:8080",
            '-e', "PASSWORD={$token}",
            '-e', "VISIONCODE_API_TOKEN=" . ($workspace->owner?->createToken('workspace')->plainTextToken ?? ''),
            '-e', "VISIONCODE_WORKSPACE_ID={$workspace->id}",
            '-e', "VISIONCODE_USER_ID=" . (auth()->id() ?? '0'),
            '-e', "VISIONCODE_USER_NAME=" . (auth()->user()?->name ?? 'Guest'),
            '-e', "VISIONCODE_API_URL=" . url('/api'),
            '-e', "OPENAI_API_BASE=" . url('/api/ai/v1'),
            '-e', "OPENAI_API_KEY=" . ($workspace->owner?->createToken('workspace')->plainTextToken ?? 'dummy_key'),
        ];

        if ($disableMarketplace) {
            $cmd[] = '-e';
            $cmd[] = 'EXTENSIONS_GALLERY={"serviceUrl":""}';
        }

        $cmd = array_merge($cmd, [
            '--restart', 'unless-stopped',
            '--memory', ($quota['memory_mb'] ?? 2048) . 'm',
            '--cpu-shares', (string) ($quota['cpu_shares'] ?? 1024),
            '--entrypoint', 'sh',
            $image,
            '-c',
            'if [ -f /home/coder/' . escapeshellarg($workspace->slug) . '/.vision/dev.nix ]; then ' .
            'export NIXPKGS_ALLOW_INSECURE=1; ' .
            'exec nix-shell /home/coder/' . escapeshellarg($workspace->slug) . '/.vision/dev.nix --run "/usr/bin/visionlab-server --auth ' . escapeshellarg($authMode) . ' --bind-addr 0.0.0.0:8080 --disable-telemetry --disable-workspace-trust --trusted-origins https://visionlab.ayan24.me /home/coder/' . escapeshellarg($workspace->slug) . '"; ' .
            'else ' .
            'exec /usr/bin/visionlab-server --auth ' . escapeshellarg($authMode) . ' --bind-addr 0.0.0.0:8080 --disable-telemetry --disable-workspace-trust --trusted-origins https://visionlab.ayan24.me /home/coder/' . escapeshellarg($workspace->slug) . '; ' .
            'fi'
        ]);

        $process = new Process($cmd);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            Log::error("CodeServerManager: Failed to start container", [
                'workspace' => $workspace->id,
                'error'     => $process->getErrorOutput(),
            ]);
            return null;
        }

        // Wait a brief moment for container to initialize before seeding
        usleep(500000); 

        // Update database with running container details
        $containerId = trim($process->getOutput());
        $workspace->update([
            'port'         => $port,
            'status'       => 'starting',
            'container_id' => $containerId,
            'heartbeat_at' => now(),
        ]);


        // Enforce removal of GitHub Copilot to maintain VisionLab AI Agent sovereignty
        $purgeCopilotCmd = [
            'docker', 'exec', $containerId, 'sh', '-c', 
            'rm -rf /home/coder/.local/share/code-server/extensions/github.copilot*'
        ];
        (new Process($purgeCopilotCmd))->run();

        // Inject VisionLab Nix Watcher VS Code Extension
        $extDir = '/home/coder/.local/share/code-server/extensions/visionlab-nix-watcher';
        $pkgJson = json_encode([
            "name" => "visionlab-nix-watcher",
            "displayName" => "VisionLab Nix Watcher",
            "version" => "1.0.0",
            "engines" => ["vscode" => "^1.60.0"],
            "activationEvents" => ["*"],
            "main" => "./extension.js"
        ]);
        $domain = url('/');
        $slug = $workspace->slug;
        $token = $workspace->token;
        $extJs = <<<JS
const vscode = require('vscode');
function activate(context) {
    let rebuildPromptShown = false;
    const disposable = vscode.workspace.onDidSaveTextDocument((document) => {
        if (document.fileName.endsWith('.vision/dev.nix')) {
            if (rebuildPromptShown) return;
            rebuildPromptShown = true;
            vscode.window.showInformationMessage(
                'Environment configuration changed. Rebuild the environment to apply new packages.', 
                'Rebuild Environment'
            ).then(selection => {
                rebuildPromptShown = false;
                if (selection === 'Rebuild Environment') {
                    fetch("{$domain}/api/workspace/{$slug}/trigger-rebuild", {
                        method: "POST",
                        headers: {
                            "Authorization": "Bearer {$token}",
                            "Accept": "application/json"
                        }
                    }).catch(console.error);
                }
            });
        }
    });
    context.subscriptions.push(disposable);
}
exports.activate = activate;
JS;
        $injectExtCmd = [
            $this->dockerCmd(), 'exec', '-u', '1000', $containerId, 'sh', '-c', 
            "mkdir -p {$extDir} && echo " . escapeshellarg(base64_encode($pkgJson)) . " | base64 -d > {$extDir}/package.json && echo " . escapeshellarg(base64_encode($extJs)) . " | base64 -d > {$extDir}/extension.js"
        ];
        (new Process($injectExtCmd))->run();

        // Setup automatic Nix environment activation for the integrated terminal
        $bashrcCmd = [
            $this->dockerCmd(), 'exec', '-u', '1000', $containerId, 'sh', '-c', 
            'echo \'if [ -f .vision/dev.nix ] && [ -z "$IN_NIX_SHELL" ]; then export NIXPKGS_ALLOW_INSECURE=1; exec nix-shell .vision/dev.nix; fi\' >> /home/coder/.bashrc'
        ];
        (new Process($bashrcCmd))->run();

        // Run Nix bootstrap if it exists (Phase 3: Declarative Workspace Build)
        if ($workspace->template_id && $workspace->template && !empty($workspace->template->bootstrap_script)) {
            $bootstrapCmd = [
                $this->dockerCmd(), 'exec', '-d', '-u', '1000', $containerId, 'sh', '-c', 
                'cd /home/coder/' . escapeshellarg($workspace->slug) . ' && if [ -f .vision/bootstrap.sh ]; then dos2unix .vision/bootstrap.sh 2>/dev/null; if [ -f .vision/dev.nix ]; then export NIXPKGS_ALLOW_INSECURE=1; nix-shell .vision/dev.nix --command "sh .vision/bootstrap.sh"; else sh .vision/bootstrap.sh; fi; fi'
            ];
            (new Process($bootstrapCmd))->run();
        }

        // Update workspace record
        $workspace->update([
            'container_id'    => $containerId,
            'port'            => $port,
            'token'           => $token,
            'status'          => 'starting',
            'heartbeat_at'    => now(),
            'container_image' => $image,
            'proxy_url'       => $proxyUrl,
            'quota_data'      => $quota,
        ]);

        Log::info("CodeServerManager: Started container", [
            'workspace'    => $workspace->id,
            'container_id' => substr($containerId, 0, 12),
            'port'         => $port,
        ]);

        // Inject Configs and Extensions dynamically
        try {
            $this->setupWorkspaceExtensions($name, $workspace);
        } catch (\Throwable $e) {
            Log::warning("Could not setup workspace extensions (Phase 4 not migrated yet?): " . $e->getMessage());
        }

        return [
            'url'          => $proxyUrl,
            'port'         => $port,
            'token'        => $token,
            'container_id' => $containerId,
        ];
    }

    /**
     * Stop and remove a workspace container.
     */
    public function stopWorkspace(Workspace $workspace): bool
    {
        $name = 'vl_ws_' . $workspace->id;

        if (!$this->isDockerAvailable()) {
            return false;
        }
        if (!$this->removeContainer($name)) {
            return false;
        }
        return \Illuminate\Support\Facades\DB::transaction(function () use ($workspace) {
            $locked = Workspace::lockForUpdate()->findOrFail($workspace->id);
            if ($locked->session_started_at && $locked->heartbeat_at) {
                $minutes = (int) $locked->session_started_at->diffInMinutes($locked->heartbeat_at);
                if ($minutes > 0 && $locked->owner) {
                    GamificationService::awardXpAndEvaluate($locked->owner, min($minutes * 2, 500),
                        "Coding session ({$minutes} mins)", $locked);
                }
            }
            $locked->update(['status' => 'stopped', 'heartbeat_at' => null, 'port' => null,
                'container_id' => null, 'proxy_url' => null, 'session_started_at' => null]);
            $workspace->refresh();
            return true;
        });
    }

    /**
     * Completely delete a workspace container and its persistent storage volume.
     */
    public function deleteWorkspace(Workspace $workspace): bool
    {
        // 1. Stop and remove container
        if ($workspace->storage_path && is_dir($workspace->storage_path)) {
            Log::warning('Local workspace requires explicit storage cleanup.', ['workspace' => $workspace->id]);
            return false;
        }
        if (!$this->stopWorkspace($workspace)) {
            return false;
        }

        // 2. Remove the Docker Native Volume
        $volumeName = "vl_ws_{$workspace->id}_data";
        
        if (!$this->isDockerAvailable()) {
            return false;
        } else {
            $process = new Process([$this->dockerCmd(), 'volume', 'rm', '-f', $volumeName]);
            $process->run();
            
            if (!$process->isSuccessful()) {
                Log::error("CodeServerManager: Failed to delete Docker volume", [
                    'workspace' => $workspace->id,
                    'volume' => $volumeName,
                    'error' => $process->getErrorOutput()
                ]);
                return false;
            } else {
                Log::info("CodeServerManager: Deleted Docker volume", ['workspace' => $workspace->id, 'volume' => $volumeName]);
            }
        }

        return true;
    }

    /**
     * Restart a workspace container.
     */
    public function restartWorkspace(Workspace $workspace): bool
    {
        return $this->bootVerified($workspace, true) !== null;
    }

    public function bootVerified(Workspace $workspace, bool $restart = false): ?array
    {
        if ($workspace->status === 'archived') {
            return null;
        }
        try {
            if ($restart && !$this->stopWorkspace($workspace)) {
                return null;
            }
            $result = $this->startWorkspace($workspace);
            if ($result && !empty($result['url']) && !empty($result['port'])) {
                $deadline = microtime(true) + (app()->runningUnitTests() ? 0 : 40);
                do {
                    if ($this->isWorkspaceReady($workspace->refresh())) {
                        $started = Workspace::whereKey($workspace->id)->whereNull('session_started_at')
                            ->update(['session_started_at' => now()]);
                        $workspace->update(['status' => 'running', 'heartbeat_at' => now(),
                            'rebuild_requested_at' => null, 'proxy_url' => $result['url']]);
                        return $result + ['new_session' => (bool) $started];
                    }
                    if (microtime(true) >= $deadline) {
                        break;
                    }
                    usleep(500000);
                } while (true);
            }
        } catch (\Throwable $error) {
            report($error);
        }
        $workspace->update(['status' => 'error', 'rebuild_requested_at' => null]);
        return null;
    }

    /**
     * Get the status of a workspace container.
     */
    public function getStatus(Workspace $workspace): array
    {
        $name = 'vl_ws_' . $workspace->id;

        if (!$this->isDockerAvailable()) {
            return ['running' => false, 'url' => null, 'port' => null, 'token' => null, 'container_id' => null];
        }

        $process = new Process([$this->dockerCmd(), 'inspect', '--format', '{{.State.Running}}:{{.Id}}', $name]);
        $process->setTimeout(10);
        $process->run();

        if (!$process->isSuccessful()) {
            return ['running' => false, 'url' => null, 'port' => null, 'token' => null, 'container_id' => null];
        }

        $output = trim($process->getOutput());
        [$running, $id] = explode(':', $output, 2);

        if ($running !== 'true') {
            return ['running' => false, 'url' => null, 'port' => null, 'token' => null, 'container_id' => $id];
        }

        // Get the mapped port
        $portProcess = new Process([$this->dockerCmd(), 'port', $name, '8080']);
        $portProcess->setTimeout(10);
        $portProcess->run();
        $portOutput = trim($portProcess->getOutput());
        preg_match('/:(\\d+)$/', $portOutput, $portMatch);
        $port = isset($portMatch[1]) ? (int)$portMatch[1] : null;

        $isLocalhost = app()->environment('local', 'testing') || (in_array(request()->getHost(), ['localhost', '127.0.0.1']) && request()->getPort() !== 80 && request()->getPort() !== 443);
        $iframeUrl = $isLocalhost && !config('visionlab.ide_gateway')
            ? "http://127.0.0.1:{$port}/?folder=/home/coder/{$workspace->slug}" 
            : "/ide/{$port}/?folder=/home/coder/{$workspace->slug}";

        return [
            'running'      => true,
            'url'          => $port ? $iframeUrl : null,
            'port'         => $port,
            'token'        => $workspace->token,
            'container_id' => $id,
        ];
    }

    /**
     * Check container health and update heartbeat.
     */
    public function heartbeat(Workspace $workspace): bool
    {
        if (!$workspace->container_id || !$this->isDockerAvailable()) {
            return false;
        }

        $process = new Process([
            $this->dockerCmd(), 'inspect', '--format', '{{.State.Running}}', $workspace->container_id,
        ]);
        $process->setTimeout(10);
        $process->run();

        $isRunning = trim($process->getOutput()) === 'true';

        $workspace->update([
            'status'       => $isRunning ? 'running' : 'stopped',
            'heartbeat_at' => $isRunning ? now() : $workspace->heartbeat_at,
        ]);

        return $isRunning;
    }

    /**
     * Check if the VisionLab IDE HTTP interface is ready to accept connections.
     */
    public function isWorkspaceReady(Workspace $workspace): bool
    {
        if (!$this->isDockerAvailable()) {
            return false;
        }

        // PERMANENT FIX: If port is missing in DB but container is running, fetch it dynamically.
        if (!$workspace->port) {
            $status = $this->getStatus($workspace);
            if (!empty($status['port'])) {
                $workspace->update(['port' => $status['port']]);
            } else {
                return false;
            }
        }

        try {
            if (config('visionlab.internal_probe')) {
                $get = function (string $path) use ($workspace): string {
                    $process = new Process([$this->dockerCmd(), 'exec', '-u', '1000', 'vl_ws_'.$workspace->id,
                        'curl', '--fail', '--silent', '--max-time', '3', '--max-filesize', '4194304',
                        'http://127.0.0.1:8080'.$path]);
                    $process->setTimeout(5);
                    return $process->run() === 0 ? $process->getOutput() : '';
                };
                $health = json_decode($get('/healthz'), true);
                return in_array($health['status'] ?? '', ['alive', 'expired'], true)
                    && str_contains($get('/?folder='.rawurlencode('/home/coder/'.$workspace->slug)), 'vscode-workbench');
            }
            $base = "http://127.0.0.1:{$workspace->port}";
            $client = \Illuminate\Support\Facades\Http::withoutRedirecting()->timeout(3);
            $health = $client->get($base.'/healthz');
            if (!$health->successful() || !in_array($health->json('status'), ['alive', 'expired'], true)) {
                return false;
            }
            $editor = $client->get($base.'/', ['folder' => '/home/coder/'.$workspace->slug]);
            return $editor->successful() && str_contains($editor->body(), 'vscode-workbench');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get container resource usage stats.
     */
    public function getStats(Workspace $workspace): ?array
    {
        if (!$workspace->container_id || !$this->isDockerAvailable()) {
            return null;
        }

        $process = new Process([
            $this->dockerCmd(), 'stats', '--no-stream', '--format', '{{json .}}', $workspace->container_id,
        ]);
        $process->setTimeout(10);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        return json_decode(trim($process->getOutput()), true);
    }

    // ══════════════════════════════════════════════════════════════════════
    // File I/O — Sandboxed Operations
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Helper to run commands against the workspace's Docker Volume.
     */
    private function executeDockerFileCommand(Workspace $workspace, array $command, ?string $stdin = null): Process
    {
        $containerName = 'vl_ws_' . $workspace->id;
        $volumeName = "vl_ws_{$workspace->id}_data";
        $basePath = '/home/coder/' . $workspace->slug;

        // If the container is running, execute directly inside it
        if ($workspace->container_id && $this->getStatus($workspace)['running']) {
            $baseCmd = [$this->dockerCmd(), 'exec', '-i', '-u', '1000', $containerName];
            
            // Handle directory commands like 'cd .'
            foreach ($command as $index => $arg) {
                if ($arg === '.') $command[$index] = $basePath;
                if (is_string($arg) && str_contains($arg, '/home/coder/' . $workspace->slug)) {
                    $command[$index] = str_replace('/home/coder/' . $workspace->slug, $basePath, $arg);
                }
            }

            $fullCmd = array_merge($baseCmd, $command);
        } else {
            // If container is STOPPED, spawn a temporary Alpine container mapped to the volume
            $baseCmd = [$this->dockerCmd(), 'run', '--rm', '-i', '--user', '1000:1000', '-v', "{$volumeName}:{$basePath}", 'alpine'];
            
            foreach ($command as $index => $arg) {
                if ($arg === '.') $command[$index] = $basePath;
                if (is_string($arg) && str_contains($arg, '/home/coder/' . $workspace->slug)) {
                    $command[$index] = str_replace('/home/coder/' . $workspace->slug, $basePath, $arg);
                }
            }
            
            $fullCmd = array_merge($baseCmd, $command);
        }
        
        $process = new Process($fullCmd);
        if ($stdin !== null) {
            $process->setInput($stdin);
        }
        $process->run();
        
        return $process;
    }

    /**
     * Validate and normalize a workspace-relative path.
     * Rejects path traversal, absolute paths, null/control bytes, shell metacharacters,
     * and sensitive directories/files (.env, .env.*, .git, .ssh, vendor, node_modules).
     */
    public function sanitizeWorkspaceRelativePath(string $relativePath, bool $allowEmpty = false): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $relativePath) === 1) {
            Log::warning('CodeServerManager: Blocked control byte in path', ['path' => $relativePath]);
            return null;
        }

        // Reject shell command-injection metacharacters (defense-in-depth alongside positional args)
        if (preg_match('/[;\|\&`<>]|\$\(/', $relativePath) === 1) {
            Log::warning('CodeServerManager: Blocked shell metacharacter in path', ['path' => $relativePath]);
            return null;
        }

        // Reject Windows drive letters
        if (preg_match('/^[a-zA-Z]:/', $relativePath) === 1) {
            return null;
        }

        $normalized = str_replace('\\', '/', trim($relativePath));

        if ($normalized === '') {
            return $allowEmpty ? '' : null;
        }

        // Reject absolute or home-relative paths
        if (str_starts_with($normalized, '/') || str_starts_with($normalized, '~')) {
            Log::warning('CodeServerManager: Blocked absolute/home path', ['path' => $relativePath]);
            return null;
        }

        $segments = explode('/', $normalized);
        $cleanSegments = [];
        $blockedSegments = ['.env', '.git', '.ssh', 'vendor', 'node_modules'];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..' || $segment === '~') {
                Log::warning('CodeServerManager: Blocked path traversal attempt', ['path' => $relativePath]);
                return null;
            }

            $lower = strtolower($segment);
            if (in_array($lower, $blockedSegments, true) || str_starts_with($lower, '.env.')) {
                Log::warning('CodeServerManager: Blocked sensitive path access', ['path' => $relativePath]);
                return null;
            }

            $cleanSegments[] = $segment;
        }

        if ($cleanSegments === []) {
            return $allowEmpty ? '' : null;
        }

        return implode('/', $cleanSegments);
    }

    /**
     * Build a validated container path inside /home/coder/{slug}.
     */
    private function buildWorkspaceContainerPath(Workspace $workspace, string $relativePath, bool $allowEmpty = false): ?string
    {
        $slug = (string) $workspace->slug;
        if ($slug === '' || preg_match('/^[A-Za-z0-9._-]+$/', $slug) !== 1 || str_contains($slug, '..')) {
            return null;
        }

        $clean = $this->sanitizeWorkspaceRelativePath($relativePath, $allowEmpty);
        if ($clean === null) {
            return null;
        }

        $base = '/home/coder/' . $slug;
        return $clean === '' ? $base : $base . '/' . $clean;
    }

    /**
     * Resolve a local fallback path only when Docker is unavailable and the workspace
     * has a valid local directory (used in local dev / automated test environments).
     */
    private function resolveLocalFallbackBase(Workspace $workspace): ?string
    {
        if ($this->isDockerAvailable()) {
            return null;
        }

        $base = $workspace->storage_path ?: storage_path('workspaces' . DIRECTORY_SEPARATOR . 'ws-' . $workspace->id);
        if (!is_dir($base)) {
            return null;
        }

        $realBase = realpath($base);
        return $realBase !== false ? $realBase : null;
    }

    private function resolveLocalFallbackTarget(string $realBase, string $cleanRelative): ?string
    {
        $candidate = $cleanRelative === ''
            ? $realBase
            : $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRelative);

        // If target exists, verify realpath containment directly
        $realTarget = realpath($candidate);
        if ($realTarget !== false) {
            $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($realTarget !== $realBase && !str_starts_with($realTarget, $prefix)) {
                return null;
            }
            return $realTarget;
        }

        // Otherwise verify the nearest existing ancestor resides within $realBase
        $probe = dirname($candidate);
        while ($probe !== '' && $probe !== dirname($probe) && !file_exists($probe)) {
            $probe = dirname($probe);
        }

        $realAncestor = realpath($probe);
        if ($realAncestor === false) {
            return null;
        }

        $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($realAncestor !== $realBase && !str_starts_with($realAncestor, $prefix)) {
            return null;
        }

        return $candidate;
    }

    /**
     * List files in a workspace directory (recursive tree).
     */
    public function listFiles(Workspace $workspace, string $relativePath = ''): array
    {
        $clean = $this->sanitizeWorkspaceRelativePath($relativePath, allowEmpty: true);
        if ($clean === null) {
            return [];
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $targetDir = $this->resolveLocalFallbackTarget($localBase, $clean);
            if ($targetDir === null || !is_dir($targetDir)) {
                return [];
            }

            $tree = [];
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $item) {
                $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($targetDir))), '/');
                $basename = basename($rel);
                if (str_starts_with($basename, '.') && $basename !== '.visioncode_memory.md') {
                    continue;
                }
                $tree[] = [
                    'name' => $basename,
                    'path' => $rel,
                    'type' => $item->isLink() ? 'link' : ($item->isDir() ? 'directory' : 'file'),
                ];
            }

            return $tree;
        }

        $path = $this->buildWorkspaceContainerPath($workspace, $relativePath, allowEmpty: true);
        if ($path === null) {
            return [];
        }

        // Both GNU find in running IDEs and BusyBox in stopped-volume readers support -exec.
        // NUL-delimited records preserve names containing spaces, pipes and newlines.
        $listing = <<<'SH'
cd "$1" || exit 1
find . -mindepth 1 -exec sh -c '
    for item do
        if [ -L "$item" ]; then kind=l
        elif [ -d "$item" ]; then kind=d
        elif [ -f "$item" ]; then kind=f
        else kind=l
        fi
        printf "%s%s\000" "$kind" "${item#./}"
    done
' list-files {} +
SH;
        $process = $this->executeDockerFileCommand($workspace, ['sh', '-c', $listing, 'list', $path]);
        if (!$process->isSuccessful()) return [];

        $tree = [];
        foreach (explode("\0", $process->getOutput()) as $record) {
            if ($record === '') continue;
            $filePath = substr($record, 1);
            $type = match ($record[0]) { 'd' => 'directory', 'f' => 'file', default => 'link' };

            // Skip hidden files except .visioncode_memory.md
            $basename = basename($filePath);
            if (str_starts_with($basename, '.') && $basename !== '.visioncode_memory.md') {
                continue;
            }

            $tree[] = [
                'name' => $basename,
                'path' => $filePath,
                'type' => $type,
            ];
        }

        return $tree;
    }

    /**
     * Read a file from the workspace.
     */
    public function readFile(Workspace $workspace, string $relativePath): ?string
    {
        $clean = $this->sanitizeWorkspaceRelativePath($relativePath);
        if ($clean === null) {
            return null;
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $target = $this->resolveLocalFallbackTarget($localBase, $clean);
            if ($target !== null && is_file($target)) {
                $content = file_get_contents($target);
                return $content !== false ? $content : null;
            }
            return null;
        }

        $path = $this->buildWorkspaceContainerPath($workspace, $relativePath);
        if ($path === null) {
            return null;
        }

        $process = $this->executeDockerFileCommand($workspace, ['cat', '--', $path]);

        if ($process->isSuccessful()) {
            return $process->getOutput();
        }
        return null;
    }

    /**
     * Commit the exact reviewed revision, preserving the mode of existing files.
     */
    public function replaceReviewedFile(Workspace $workspace, string $path, ?string $expected, string $replacement): bool
    {
        if ($this->sanitizeWorkspaceRelativePath($path) !== $path) {
            return false;
        }
        $base = $this->resolveLocalFallbackBase($workspace);
        if ($base !== null) {
            $file = $this->resolveLocalFallbackTarget($base, $path);
            if (!$file || !is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true)) {
                return false;
            }
            $temp = tempnam(dirname($file), '.vl-review-');
            if (!$temp) {
                return false;
            }
            try {
                if (file_put_contents($temp, $replacement) !== strlen($replacement)) {
                    return false;
                }
                if ($expected === null) {
                    return !file_exists($file) && link($temp, $file);
                }
                $current = is_file($file) ? fopen($file, 'rb') : false;
                if (!$current) {
                    return false;
                }
                try {
                    if (!flock($current, LOCK_EX) || stream_get_contents($current) !== $expected) {
                        return false;
                    }
                    clearstatcache(true, $file);
                    return fileinode($file) === fstat($current)['ino']
                        && chmod($temp, fileperms($file) & 0777) && rename($temp, $file);
                } finally {
                    fclose($current);
                }
            } finally {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
        }

        $file = $this->buildWorkspaceContainerPath($workspace, $path);
        if (!$file) {
            return false;
        }
        // Stage and recheck within one container invocation. Never overwrite a create conflict.
        $script = <<<'SH'
set -eu
file=$1
mkdir -p -- "$(dirname "$file")"
tmp=$(mktemp "$file.XXXXXX")
trap 'rm -f -- "$tmp"' EXIT
cat > "$tmp"
if [ "$2" = absent ]; then
    ln -T "$tmp" "$file"
else
    test -f "$file" && test ! -L "$file" || exit 1
    chmod "$(stat -c %a "$file")" "$tmp"
    test "$(sha256sum < "$file" | cut -d' ' -f1)" = "$2" || exit 1
    mv -f -- "$tmp" "$file"
fi
SH;
        return $this->executeDockerFileCommand($workspace, [
            'sh', '-c', $script, '--', $file, $expected === null ? 'absent' : hash('sha256', $expected),
        ], $replacement)->isSuccessful();
    }

    public function writeFile(Workspace $workspace, string $relativePath, string $content): bool
    {
        $clean = $this->sanitizeWorkspaceRelativePath($relativePath);
        if ($clean === null) {
            return false;
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $target = $this->resolveLocalFallbackTarget($localBase, $clean);
            if ($target === null) {
                return false;
            }
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $written = file_put_contents($target, $content) !== false;
            if ($written) {
                Log::info('CodeServerManager: File written (local fallback)', ['workspace' => $workspace->id, 'path' => $clean]);
            }
            return $written;
        }

        $path = $this->buildWorkspaceContainerPath($workspace, $relativePath);
        if ($path === null) {
            return false;
        }

        $dir = dirname($path);

        // Ensure directory exists using argument separation (no shell interpolation)
        $this->executeDockerFileCommand($workspace, ['mkdir', '-p', '--', $dir]);

        $process = $this->executeDockerFileCommand($workspace, ['sh', '-c', 'cat > "$1"', '--', $path], $content);

        if ($process->isSuccessful()) {
            Log::info('CodeServerManager: File written', ['workspace' => $workspace->id, 'path' => $clean]);
            return true;
        }
        return false;
    }

    /**
     * Delete a file from the workspace.
     */
    public function deleteFile(Workspace $workspace, string $relativePath): bool
    {
        $clean = $this->sanitizeWorkspaceRelativePath($relativePath);
        if ($clean === null) {
            return false;
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $target = $this->resolveLocalFallbackTarget($localBase, $clean);
            if ($target === null || !file_exists($target)) {
                return false;
            }
            if (is_dir($target)) {
                $this->deleteDirectory($target);
                return true;
            }
            return @unlink($target);
        }

        $path = $this->buildWorkspaceContainerPath($workspace, $relativePath);
        if ($path === null) {
            return false;
        }

        $process = $this->executeDockerFileCommand($workspace, ['rm', '-rf', '--', $path]);
        return $process->isSuccessful();
    }

    /**
     * Create a new file or directory in the workspace.
     */
    public function createFile(Workspace $workspace, string $relativePath, bool $isDirectory = false): bool
    {
        $clean = $this->sanitizeWorkspaceRelativePath($relativePath);
        if ($clean === null) {
            return false;
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $target = $this->resolveLocalFallbackTarget($localBase, $clean);
            if ($target === null) {
                return false;
            }
            if ($isDirectory) {
                return is_dir($target) || mkdir($target, 0755, true);
            }
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            return touch($target);
        }

        $path = $this->buildWorkspaceContainerPath($workspace, $relativePath);
        if ($path === null) {
            return false;
        }

        if ($isDirectory) {
            $process = $this->executeDockerFileCommand($workspace, ['mkdir', '-p', '--', $path]);
        } else {
            $dir = dirname($path);
            $this->executeDockerFileCommand($workspace, ['mkdir', '-p', '--', $dir]);
            $process = $this->executeDockerFileCommand($workspace, ['touch', '--', $path]);
        }
        return $process->isSuccessful();
    }

    /**
     * Rename a file or directory in the workspace.
     */
    public function renameFile(Workspace $workspace, string $oldPath, string $newPath): bool
    {
        $cleanOld = $this->sanitizeWorkspaceRelativePath($oldPath);
        $cleanNew = $this->sanitizeWorkspaceRelativePath($newPath);
        if ($cleanOld === null || $cleanNew === null) {
            return false;
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $oldTarget = $this->resolveLocalFallbackTarget($localBase, $cleanOld);
            $newTarget = $this->resolveLocalFallbackTarget($localBase, $cleanNew);
            if ($oldTarget === null || $newTarget === null || !file_exists($oldTarget)) {
                return false;
            }
            $newDir = dirname($newTarget);
            if (!is_dir($newDir)) {
                mkdir($newDir, 0755, true);
            }
            return @rename($oldTarget, $newTarget);
        }

        $oldP = $this->buildWorkspaceContainerPath($workspace, $oldPath);
        $newP = $this->buildWorkspaceContainerPath($workspace, $newPath);
        if ($oldP === null || $newP === null) {
            return false;
        }

        $newDir = dirname($newP);
        $this->executeDockerFileCommand($workspace, ['mkdir', '-p', '--', $newDir]);
        $process = $this->executeDockerFileCommand($workspace, ['mv', '--', $oldP, $newP]);
        return $process->isSuccessful();
    }

    // ══════════════════════════════════════════════════════════════════════
    // Private Helpers
    // ══════════════════════════════════════════════════════════════════════

    private function ensureWorkspaceDirectory(Workspace $workspace): void
    {
        // No longer creates a physical host directory.
        // Instead, we just seed default files into the Docker volume if they don't exist yet.
        $this->seedDefaultFiles($workspace);
    }

    public function resolveSecurePath(Workspace $workspace, string $relativePath): ?string
    {
        return $this->buildWorkspaceContainerPath($workspace, $relativePath);
    }

    public function getSecureFilePath(Workspace $workspace, string $relativePath): ?string
    {
        $clean = $this->sanitizeWorkspaceRelativePath($relativePath);
        if ($clean === null) {
            return null;
        }

        $localBase = $this->resolveLocalFallbackBase($workspace);
        if ($localBase !== null) {
            $target = $this->resolveLocalFallbackTarget($localBase, $clean);
            if ($target !== null && is_file($target)) {
                return $target;
            }
        }

        return null;
    }

    private function resolveQuota(Workspace $workspace): array
    {
        $quota = WorkspaceQuota::resolveFor($workspace->student_id, $workspace->course_id);

        return [
            'memory_mb'       => $quota->memory_mb ?? 2048,
            'cpu_shares'      => $quota->cpu_shares ?? 1024,
            'disk_mb'         => $quota->disk_mb ?? 1024,
            'timeout_minutes' => $quota->timeout_minutes ?? 120,
        ];
    }

    private function seedDefaultFiles(Workspace $workspace): void
    {
        // Check if directory is not empty to prevent re-seeding
        $path = '/home/coder/' . $workspace->slug;
        $process = $this->executeDockerFileCommand($workspace, ['sh', '-c', "ls -A '$path' 2>/dev/null"]);
        
        // If the command succeeds and output is NOT empty, it means files exist -> already seeded.
        if ($process->isSuccessful() && trim($process->getOutput()) !== '') {
            return;
        }

        // If template has a git_url, clone it
        if ($workspace->template_id && $workspace->template && $workspace->template->git_url) {
            $process = $this->executeDockerFileCommand($workspace, ['git', 'clone', $workspace->template->git_url, '.']);
            if ($process->isSuccessful()) {
                $this->executeDockerFileCommand($workspace, ['rm', '-rf', '.git']);
                
                // Inject declarative Nix configuration and bootstrap script even if cloned
                $this->injectVisionConfig($workspace);

                return; // Successfully seeded from template
            }
            Log::error("Workspace template clone failed", ['url' => $workspace->template->git_url, 'error' => $process->getErrorOutput()]);
        }

        // Inject declarative Nix configuration and bootstrap script
        $this->injectVisionConfig($workspace);

        $lang = $workspace->language ?? 'python';

        // If assignment has starter code, use that
        if ($workspace->assignment && $workspace->assignment->starter_code) {
            $ext = $this->fileExtension($lang);
            $this->writeFile($workspace, "main.{$ext}", $workspace->assignment->starter_code);
        } else {
            $this->writeFile($workspace, 'main.' . $this->fileExtension($lang), $this->starterCode($lang));
        }

        $this->writeFile($workspace, 'README.md', "# {$workspace->name}\n\n> Powered by **VisionLab** — Aptech Vision 2026\n\n## Getting Started\n\n1. Write your code in the editor\n2. Use the integrated terminal to run it\n3. Open the AI sidebar for assistance\n");
    }

    private function fileExtension(string $lang): string
    {
        return match ($lang) {
            'python'     => 'py',
            'javascript' => 'js',
            'typescript' => 'ts',
            'php'        => 'php',
            'java'       => 'java',
            'c'          => 'c',
            'cpp', 'c++' => 'cpp',
            'rust'       => 'rs',
            'go'         => 'go',
            'ruby'       => 'rb',
            'bash'       => 'sh',
            default      => 'py',
        };
    }

    private function injectVisionConfig(Workspace $workspace): void
    {
        if ($workspace->template_id && $workspace->template) {
            if ($task = $workspace->template->launchTask()) {
                // Preserve imported project tasks. Use VS Code's native task runner with explicit user invocation.
                $seed = $this->executeDockerFileCommand($workspace, [
                    'sh', '-ec', 'cd "$1"; test ! -L .vscode; mkdir -p .vscode; if [ ! -e .vscode/tasks.json ]; then set -C; cat > .vscode/tasks.json; fi',
                    'seed-task', '/home/coder/'.$workspace->slug,
                ], json_encode($task, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                if (!$seed->isSuccessful()) throw new \RuntimeException('Could not seed the workspace launch task.');
            }
            if (!empty($workspace->template->nix_config) || !empty($workspace->template->bootstrap_script)) {
                $this->createFile($workspace, '.vision', true);
                
                if (!empty($workspace->template->nix_config)) {
                    $this->writeFile($workspace, '.vision/dev.nix', $workspace->template->nix_config);
                    $this->executeDockerFileCommand($workspace, ['chmod', '0666', "/home/coder/{$workspace->slug}/.vision/dev.nix"]);
                }
                
                if (!empty($workspace->template->bootstrap_script)) {
                    $this->writeFile($workspace, '.vision/bootstrap.sh', $workspace->template->bootstrap_script);
                    $this->executeDockerFileCommand($workspace, ['chmod', '0777', "/home/coder/{$workspace->slug}/.vision/bootstrap.sh"]);
                }

                // Protect the .vision directory from accidental deletion by changing its owner to root.
                // Because files inside (.nix and .sh) have generous permissions (666/777), they remain editable!
                $volumeName = "vl_ws_{$workspace->id}_data";
                $basePath = "/home/coder/{$workspace->slug}";
                $chownCmd = [
                    $this->dockerCmd(), 'run', '--rm', '-v', "{$volumeName}:{$basePath}", 'alpine', 'chown', 'root:root', "{$basePath}/.vision"
                ];
                (new Process($chownCmd))->run();
            }
        }
    }

    private function starterCode(string $lang): string
    {
        return match ($lang) {
            'python' => "# VisionLab Workspace\n\ndef greet(name: str) -> str:\n    \"\"\"Return a personalised greeting.\"\"\"\n    return f\"Hello, {name}! Welcome to VisionLab.\"\n\nif __name__ == \"__main__\":\n    print(greet(\"World\"))\n",
            'javascript' => "// VisionLab Workspace\n\nconst greet = (name) => {\n    return `Hello, \${name}! Welcome to VisionLab.`;\n};\n\nconsole.log(greet('World'));\n",
            'php' => "<?php\n\nfunction greet(string \$name): string {\n    return \"Hello, {\$name}! Welcome to VisionLab.\";\n}\n\necho greet('World') . PHP_EOL;\n",
            default => "# VisionLab Workspace\nprint('Hello, World!')\n",
        };
    }

    /**
     * Source-built vision.dev and the previous upstream runtime use the same
     * project volume and folder as the native engine so switching images does
     * not require copying student files or replacing an existing project.
     */
    private function startStandardEditor(Workspace $workspace): ?array
    {
        $runtime = config('visionlab.code_server_path');
        $native = config('visionlab.ide_engine') === 'vision-dev';
        $entry = $native ? '/bin/vision-dev' : '/bin/code-server';
        if (!config('visionlab.ide_gateway') || (!$native && !$runtime)
            || ($runtime && !is_executable($runtime.$entry))
            || !preg_match('/^[a-zA-Z0-9_-]+$/D', $workspace->slug)) {
            return null;
        }
        $status = $this->getStatus($workspace);
        if ($status['running']) {
            $workspace->update(['port' => $status['port'], 'container_id' => $status['container_id']]);
            return $status;
        }

        $name = 'vl_ws_'.$workspace->id;
        $volume = $name.'_data';
        $folder = '/home/coder/'.$workspace->slug;
        $this->removeContainer($name);
        if ($workspace->template?->git_url) {
            throw new \RuntimeException('Provision the pinned Git template before using this runtime.');
        }

        $language = $workspace->assignment?->starter_language ?: $workspace->language;
        $environment = null;
        if (NixEnvironment::enabled() && NixEnvironment::describe($language, $workspace->template)) {
            $environment = NixEnvironment::provision($workspace, $this->dockerCmd(), $volume, $language);
        } else {
            $source = $workspace->assignment?->starter_code ?: $this->starterCode($language);
            $prepare = new Process([
                $this->dockerCmd(), 'run', '--rm', '--network', 'none', '-i',
                '-v', $volume.':/project', 'alpine', 'sh', '-ec',
                'chown 1000:1000 /project; if [ -z "$(ls -A /project)" ]; then cat > "$1"; chown 1000:1000 "$1"; fi',
                '--', '/project/main.'.$this->fileExtension($language),
            ]);
            $prepare->setInput($source);
            $prepare->mustRun();
        }

        $quota = $this->resolveQuota($workspace);
        $port = $this->allocatePort();
        $image = config('visionlab.container_image');
        $process = new Process([
            $this->dockerCmd(), 'run', '-d', '--init', '--name', $name,
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--user', '1000:1000', '--read-only', '--pids-limit', '256',
            '--tmpfs', '/tmp:rw,size=128m', '--tmpfs', '/home/coder:uid=1000,gid=1000,size=192m',
            '--network', 'visionlab-workspace-net', '--restart', 'unless-stopped',
            '--memory', ($quota['memory_mb'] ?? 1024).'m', '--cpu-shares', (string) ($quota['cpu_shares'] ?? 1024),
            '-e', 'HOME=/home/coder', '-v', $volume.':'.$folder,
            ...($runtime ? ['-v', $runtime.':/opt/code-server:ro'] : []),
            ...($environment ? NixEnvironment::mount($environment['profile'], $folder) : []),
            '-p', '127.0.0.1:'.$port.':8080',
            '-e', 'VISION_MEETING_HOST=' . (\App\Http\Controllers\WorkspaceCallController::configured()
                ? config('visionlab.jitsi.domain') : ''),
            '--entrypoint', '/opt/code-server'.$entry, $image,
            '--auth', 'none', ...($native ? [] : ['--disable-telemetry']),
            '--disable-proxy', '--bind-addr', '0.0.0.0:8080', $folder,
        ]);
        $process->setTimeout(90);
        $process->mustRun();
        $id = trim($process->getOutput());
        $workspace->update(['port' => $port, 'status' => 'starting', 'container_id' => $id,
            'heartbeat_at' => now(), 'container_image' => $image,
            'quota_data' => [...($workspace->quota_data ?? []), 'environment' => $environment]]);

        return ['port' => $port, 'url' => "/ide/{$port}/?folder={$folder}", 'token' => $workspace->token, 'container_id' => $id];
    }

    private function dockerCmd(): string
    {
        return config('visionlab.docker_bin', 'docker');
    }

    public function isDockerAvailable(): bool
    {
        if (self::$dockerAvailable !== null) {
            return self::$dockerAvailable;
        }

        try {
            $process = new Process([$this->dockerCmd(), 'info']);
            $process->setTimeout(15);
            $process->run();
            self::$dockerAvailable = $process->isSuccessful();
            return self::$dockerAvailable;
        } catch (\Throwable $e) {
            self::$dockerAvailable = false;
            return false;
        }
    }

    private function allocatePort(): int
    {
        // Check DB for used ports first
        $usedPorts = Workspace::whereNotNull('port')
            ->pluck('port')
            ->toArray();

        for ($port = self::PORT_MIN; $port <= self::PORT_MAX; $port++) {
            if (!in_array($port, $usedPorts)) {
                $socket = @fsockopen('localhost', $port, $errno, $errstr, 0.1);
                if ($socket === false) {
                    return $port;
                }
                fclose($socket);
            }
        }

        throw new \RuntimeException('No free IDE ports are available.');
    }

    private function removeContainer(string $name): bool
    {
        $stop = new Process([$this->dockerCmd(), 'stop', $name]);
        $stop->setTimeout(15);
        $stop->run();

        $rm = new Process([$this->dockerCmd(), 'rm', '-f', $name]);
        $rm->setTimeout(10);
        $rm->run();

        return $rm->isSuccessful() || str_contains($rm->getErrorOutput(), 'No such container');
    }

    public function installExtension(Workspace $workspace, string $identifierOrPath, ?string $expectedChecksum = null): bool
    {
        $containerName = "vl_ws_{$workspace->id}";
        
        // If it is a local .vsix artifact, enforce SHA256 integrity
        if (str_ends_with($identifierOrPath, '.vsix')) {
            // Identifier could be 'extensions/test.vsix' or just 'test.vsix'
            $fileName = basename($identifierOrPath);
            $vsixPath = \Illuminate\Support\Facades\Storage::disk('local')->path('extensions/'.$fileName);
            
            if (!file_exists($vsixPath)) {
                \Illuminate\Support\Facades\Log::error("Extension artifact not found", ['target' => $identifierOrPath]);
                return false;
            }

            if ($expectedChecksum) {
                $actualChecksum = hash_file('sha256', $vsixPath);
                if ($actualChecksum !== $expectedChecksum) {
                    event(new \App\Events\ExtensionIntegrityFailed($workspace, $identifierOrPath, $expectedChecksum, $actualChecksum));
                    throw new \App\Exceptions\ExtensionIntegrityException(
                        "SHA256 checksum mismatch for extension {$identifierOrPath}. Expected {$expectedChecksum}, got {$actualChecksum}"
                    );
                }
            }
        }

        if (str_ends_with($identifierOrPath, '.vsix')) {
            $identifierOrPath = '/var/opt/extensions/'.$fileName;
        }
        $process = new Process([$this->dockerCmd(), 'exec', '-u', '1000', $containerName,
            '/usr/bin/visionlab-server', '--install-extension', $identifierOrPath, '--force']);

        $process->setTimeout(120);
        $process->run();
        
        if (!$process->isSuccessful()) {
            \Illuminate\Support\Facades\Log::error("Failed to install extension $identifierOrPath in $containerName: " . $process->getErrorOutput());
        }
        return $process->isSuccessful();
    }

    public function uninstallExtension(Workspace $workspace, string $identifier): bool
    {
        $containerName = "vl_ws_{$workspace->id}";
        $process = new Process([$this->dockerCmd(), 'exec', '-u', '1000', $containerName, '/usr/bin/visionlab-server', '--uninstall-extension', $identifier]);
        $process->run();
        
        if (!$process->isSuccessful()) {
            \Illuminate\Support\Facades\Log::error("Failed to uninstall extension $identifier in $containerName: " . $process->getErrorOutput());
        }
        return $process->isSuccessful();
    }

    private function deleteDirectory(string $dir): void
    {
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function setupWorkspaceExtensions(string $containerName, Workspace $workspace): void
    {
        // 1. Setup VisionLab Agent Config
        $token = $workspace->owner?->createToken('workspace')->plainTextToken ?? '';

        $config = [
            "models" => $workspace->permitsAi() ? [[
                "title" => "VisionLab AI",
                "model" => config('visionlab.ai.model'),
                "provider" => "openai",
                "apiBase" => url('/api/ai/v1'),
                "requestOptions" => ["headers" => ["X-Workspace-Id" => (string) $workspace->id]],
                "apiKey" => $token,
            ]] : [],
            "customCommands" => [
                [
                    "name" => "agent",
                    "prompt" => "You are an autonomous agent. Propose a patch for the following request using your tools.",
                    "description" => "Propose a patch for a task"
                ],
                [
                    "name" => "plan",
                    "prompt" => "Create a step-by-step implementation plan for the following feature. Do not propose any patches yet.",
                    "description" => "Plan a feature implementation"
                ],
                [
                    "name" => "ask",
                    "prompt" => "Answer the following question or explain the code. Do not propose any patches.",
                    "description" => "Ask a question about the code"
                ]
            ],
            "allowAnonymousTelemetry" => false
        ];

        $json = json_encode($config, JSON_UNESCAPED_SLASHES);
        $jsonForBash = str_replace("'", "'\\''", $json);
        $script = "mkdir -p /home/coder/.continue && echo '{$jsonForBash}' > /home/coder/.continue/config.json";

        $process = new Process([$this->dockerCmd(), 'exec', $containerName, 'bash', '-c', $script]);
        $process->run();

        $this->syncBootExtensions($workspace);
    }

    public function syncBootExtensions(Workspace $workspace): void
    {
        $ids = $workspace->course_id
            ? \App\Models\CourseExtension::where('course_id', $workspace->course_id)->pluck('extension_id')->all()
            : [];
        $defaults = \App\Models\Extension::where('is_active', true)
            ->where(fn ($q) => $q->where('is_global', true)->orWhereIn('id', $ids))->get();

        foreach ($defaults as $extension) {
            $workspace->extensions()->firstOrCreate(['extension_id' => $extension->id], [
                'is_enabled' => true, 'sync_status' => 'pending',
                'policy_source' => $extension->is_global ? 'global_auto' : 'course',
            ]);
        }
        foreach ($workspace->extensions()->with('extension')->get() as $row) {
            $extension = $row->extension;
            if (!$extension || !$extension->is_active || !$row->is_enabled) {
                if ($extension && !$row->is_enabled && !$extension->is_builtin) {
                    $row->update(['sync_status' => 'synced']);
                }
                continue;
            }
            try {
                $result = $this->installExtension($workspace, $extension->artifact_path ?: $extension->package_identifier, $extension->checksum);
                $row->update(['sync_status' => $result ? 'synced' : 'failed']);
            } catch (\Throwable $error) {
                $row->update(['sync_status' => 'failed']);
                report($error);
            }
        }
    }

    /**
     * Run a terminal command inside the workspace container (or local fallback).
     */
    public function runTerminalCommand(Workspace $workspace, string $command): string
    {
        if (!$this->isDockerAvailable()) {
            $workspacePath = $this->workspacePath($workspace);
            if (!is_dir($workspacePath)) {
                mkdir($workspacePath, 0755, true);
            }
            try {
                $process = Process::fromShellCommandline($command);
                $process->setWorkingDirectory($workspacePath);
                $process->setTimeout(15);
                $process->run();
                return $process->getOutput() ?: $process->getErrorOutput() ?: 'Command completed with no output.';
            } catch (\Throwable $e) {
                return 'Error executing local fallback: ' . $e->getMessage();
            }
        }

        $containerName = 'vl_ws_' . $workspace->id;
        $process = new Process([
            $this->dockerCmd(), 'exec', '-w', '/home/coder/' . $workspace->slug, $containerName,
            'timeout', '15', 'bash', '-c', $command
        ]);
        $process->setTimeout(20);
        $process->run();

        return $process->getOutput() ?: $process->getErrorOutput() ?: 'Command completed with no output.';
    }

}
