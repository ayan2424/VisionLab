<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Services\AiService;
use App\Services\CodeServerManager;
use Illuminate\Http\Request;

class LabRoomController extends Controller
{
    public function __construct(private CodeServerManager $manager) {}

    private function labs(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->isInstructor(), 403);

        return Workspace::where('status', 'running')
            ->when(!$user->isAdmin(), fn ($query) => $query->whereHas('course',
                fn ($course) => $course->where('instructor_id', $user->id)))
            ->with(['owner:id,name', 'course:id,title', 'assignment'])
            ->withCount(['pendingPatches' => fn ($q) => $q->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))]);
    }

    private function readings(Workspace $lab): array
    {
        $stats = $this->manager->getStats($lab);

        return [
            'id' => (string) $lab->id,
            'studentName' => $lab->owner?->name,
            'workspaceSlug' => $lab->slug,
            'course' => $lab->course?->title ?? 'Personal workspace',
            'language' => $lab->language,
            'status' => $lab->assignment?->is_locked ? 'exam_locked' :
                ($lab->pending_patches_count ? 'reviewing_patch' : 'running'),
            'pending' => $lab->pending_patches_count,
            'cpu' => $stats['CPUPerc'] ?? 'Unavailable',
            'memory' => $stats['MemUsage'] ?? 'Unavailable',
            'lastHeartbeat' => $lab->heartbeat_at?->toIso8601String(),
            'assistantEnabled' => $lab->permitsAi() && filled(config('visionlab.ai.api_key')),
        ];
    }

    public function index(Request $request)
    {
        $labs = $this->labs($request)->orderBy('id')->paginate(6);
        $seats = [];
        $offline = 0;
        foreach ($labs as $lab) {
            if (!$this->manager->getStatus($lab)['running']) {
                $offline++;
                continue;
            }
            $seats[] = $this->readings($lab);
        }
        return response()->json([
            'seats' => $seats, 'offline' => $offline, 'pages' => $labs->lastPage(),
            'observed' => now()->toIso8601String(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function ask(Request $request, string $slug, AiService $ai)
    {
        $question = $request->validate(['question' => 'required|string|max:1000'])['question'];
        $workspace = $this->labs($request)->where('slug', $slug)->firstOrFail();
        abort_unless($workspace->permitsAi(), 403);
        if (!config('visionlab.ai.api_key')) {
            return response()->json(['message' => 'The AI provider is not configured.'], 503);
        }
        abort_unless($this->manager->getStatus($workspace)['running'], 409);
        $measurements = collect($this->readings($workspace))->only(['cpu', 'memory', 'pending', 'lastHeartbeat', 'language', 'status']);
        try {
            $reply = $ai->getDirectCompletion(
                'Explain only the supplied lab readings. Separate measurements from advice. Never infer authorship, misconduct or unreported actions. No tools are available.',
                json_encode(['readings' => $measurements, 'question' => $question], JSON_THROW_ON_ERROR)
            );
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'The AI provider could not answer. Please retry.'], 502);
        }
        return response()->json(['reply' => $reply, 'observed' => now()->toIso8601String()]);
    }
}
