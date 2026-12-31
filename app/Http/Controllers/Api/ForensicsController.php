<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Models\SubmissionForensic;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ForensicsController extends Controller
{
    /**
     * POST /api/workspace/{slug}/forensics/sync
     * Receives telemetry from the VS Code extension about human vs AI contribution.
     */
    public function sync(string $slug, Request $request): JsonResponse
    {
        $stripped = str_starts_with($slug, 'ws-') ? substr($slug, 3) : $slug;

        $workspace = ctype_digit($stripped)
            ? (Workspace::find((int) $stripped) ?? Workspace::where('slug', $slug)->firstOrFail())
            : Workspace::where('slug', $slug)->firstOrFail();

        $this->authorize('access', $workspace);
        abort_unless($workspace->student_id === $request->user()->id, 403);

        $validated = $request->validate([
            'submission_id' => 'sometimes|integer|min:1',
            'humanKeystrokeDelta' => 'required|integer|min:0|max:1000000',
            'aiInjectedCharDelta' => 'required|integer|min:0|max:1000000',
            'pastedCharDelta'     => 'sometimes|integer|min:0|max:1000000',
            'pasteEventDelta'     => 'sometimes|integer|min:0|max:1000000',
            'focusLossDelta'      => 'sometimes|integer|min:0|max:1000000',
            'idleSecondsDelta'    => 'sometimes|integer|min:0|max:1000000',
        ]);

        if (!$workspace->course_id || !$workspace->assignment_id) {
            return response()->json(['status' => 'ignored', 'reason' => 'No linked assignment']);
        }

        return DB::transaction(function () use ($workspace, $validated) {
            $submission = Submission::where('student_id', $workspace->student_id)
                ->where('assignment_id', $workspace->assignment_id)
                ->whereHas('assignment', fn ($q) => $q->where('course_id', $workspace->course_id))
                ->where('status', 'in_progress')->whereNull('submitted_at')
                ->when(isset($validated['submission_id']), fn ($q) => $q->whereKey($validated['submission_id']))
                ->lockForUpdate()->first();

            if (!$submission || ($submission->workspace_id && $submission->workspace_id !== $workspace->id)) {
                return response()->json(['status' => 'ignored', 'reason' => 'No matching active attempt']);
            }

            $record = SubmissionForensic::firstOrNew(['submission_id' => $submission->id]);
            abort_if($record->workspace_id && $record->workspace_id !== $workspace->id, 409);
            $record->workspace_id = $workspace->id;
            $record->human_keystrokes += $validated['humanKeystrokeDelta'];
            $record->keystroke_count += $validated['humanKeystrokeDelta'];
            $record->ai_characters += $validated['aiInjectedCharDelta'];
            $record->pasted_count += $validated['pastedCharDelta'] ?? 0;
            $record->paste_char_total += $validated['pastedCharDelta'] ?? 0;
            $record->paste_event_count += $validated['pasteEventDelta'] ?? 0;
            $record->focus_loss_count += $validated['focusLossDelta'] ?? 0;
            $record->total_idle_seconds += $validated['idleSecondsDelta'] ?? 0;
            $record->recalculate();

            return response()->json(['status' => 'synced', 'forensics' => [
                'human_keystrokes' => $record->human_keystrokes,
                'ai_characters' => $record->ai_characters,
                'unknown_paste_characters' => $record->paste_char_total,
                'confidence' => 'unclassified',
            ]]);
        });
    }
}
