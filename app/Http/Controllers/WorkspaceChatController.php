<?php

namespace App\Http\Controllers;

use App\Events\ChatMessageSent;
use App\Models\{Workspace, ChatMessage};
use Illuminate\Http\{JsonResponse, Request};

class WorkspaceChatController extends Controller
{
    private function check(Workspace $workspace): void
    {
        $this->authorize('access', $workspace);
        abort_if($workspace->assignment_id && (!$workspace->assignment || $workspace->assignment->is_locked
            || $workspace->assignment->mode === 'exam'), 403);
    }

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->check($workspace);
        $after = $request->validate(['after' => 'sometimes|integer|min:0'])['after'] ?? null;
        $query = ChatMessage::where('workspace_id', $workspace->id)->with('user:id,name')->limit(50);
        $rows = $after === null ? $query->latest('id')->get()->reverse() : $query->where('id', '>', $after)->oldest('id')->get();
        return response()->json($rows->values()->map(fn ($row) => [
            'id' => $row->id, 'user_name' => $row->user->name, 'message' => $row->message,
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $this->check($workspace);
        $message = $request->validate(['message' => 'required|string|max:1500'])['message'];
        $user = $request->user();
        $row = ChatMessage::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'message' => $message]);
        try {
            event(new ChatMessageSent($workspace->id, $row->id, $user->id, $user->name, $message));
        } catch (\Throwable $e) {
            report($e);
        }
        return response()->json(['id' => $row->id], 201);
    }
}
