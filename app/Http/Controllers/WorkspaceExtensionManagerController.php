<?php

namespace App\Http\Controllers;

use App\Models\Extension;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WorkspaceExtensionManagerController extends Controller
{
    public function install(Request $request, Workspace $workspace, Extension $extension)
    {
        $user = Auth::user();
        
        // Ensure user is the instructor of the course this workspace belongs to
        if (!$user->isAdmin() && !($user->isInstructor() && $workspace->course?->instructor_id === $user->id)) {
            abort(403, 'Unauthorized to manage extensions for this workspace.');
        }

        abort_unless($extension->is_active, 422);
        return $this->sync($workspace, $extension, true);
    }

    public function uninstall(Request $request, Workspace $workspace, Extension $extension)
    {
        $user = Auth::user();
        
        if (!$user->isAdmin() && !($user->isInstructor() && $workspace->course?->instructor_id === $user->id)) {
            abort(403, 'Unauthorized to manage extensions for this workspace.');
        }

        return $this->sync($workspace, $extension, false);
    }

    private function sync(Workspace $workspace, Extension $extension, bool $enabled)
    {
        $workspace->extensions()->updateOrCreate(['extension_id' => $extension->id], [
            'is_enabled' => $enabled, 'sync_status' => 'pending', 'policy_source' => 'workspace',
        ]);
        if (!$workspace->isRunning()) {
            return back()->with('success', 'Extension policy saved for the next launch.');
        }
        \App\Jobs\SyncWorkspaceExtensions::dispatch($workspace->id);
        $status = $workspace->extensions()->where('extension_id', $extension->id)->value('sync_status');
        if ($status === 'failed') {
            return back()->withErrors(['extension' => 'The editor could not apply this change.']);
        }
        return back()->with('success', $status === 'synced' ? 'Extension policy applied.' : 'Extension sync queued.');
    }
}
