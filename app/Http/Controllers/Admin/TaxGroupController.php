<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\TaxGroup;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class TaxGroupController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'tax-group';

    public function index()
    {
        $groups = TaxGroup::withCount('brackets')->orderBy('display_order')->get();
        return view('admin.hr.tax.groups.index', compact('groups'));
    }

    public function create()
    {
        return view('admin.hr.tax.groups.create');
    }

    public function store(Request $request)
    {
        $data = $this->validateGroup($request);
        $group = TaxGroup::create($data);
        return redirect()->route('admin.tax-groups.index')->with('success', __('Tax group created.'));
    }

    public function edit(TaxGroup $tax_group)
    {
        return view('admin.hr.tax.groups.edit', ['group' => $tax_group]);
    }

    public function update(Request $request, TaxGroup $tax_group)
    {
        $data = $this->validateGroup($request);
        $tax_group->update($data);
        return redirect()->route('admin.tax-groups.index')->with('success', __('Tax group updated.'));
    }

    public function destroy(TaxGroup $tax_group)
    {
        $tax_group->delete();
        return back()->with('success', __('Tax group deleted.'));
    }

    private function validateGroup(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'code' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:5000'],
            'is_progressive' => ['required', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            // Who the group's taxes are owed to, unless a bracket names its own.
            'liability_account_id' => ['sometimes', 'nullable', \App\Models\ChartOfAccount::postableRule()->where('class_number', 4)],
        ]);

        return ['display_order' => (int) ($data['display_order'] ?? 0), 'status' => true] + $data;
    }
}
