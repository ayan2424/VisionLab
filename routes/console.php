<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('submissions:check-late')->hourly();
Schedule::command('assignments:due-reminders')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('workspaces:stale-heartbeat')->everyFiveMinutes();
Schedule::command('workspaces:cleanup')->daily();
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('dashboard_observations')
    ->where('day', '<', today()->subDays(13)->toDateString())->delete())->daily();

Schedule::command('daily:update-streaks')->dailyAt('00:00');

Schedule::call(function () {
    $students = \App\Models\User::where('role', 'student')->where('status', 'active')
        ->whereNotNull('email_verified_at')->where('current_streak', '>', 0)
        ->whereHas('notificationPreference', fn ($q) => $q->where('event_prefs->login_streak', true))
        ->with('notificationPreference')->lazyById();
    foreach ($students as $student) {
        $prefs = $student->notificationPreference;
        $zone = $prefs->timezone ?? config('app.timezone');
        if (!$prefs->isInQuietHours() && $prefs->isChannelEnabled('push')
            && $student->last_activity_at?->copy()->setTimezone($zone)->isSameDay(now($zone)->subDay())) {
            $student->notify(new \App\Notifications\ScheduledReminderNotification(
                "Your login streak is {$student->current_streak} days. Sign in today to continue."
            ));
        }
    }
})->name('opt-in-login-reminders')->dailyAt('10:00')->withoutOverlapping();

Artisan::command('recordings:import {room} {file}', function () {
    $call = \Illuminate\Support\Facades\DB::table('workspace_calls')->where('room', $this->argument('room'))->first();
    $file = $this->argument('file');
    if (!$call || !is_file($file) || !is_readable($file) || !in_array(mime_content_type($file), ['video/webm', 'video/mp4'], true)) {
        $this->error('Provide a workspace call UUID and a readable WebM or MP4 file.');
        return 1;
    }
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    $path = $disk->putFile('recordings', new \Illuminate\Http\File($file));
    if (!$path) return 1;
    try {
        $recording = \App\Models\Recording::create([
            'room_slug' => $call->room, 'user_id' => $call->starter_id, 'status' => 'processing',
            'storage_path' => $path, 'started_at' => $call->created_at, 'ended_at' => $call->ended_at,
        ]);
    } catch (\Throwable $e) {
        $disk->delete($path);
        throw $e;
    }
    \App\Jobs\ProcessRecordingJob::dispatch($recording->id);
    $this->info('Imported recording #'.$recording->id);
    return 0;
})->purpose('Import an authorized Jibri recording into the private review queue');

Artisan::command('api:contract', function () {
    $this->getOutput()->write(\App\Support\ApiContract::export());
})->purpose('Print the public API route inventory in OpenAPI format');
