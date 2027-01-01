<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendCourseInvitation;
use App\Models\Course;
use App\Models\CourseInvitation;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class CourseInvitations
{
    public function send(Course $course, string $email, bool $resend = false, bool $preview = false): string
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid email';
        }

        $result = DB::transaction(function () use ($course, $email, $resend, $preview) {
            Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
            $user = User::whereRaw('lower(email) = ?', [$email])->first();
            if ($user && (! $user->isStudent() || ! $user->isActive())) {
                return 'ineligible';
            }
            if ($user && $course->isEnrolled($user)) {
                return 'already enrolled';
            }
            $invite = CourseInvitation::where('course_id', $course->id)->where('email', $email)->lockForUpdate()->first();
            if ($invite?->pending() && ! $resend) {
                return 'pending';
            }
            if ($preview) {
                return 'ready';
            }
            $invite ??= new CourseInvitation(['course_id' => $course->id, 'email' => $email]);
            $invite->state = 'pending';
            $invite->delivery = 'queued';
            $invite->revision = (string) Str::uuid();
            $invite->expires_at = now()->addDays(7);
            $invite->save();
            AuditService::log('course.invited', 'CourseInvitation', $invite->id);

            return $invite;
        });
        if (is_string($result)) {
            return $result;
        }
        try {
            SendCourseInvitation::dispatch($result->id, $result->revision);
        } catch (Throwable $error) {
            report($error);
            CourseInvitation::whereKey($result->id)->where('revision', $result->revision)->update(['delivery' => 'failed']);

            return 'delivery failed';
        }

        return 'invited';
    }

    public function accept(CourseInvitation $invite, User $user): void
    {
        abort_unless($user->isStudent() && $user->isActive() && $user->hasVerifiedEmail()
            && strtolower($user->email) === $invite->email, 403);
        abort_unless($invite->pending() && $invite->course->is_active, 410);
        Enrollment::updateOrCreate(['course_id' => $invite->course_id, 'student_id' => $user->id],
            ['status' => 'active', 'enrolled_at' => now()]);
        $invite->state = 'accepted';
        $invite->save();
        AuditService::log('course.accepted', 'CourseInvitation', $invite->id);
    }
}
