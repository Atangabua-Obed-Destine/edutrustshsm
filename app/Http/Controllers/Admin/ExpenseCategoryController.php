<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\ExpenseCategory;
use App\Support\StockName;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;

class ExpenseCategoryController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'expense-category';

    public function index()
    {
        $categories = ExpenseCategory::orderBy('title')->get();
        return view('admin.account.expense-category.index', compact('categories'));
    }

    public function store(Request $request)
    {
        $request->merge(['title' => StockName::keep($request->input('title'))]);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:191', 'unique:expense_categories,title'],
        ]);

        $category = ExpenseCategory::create([
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']),
            'status' => true,
        ]);


        return redirect()->route('admin.account.expense-category.index')
            ->with('success', __('Expense category created successfully.'));
    }

    public function update(Request $request, ExpenseCategory $expense_category)
    {
        $request->merge(['title' => StockName::keep($request->input('title'))]);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:191', 'unique:expense_categories,title,' . $expense_category->id],
            'status' => ['required', 'boolean'],
        ]);

        $old = $expense_category->toArray();
        $expense_category->update([
            'title' => $validated['title'],
            'slug' => Str::slug($validated['title']),
            'status' => $validated['status'],
        ]);


        return redirect()->route('admin.account.expense-category.index')
            ->with('success', __('Expense category updated successfully.'));
    }

    public function destroy(ExpenseCategory $expense_category)
    {
        // The rows would go with it at database level, where no observer
        // runs: the ledger entries and account movements would stay behind
        // for money the books no longer show. Deactivate it instead.
        if (\App\Models\Expense::where('category_id', $expense_category->id)->exists()) {
            return back()->with('error', __('This category has recorded expenses, so it cannot be deleted. Deactivate it instead.'));
        }

        $expense_category->delete();


        return redirect()->route('admin.account.expense-category.index')
            ->with('success', __('Expense category deleted successfully.'));
    }
}
