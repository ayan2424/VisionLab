<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AdminAuditController extends Controller
{
    public function index(Request $request)
    {
        $query = AuditLog::with('actor');

        if ($request->has('action') && $request->action !== '') {
            $query->where('action', 'like', '%' . $request->action . '%');
        }

        if ($request->has('user_id') && $request->user_id !== '') {
            $query->where('actor_id', $request->user_id);
        }

        $audits = $query->latest()->orderByDesc('id')->paginate(50)->withQueryString();

        $filters = $request->only(['action', 'user_id']);
        return Inertia::render('Admin/Audits/Index', compact('audits', 'filters'));
    }
}
