<?php

namespace App\Services;

use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

final class AssignmentSnapshot
{
    public function __construct(private CodeServerManager $files) {}

    public function capture(Workspace $workspace): array
    {
        if (!$this->files->isDockerAvailable() && (!$workspace->storage_path || !is_dir($workspace->storage_path))) {
            $this->fail('The assignment workspace is unavailable. Reopen the lab and retry.');
        }
        try {
            $files = $this->readSources($workspace);
            if (!$files || $files !== $this->readSources($workspace)) {
                $this->fail('No stable source files found. Save all files in the lab and retry.');
            }
            return $files;
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->fail('Unable to read the lab. Reopen it and retry. Your draft is unchanged.');
        }
    }

    private function readSources(Workspace $workspace): array
    {
        $files = [];
        $bytes = 0;
        foreach ($this->files->listFiles($workspace) as $entry) {
            $path = $entry['path'];
            if ($entry['type'] !== 'file' || preg_match('~(^|/)(\.|node_modules/|vendor/|__pycache__/|venv/|dist/|build/)~i', $path)) {
                continue;
            }
            if ($this->files->sanitizeWorkspaceRelativePath($path) !== $path || !mb_check_encoding($path, 'UTF-8')) {
                $this->fail('A source file has an unsupported name. Rename it and retry.');
            }
            $content = $this->files->readFile($workspace, $path);
            if ($content === null) {
                $this->fail('A source file was unreadable. Save all files and retry.');
            }
            if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
                $this->fail('This assignment accepts UTF-8 text files only. Check '.$path.'.');
            }
            $bytes += strlen($content);
            if (count($files) >= 250 || $bytes > 4194304) {
                $this->fail('The submission exceeds 250 source files or 4 MiB.');
            }
            $files[] = compact('path', 'content');
        }
        usort($files, fn ($a, $b) => strcmp($a['path'], $b['path']));
        return $files;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['snapshot' => $message]);
    }
}
