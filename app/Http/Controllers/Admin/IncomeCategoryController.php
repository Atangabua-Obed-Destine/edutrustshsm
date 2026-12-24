<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\IncomeCategory;
use App\Support\StockName;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;

class IncomeCategoryController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'income-category';

    public function index()
    {
        $categories = IncomeCategory::orderBy('title')->get();
        return view('admin.account.income-category.index', compact('categories'));
    }

    public function store(Request $request)
    {
        $request->merge(['title' => StockName::keep($request->input('title'))]);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:191', 'unique:income_categories,title'],
        ]);

        $category = IncomeCategory::create([
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']),
            'status' => true,
        ]);


        return redirect()->route('admin.account.income-category.index')
            ->with('success', __('Income category created successfully.'));
    }

    public function update(Request $request, IncomeCategory $income_category)
    {
        $request->merge(['title' => StockName::keep($request->input('title'))]);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:191', 'unique:income_categories,title,' . $income_category->id],
            'status' => ['required', 'boolean'],
        ]);

        $old = $income_category->toArray();
        $income_category->update([
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']),
            'status' => $validated['status'],
        ]);


        return redirect()->route('admin.account.income-category.index')
            ->with('success', __('Income category updated successfully.'));
    }

    public function destroy(IncomeCategory $income_category)
    {
        // The rows would go with it at database level, where no observer
        // runs: the ledger entries and account movements would stay behind
        // for money the books no longer show. Deactivate it instead.
        if (\App\Models\Income::where('category_id', $income_category->id)->exists()) {
            return back()->with('error', __('This category has recorded incomes, so it cannot be deleted. Deactivate it instead.'));
        }

        $income_category->delete();


        return redirect()->route('admin.account.income-category.index')
            ->with('success', __('Income category deleted successfully.'));
    }
}
