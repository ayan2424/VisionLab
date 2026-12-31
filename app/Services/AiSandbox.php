<?php

namespace App\Services;

use App\Models\Workspace;
use App\Models\AiSnapshot;
use App\Models\AiPendingPatch;
use App\Models\AiActionsLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\Process\Process;

class AiSandbox
{
    private CodeServerManager $manager;

    public function __construct(CodeServerManager $manager)
    {
        $this->manager = $manager;
    }

    /**
     * Read a file securely from the workspace.
     */
    public function readFile(Workspace $workspace, string $relativePath): ?string
    {
        return $this->manager->readFile($workspace, $relativePath);
    }

    /**
     * List a directory securely within the workspace.
     */
    public function listDirectory(Workspace $workspace, string $relativePath = ''): array
    {
        return $this->manager->listFiles($workspace, $relativePath);
    }

    /** Search the same authorized project files the agent can read, including Docker volumes. */
    public function searchCodebase(Workspace $workspace, string $query): array
    {
        if (trim($query) === '' || !$workspace->permitsAi()) return [];
        $results = [];
        foreach ($this->manager->listFiles($workspace) as $entry) {
            $path = $entry['path'];
            if ($entry['type'] !== 'file' || preg_match('~(^|/)(\.|node_modules/|vendor/|__pycache__/|venv/|dist/|build/)~i', $path)
                || $this->manager->sanitizeWorkspaceRelativePath($path) !== $path) continue;
            $content = $this->manager->readFile($workspace, $path);
            if ($content === null || str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) continue;
            foreach (explode("\n", $content) as $index => $line) {
                $position = mb_stripos($line, $query);
                if ($position === false) continue;
                $results[] = ['file' => $path, 'line' => $index + 1, 'content' => mb_substr($line, max(0, $position - 120), 500)];
                if (count($results) >= 50) return $results;
            }
        }
        return $results;
    }

    /**
     * Prepare a patch to be reviewed by the user.
     */
    public function preparePatch(Workspace $workspace, ?int $sessionId, string $relativePath, string $searchBlock, string $replaceBlock): ?array
    {
        // Sandbox check: Prevent AI from touching critical internal directories
        $normalizedPath = strtolower(str_replace('\\', '/', $relativePath));
        $blocked = ['.env', 'vendor/', 'storage/', 'bootstrap/', 'node_modules/', '.git/'];
        foreach ($blocked as $pattern) {
            if (str_contains($normalizedPath, $pattern)) {
                return ['error' => "Security Sandbox: AI is not permitted to modify {$pattern}"];
            }
        }

        if (!$workspace->permitsAi() || $this->manager->sanitizeWorkspaceRelativePath($relativePath) !== $relativePath) {
            return ['error' => 'This workspace or path does not permit a patch.'];
        }
        $current = $this->readFile($workspace, $relativePath);
        $currentContent = $current ?? '';
        if ($searchBlock === '') {
            if ($current !== null) {
                return ['error' => 'Choose an exact search block for an existing file.'];
            }
            $patchedContent = $replaceBlock;
        } else {
            $offset = strpos($currentContent, $searchBlock);
            if ($offset === false || strpos($currentContent, $searchBlock, $offset + 1) !== false) {
                return ['error' => 'Choose one exact, unique search block.'];
            }
            $patchedContent = substr_replace($currentContent, $replaceBlock, $offset, strlen($searchBlock));
        }
        if ($patchedContent === $currentContent) {
            return ['error' => 'The patch would not change any content.'];
        }

        // Generate unified diff
        $diffOutput = '';
        try {
            $tmpOriginal = tempnam(sys_get_temp_dir(), 'orig_');
            $tmpPatched = tempnam(sys_get_temp_dir(), 'patch_');
            file_put_contents($tmpOriginal, $currentContent);
            file_put_contents($tmpPatched, $patchedContent);

            $process = new Process(['diff', '-u', $tmpOriginal, $tmpPatched]);
            $process->run();
            $diffOutput = $process->getOutput();

            unlink($tmpOriginal);
            unlink($tmpPatched);
        } catch (\Throwable $e) {
            Log::info("Command-line diff failed, falling back to native diffing.");
        }

        if (empty($diffOutput)) {
            $diffOutput = $this->getPhpNativeDiff($currentContent, $patchedContent);
        }

        // Store pending patch
        $patch = AiPendingPatch::create([
            'workspace_id'     => $workspace->id,
            'session_id'       => $sessionId,
            'file_path'        => $relativePath,
            'original_content' => $currentContent,
            'original_hash' => $current === null ? 'absent' : hash('sha256', $current),
            'patched_hash' => hash('sha256', $patchedContent),
            'patched_content'  => $patchedContent,
            'diff'             => $diffOutput,
            'status'           => 'pending',
            'created_by'       => Auth::id() ?? $workspace->student_id ?? 1,
        ]);

        return [
            'patch_id' => $patch->id,
            'diff'     => $diffOutput
        ];
    }

