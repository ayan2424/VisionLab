<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Assignment;
use App\Models\User;
use App\Notifications\AssignmentDueReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class AssignmentDueReminders extends Command
{
    protected $signature = 'assignments:due-reminders';

    protected $description = 'Process one reminder per eligible student, channel and deadline';

    public function handle(): int
    {
        $sent = $failed = 0;
        $assignments = Assignment::where('due_date', '>', now())->where('due_date', '<=', now()->addDay())
            ->whereHas('course', fn ($q) => $q->where('is_active', true))->with('course')->lazyById();
        foreach ($assignments as $assignment) {
            $students = $assignment->course->students()->where('users.status', 'active')->where('role', 'student')
                ->whereNotNull('email_verified_at')->with('notificationPreference')
                ->whereNotIn('users.id', $assignment->submissions()->select('student_id')->whereNotNull('submitted_at'))
                ->lazyById(100, 'users.id', 'id');
            foreach ($students as $student) {
                $prefs = $student->notificationPreference;
                if ($prefs && (! $prefs->isEventEnabled('assignment_due') || $prefs->isInQuietHours())) {
                    continue;
                }
                foreach (['mail', 'push'] as $channel) {
                    if ($prefs && ! $prefs->isChannelEnabled($channel)) {
                        continue;
                    }
                    if ($channel === 'push' && (! config('webpush.vapid.private_key') || ! $student->pushSubscriptions()->active()->exists())) {
                        continue;
                    }
                    try {
                        $sent += (int) $this->deliver($student, $assignment, $channel);
                    } catch (Throwable $e) {
                        report($e);
                        $failed++;
                    }
                }
            }
        }
        $this->info("Processed $sent reminders with $failed failures.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function deliver(User $student, Assignment $assignment, string $channel): bool
    {
        $key = ['user_id' => $student->id, 'assignment_id' => $assignment->id, 'channel' => $channel, 'deadline' => $assignment->due_date];
        $record = DB::table('reminder_deliveries')->where($key);
        $claim = ['state' => 'processing', 'updated_at' => now()];
        if (! DB::table('reminder_deliveries')->insertOrIgnore($key + $claim + ['created_at' => now()])
            && ! (clone $record)->where(fn ($q) => $q->where('state', 'failed')->orWhere(fn ($q) => $q->where('state', 'processing')->where('updated_at', '<', now()->subHour())))->update($claim)) {
            return false;
        }
        try {
            $student->notify(new AssignmentDueReminderNotification($assignment, $channel));
            $local = $channel === 'mail' && in_array(config('mail.default'), ['log', 'array'], true);
            $record->update(['state' => $local ? 'local' : 'dispatched', 'updated_at' => now()]);

            return true;
        } catch (Throwable $exception) {
            $record->update(['state' => 'failed', 'updated_at' => now()]);
            throw $exception;
        }
    }
}
