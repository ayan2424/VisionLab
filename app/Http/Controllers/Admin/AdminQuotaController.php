<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WorkspaceQuota;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AdminQuotaController extends Controller
{
    public function index()
    {
        $quotas = WorkspaceQuota::orderBy('scope')->get();
        return Inertia::render('Admin/Quotas/Index', ['quotas' => $quotas, 'diskDriver' => config('visionlab.quota_volume_driver')]);
    }

    public function updateGlobal(Request $request)
    {
        $request->validate([
            'quotas' => 'required|array',
            'quotas.*.id' => 'required|exists:workspace_quotas,id',
            'quotas.*.max_workspaces' => 'required|integer|min:1',
            'quotas.*.memory_mb' => 'required|integer|min:32',
            'quotas.*.cpu_shares' => 'required|integer|between:2,262144',
            'quotas.*.disk_mb' => 'required|integer|min:1',
            'quotas.*.timeout_minutes' => 'required|integer|min:5',
        ]);

        foreach ($request->quotas as $qData) {
            $quota = WorkspaceQuota::find($qData['id']);
            $oldData = $quota->toArray();
            
            $quota->update([
                'max_workspaces' => $qData['max_workspaces'],
                'memory_mb' => $qData['memory_mb'],
                'cpu_shares' => $qData['cpu_shares'],
                'disk_mb' => $qData['disk_mb'],
                'timeout_minutes' => $qData['timeout_minutes'],
            ]);

            AuditLog::record('admin_updated_quota', 'WorkspaceQuota', $quota->id, $oldData, $quota->fresh()->toArray());
        }

        return back()->with('success', 'Quotas updated successfully.');
    }
}