    /**
     * Apply an approved patch.
     */
    public function applyPatch(AiPendingPatch $patch): bool
    {
        return $this->review($patch, false);
    }

    public function rollbackPatch(AiPendingPatch $patch): bool
    {
        return $this->review($patch, true);
    }

    private function review(AiPendingPatch $proposal, bool $rollback): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($proposal, $rollback) {
            $workspace = Workspace::lockForUpdate()->findOrFail($proposal->workspace_id);
            $patch = AiPendingPatch::lockForUpdate()->findOrFail($proposal->id);
            if ($patch->workspace_id !== $workspace->id || !$workspace->permitsAi()
                || !Auth::user()?->can('writeFiles', $workspace)
                || ($rollback ? !$patch->isApproved() : !$patch->canBeReviewed())) {
                return false;
            }
            $created = $patch->original_hash === 'absent';
            $expected = $rollback ? $patch->patched_content : ($created ? null : $patch->original_content);
            $target = $rollback ? $patch->original_content : $patch->patched_content;
            if ($this->readFile($workspace, $patch->file_path) !== $expected) {
                return false;
            }
            // Rolling back a newly created file requires a separately reviewed deletion.
            if ($rollback && $created) {
                return false;
            }
            $patch->update([
                'status' => $rollback ? 'rejected' : 'approved',
                'reviewer_id' => Auth::id(), 'reviewed_at' => now(),
            ]);
            AiSnapshot::create([
                'workspace_id' => $workspace->id, 'file_path' => $patch->file_path,
                'content' => $expected ?? '', 'created_by' => Auth::id(),
            ]);
            AiActionsLog::create([
                'user_id' => Auth::id(), 'workspace_id' => $workspace->id,
                'workspace_ref' => 'ws-'.$workspace->id,
                'action_type' => $rollback ? 'rollback_patch' : 'apply_patch',
                'file_path' => $patch->file_path, 'diff_summary' => 'Review #'.$patch->id,
                'mode' => 'AGENT',
            ]);
            if (!$this->manager->replaceReviewedFile($workspace, $patch->file_path, $expected, $target)) {
                abort(409, 'File changed or unavailable. Refresh and review again.');
            }
            return true;
        });
    }

    /**
     * Generate native line-by-line diff.
     */
    private function getPhpNativeDiff(string $old, string $new): string
    {
        $oldLines = explode("\n", $old);
        $newLines = explode("\n", $new);
        $diff = [];
        
        $i = 0; $j = 0;
        while ($i < count($oldLines) || $j < count($newLines)) {
            if (isset($oldLines[$i]) && isset($newLines[$j]) && $oldLines[$i] === $newLines[$j]) {
                $diff[] = ' ' . $oldLines[$i];
                $i++;
                $j++;
            } else {
                if (isset($oldLines[$i])) {
                    $diff[] = '-' . $oldLines[$i];
                    $i++;
                }
                if (isset($newLines[$j])) {
                    $diff[] = '+' . $newLines[$j];
                    $j++;
                }
            }
        }
        return implode("\n", $diff);
    }
}
