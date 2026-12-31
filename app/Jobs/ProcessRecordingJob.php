<?php

namespace App\Jobs;

use App\Models\Recording;
use App\Models\User;
use App\Notifications\RecordingReadyNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification;

class ProcessRecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 300;

    public function __construct(public readonly int $recordingId) {}

    public function handle(): void
    {
        $recording = Recording::findOrFail($this->recordingId);

        if (!in_array($recording->status, ['recording', 'processing'], true)) return;
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $path = $recording->storage_path;
        if (!$path || !str_starts_with($path, 'recordings/') || !$disk->exists($path)
            || !$disk->size($path) || !in_array($disk->mimeType($path), ['video/mp4', 'video/webm'], true)) {
            throw new \RuntimeException('A private MP4 or WebM recording is required for review.');
        }
        $changed = Recording::whereKey($recording->id)->whereIn('status', ['processing', 'recording'])
            ->update(['status' => 'pending_approval']);
        if (!$changed) return;
        $recording->refresh();

        // Notify all admins
        $admins = User::where('role', 'admin')->get();
        Notification::send($admins, new RecordingReadyNotification($recording));
    }

    public function failed(\Throwable $e): void
    {
        Recording::whereKey($this->recordingId)->whereIn('status', ['recording', 'processing'])->update(['status' => 'failed']);
    }
}