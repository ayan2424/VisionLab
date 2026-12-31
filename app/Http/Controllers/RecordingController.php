<?php

namespace App\Http\Controllers;

use App\Models\Recording;
use App\Notifications\RecordingApprovedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Storage};
use Inertia\Inertia;

class RecordingController extends Controller
{
    public function review(Recording $recording)
    {
        $this->authorize('approve', $recording);
        return Inertia::render('Admin/Recording', ['recording' => $recording->only('id', 'room_slug', 'status')]);
    }

    public function decide(Request $request, Recording $recording)
    {
        $this->authorize('approve', $recording);
        $decision = $request->validate(['status' => 'required|in:approved,rejected'])['status'];
        DB::transaction(function () use ($request, $recording, $decision) {
            $row = Recording::lockForUpdate()->findOrFail($recording->id);
            abort_unless($row->status === 'pending_approval', 409);
            $row->update([
                'status' => $decision,
                'approved_by' => $decision === 'approved' ? $request->user()->id : null,
                'approved_at' => $decision === 'approved' ? now() : null,
            ]);
            $row->auditLogs()->create(['user_id' => $request->user()->id, 'action' => $decision]);
        });
        if ($decision === 'approved') $recording->user->notify(new RecordingApprovedNotification($recording->refresh()));
        return back();
    }

    public function play(Recording $recording)
    {
        $this->authorize('view', $recording);
        $path = $recording->storage_path;
        $disk = Storage::disk('local');
        abort_unless(($recording->status === 'approved' || ($recording->status === 'pending_approval' && request()->user()->isAdmin()))
            && $path && str_starts_with($path, 'recordings/') && $disk->exists($path), 404);
        return response()->file($disk->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
