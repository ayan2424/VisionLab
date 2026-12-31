<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class DashboardHistory
{
    // Save the latest observed value per visit day. A missing day is not a zero.
    public static function observe(User $user, array $metrics): array
    {
        $identity = ['user_id' => $user->id, 'role' => $user->role];
        $today = today();
        DB::table('dashboard_observations')->upsert([
            ...$identity, 'day' => $today->toDateString(), 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR),
        ], ['user_id', 'role', 'day'], ['metrics']);
        return DB::table('dashboard_observations')->where($identity)
            ->whereBetween('day', [$today->copy()->subDays(13)->toDateString(), $today->toDateString()])
            ->orderBy('day')->get()->map(fn ($row) => [
                'day' => $row->day, 'values' => json_decode($row->metrics, true, 512, JSON_THROW_ON_ERROR),
            ])->all();
    }
}
