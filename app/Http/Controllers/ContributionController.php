<?php

namespace App\Http\Controllers;

use App\Models\AiActionsLog;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * ContributionController — Provides 365-day contribution heatmap data
 * and activity metrics for user profiles.
 */
class ContributionController extends Controller
{
    /** GET /api/contributions — 365-day heatmap data for the authenticated user */
    public function heatmap(Request $request): JsonResponse
    {
        $user = Auth::user();
        $targetId = $request->query('user_id', $user->id);

        // Only admins can view other users' heatmaps
        if ((int) $targetId !== $user->id && !$user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $zone = \App\Models\NotificationPreference::where('user_id', $targetId)->value('timezone') ?? config('app.timezone');
        $today = now($zone)->startOfDay();
        $startDate = $today->copy()->subDays(365)->setTimezone(config('app.timezone'));

        // Convert event times before grouping. A fixed UTC offset fails across DST changes.
        $byDay = static function ($query, string $field) use ($startDate, $zone): array {
            $counts = [];
            foreach ($query->whereBetween($field, [$startDate, now()])->select(['id', $field])->lazyById() as $record) {
                $day = $record->{$field}->copy()->setTimezone($zone)->toDateString();
                $counts[$day] = ($counts[$day] ?? 0) + 1;
            }
            return $counts;
        };
        $submissions = $byDay(Submission::where('student_id', $targetId), 'submitted_at');
        $aiActions = $byDay(AiActionsLog::where('user_id', $targetId), 'created_at');

        // Merge into single heatmap
        $heatmap = [];
        for ($i = 365; $i >= 0; $i--) {
            $date = $today->copy()->subDays($i)->format('Y-m-d');
            $submissionCount = $submissions[$date] ?? 0;
            $aiCount = $aiActions[$date] ?? 0;
            $total = $submissionCount + $aiCount;

            $heatmap[] = [
                'date'        => $date,
                'count'       => $total,
                'submissions' => $submissionCount,
                'ai_actions'  => $aiCount,
                'level'       => $this->intensityLevel($total),
            ];
        }

        // Streak calculation
        $streak = 0;
        $maxStreak = 0;
        for ($i = 0; $i < count($heatmap); $i++) {
            if ($heatmap[$i]['count'] > 0) {
                $streak++;
                $maxStreak = max($maxStreak, $streak);
            } else {
                $streak = 0;
            }
        }

        return response()->json([
            'heatmap'     => $heatmap,
            'current_streak' => $streak,
            'max_streak'     => $maxStreak,
            'total_contributions' => array_sum(array_column($heatmap, 'count')),
        ]);
    }

    private function intensityLevel(int $count): int
    {
        return match (true) {
            $count === 0 => 0,
            $count <= 2  => 1,
            $count <= 5  => 2,
            $count <= 10 => 3,
            default      => 4,
        };
    }
}
