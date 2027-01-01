<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Submission;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class PublicProfileController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $student = $request->user();
        abort_unless($student->isStudent() && $student->isActive() && ! $request->session()->has('impersonator_id'), 403);
        $data = $request->validate([
            'published' => 'required|boolean',
            'activity' => 'sometimes|boolean',
            'projects' => 'sometimes|array|max:20',
            'projects.*' => 'integer|distinct',
        ]);
        $ids = $data['published'] ? ($data['projects'] ?? []) : [];
        // Snapshot only the selected labels. Later renames require new consent.
        $projects = $student->workspaces()->whereIn('id', $ids)->get(['id', 'name', 'language']);
        if ($projects->count() !== count($ids)) {
            throw ValidationException::withMessages(['projects' => 'Choose only your own current projects.']);
        }
        DB::transaction(function () use ($student, $data, $projects) {
            $student->portfolio_key = $data['published'] ? ($student->portfolio_key ?? (string) Str::uuid()) : null;
            $student->portfolio_projects = $projects->toArray();
            $student->portfolio_activity = $data['published'] && ($data['activity'] ?? false);
            $student->save();
            AuditService::log($data['published'] ? 'portfolio.published' : 'portfolio.withdrawn', 'User', $student->id, newState: ['projects' => $projects->count(), 'activity' => $student->portfolio_activity]);
        });

        return back()->with('success', $data['published'] ? 'Portfolio published.' : 'Your portfolio is private.');
    }

    public function show(Request $request, string $key): Response
    {
        $student = User::where('portfolio_key', $key)->where('role', 'student')->where('status', 'active')->firstOrFail();
        $projects = collect($student->portfolio_projects)->map(fn ($project) => ['name' => $project['name'], 'language' => $project['language']]);
        $heatmap = [];
        $schedule = [];
        if ($student->portfolio_activity) {
            $events = Submission::where('student_id', $student->id)->whereBetween('submitted_at', [now()->subDays(59)->startOfDay(), now()])->pluck('submitted_at');
            foreach ($events as $time) {
                $day = $time->toDateString();
                $heatmap[$day] = ($heatmap[$day] ?? 0) + 1;
                $slot = ['Night', 'Morning', 'Afternoon', 'Evening'][intdiv($time->hour, 6)];
                $schedule[$slot] = ($schedule[$slot] ?? 0) + 1;
            }
            ksort($heatmap);
            arsort($schedule);
            foreach ($schedule as $slot => $count) {
                $schedule[$slot] = round(100 * $count / $events->count());
            }
        }
        $response = Inertia::render('Public/Portfolio', [
            'user' => $student->only(['name', 'xp', 'level', 'rank_title', 'current_streak']),
            'projects' => $projects,
            'techStack' => $projects->countBy('language')->map(fn ($count, $language) => compact('language', 'count'))->values(),
            'schedulePercentages' => $schedule,
            'dominantTime' => array_key_first($schedule) ?? 'No submissions',
            'totalWorkspaces' => $projects->count(),
            'badges' => $student->badges()->latest('earned_at')->get(['name'])->values()->map(fn ($badge, $index) => ['id' => $index, 'name' => $badge->name]),
            'heatmapData' => $heatmap,
            'activity' => (bool) $student->portfolio_activity,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, noarchive');
        $response->headers->set('Referrer-Policy','no-referrer');

        return $response;
    }
}
