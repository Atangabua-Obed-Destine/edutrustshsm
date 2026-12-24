<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\DeductionType;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class DeductionTypeController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'deduction-type';

    public function index()
    {
        $items = DeductionType::orderBy('title')->get();
        $accounts = \App\Models\ChartOfAccount::postable()->where('class_number', 4)->orderBy('account_code')->get();

        return view('admin.hr.deduction-types.index', compact('items', 'accounts'));
    }

    public function store(Request $request)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:191'], 'liability_account_id' => ['nullable', \App\Models\ChartOfAccount::postableRule()->where('class_number', 4)]]);
        DeductionType::create($data + ['status' => true]);
        return back()->with('success', __('Deduction type created.'));
    }

    public function update(Request $request, DeductionType $deduction_type)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:191'], 'status' => ['required', 'boolean'], 'liability_account_id' => ['sometimes', 'nullable', \App\Models\ChartOfAccount::postableRule()->where('class_number', 4)]]);
        $deduction_type->update($data);
        return back()->with('success', __('Deduction type updated.'));
    }

    public function destroy(DeductionType $deduction_type)
    {
        $deduction_type->delete();
        return back()->with('success', __('Deduction type deleted.'));
    }
}
