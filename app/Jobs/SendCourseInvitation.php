<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CourseInvitation;
use App\Notifications\CourseInvite;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;
use Throwable;

final class SendCourseInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $id, public string $revision) {}

    public function handle(): void
    {
        $invite = CourseInvitation::with('course')->where('revision', $this->revision)->find($this->id);
        if (! $invite?->pending() || $invite->delivery !== 'queued') {
            return;
        }
        Notification::route('mail', $invite->email)->notify(new CourseInvite($invite));
        $this->record(in_array(config('mail.default'), ['log', 'array'], true) ? 'local only' : 'sent to transport');
    }

    public function failed(Throwable $exception): void
    {
        $this->record('failed');
    }

    private function record(string $status): void
    {
        CourseInvitation::whereKey($this->id)->where('revision', $this->revision)->update(['delivery' => $status]);
    }
}
