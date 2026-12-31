<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeeChallan;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AdminFeeChallanController extends Controller
{
    public function index()
    {
        $challans = FeeChallan::with('user')->latest()->get();
        $rows = $challans->map(fn ($c) => [
            'id' => $c->id, 'challan_number' => $c->challan_number, 'student' => $c->user?->name ?? '—',
            'amount' => number_format((float) $c->amount), 'due_date' => substr((string) $c->due_date, 0, 10),
            'status' => $c->status ?? 'unpaid',
        ])->values()->all();
        return Inertia::render('Admin/Erp/ResourceIndex', [
            'title' => 'Fee Challans',
            'subtitle' => 'Issue and inspect student tuition & lab fee vouchers.',
            'basePath' => '/admin/challans',
            'createLabel' => 'Issue Challan',
            'canEdit' => true,
            'canView' => true,
            'canDelete' => true,
            'columns' => [
                ['key' => 'challan_number', 'label' => 'Voucher #', 'mono' => true],
                ['key' => 'student', 'label' => 'Student'],
                ['key' => 'amount', 'label' => 'Amount', 'mono' => true],
                ['key' => 'due_date', 'label' => 'Due Date', 'mono' => true],
                ['key' => 'status', 'label' => 'Status', 'badge' => true],
            ],
            'rows' => $rows,
        ]);
    }

    public function show(FeeChallan $challan)
    {
        $challan->load('user');
        return Inertia::render('Admin/Erp/ChallanShow', compact('challan'));
    }

    public function edit(FeeChallan $challan)
    {
        abort_if($challan->status === 'paid', 409, 'Paid vouchers cannot be modified.');
        return $this->form($challan);
    }

    public function create()
    {
        return $this->form(null);
    }

    private function form(?FeeChallan $challan)
    {
        $students = \App\Models\User::where('role', 'student')->orderBy('name')->get(['id', 'name', 'student_id']);
        return Inertia::render('Admin/Erp/ResourceForm', [
            'title' => $challan ? 'Edit Fee Challan' : 'Issue Fee Challan',
            'subtitle' => 'Generate a new tuition or laboratory fee voucher.',
            'submitUrl' => $challan ? '/admin/challans/'.$challan->id : '/admin/challans',
            'method' => $challan ? 'put' : 'post',
            'cancelUrl' => '/admin/challans',
            'fields' => [
                ['name' => 'user_id', 'label' => 'Student', 'type' => 'select', 'required' => true,
                 'options' => $students->map(fn ($s) => ['value' => $s->id, 'label' => "{$s->name} (" . ($s->student_id ?? 'ID') . ")"])->values()->all()],
                ['name' => 'challan_number', 'label' => 'Challan Number', 'type' => 'text', 'required' => true, 'placeholder' => 'CH-2026-0001'],
                ['name' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true],
                ['name' => 'late_fee', 'label' => 'Late Surcharge', 'type' => 'number'],
                ['name' => 'due_date', 'label' => 'Due Date', 'type' => 'date', 'required' => true],
            ],
            'initialValues' => $challan?->only(['user_id', 'challan_number', 'amount', 'late_fee', 'due_date']) ?? ['user_id' => '', 'challan_number' => '', 'amount' => 0, 'late_fee' => 0, 'due_date' => ''],
        ]);
    }

    private function values(Request $request, ?FeeChallan $challan = null): array
    {
        $unique = \Illuminate\Validation\Rule::unique('fee_challans', 'challan_number');
        if ($challan) {
            $unique->ignore($challan);
        }
        $values = $request->validate([
            'user_id' => ['required', \Illuminate\Validation\Rule::exists('users', 'id')->where('role', 'student')],
            'challan_number' => ['required', 'string', 'max:150', $unique],
            'amount' => 'required|numeric|min:0|max:99999999.99',
            'late_fee' => 'nullable|numeric|min:0|max:99999999.99',
            'due_date' => 'required|date',
        ]);
        $values['late_fee'] ??= 0;
        return $values;
    }

    public function update(Request $request, FeeChallan $challan)
    {
        $values = $this->values($request, $challan);
        abort_if($challan->status === 'paid', 409);
        \Illuminate\Support\Facades\DB::transaction(function () use ($challan, $values) {
            $locked = FeeChallan::lockForUpdate()->findOrFail($challan->id);
            abort_if($locked->status === 'paid', 409);
            $before = $locked->toArray();
            $locked->update($values);
            \App\Models\AuditLog::record('challan_updated', 'FeeChallan', $locked->id, $before, $locked->toArray());
        });
        return redirect()->route('admin.challans.index')->with('success', 'Fee challan updated.');
    }

    public function destroy(FeeChallan $challan)
    {
        abort_unless(FeeChallan::whereKey($challan->id)->where('status', '!=', 'paid')->delete(), 409);
        \App\Models\AuditLog::record('challan_deleted', 'FeeChallan', $challan->id, $challan->toArray());
        return redirect()->route('admin.challans.index')->with('success', 'Fee challan deleted.');
    }

    public function store(Request $request)
    {
        $validated = $this->values($request);
        FeeChallan::create($validated);
        return redirect()->route('admin.challans.index')->with('success', 'Fee Challan created successfully.');
    }
}
