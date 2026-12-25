<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\Batch;
use App\Support\StockName;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class BatchController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'batch';

    public function index()
    {
        $batches = Batch::orderBy('name')->get();
        return view('admin.batches.index', compact('batches'));
    }

    public function create()
    {
        return view('admin.batches.create');
    }

    /** A matricule is the school's code, the intake's and a number, in 30 characters. */
    private function roomForCode(): int
    {
        return min(20, 25 - mb_strlen(\App\Models\SchoolSetting::current()?->school_code ?? 'SCH'));
    }

    public function store(Request $request)
    {
        $request->merge(['name' => StockName::keep($request->input('name'))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:batches,name'],
            'shortcode' => ['required', 'string', 'max:'.$this->roomForCode(), 'unique:batches,shortcode'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        Batch::create($validated);

        return redirect()->route('admin.batches.index')
            ->with('success', __('Batch created successfully.'));
    }

    public function edit(Batch $batch)
    {
        return view('admin.batches.edit', compact('batch'));
    }

    public function update(Request $request, Batch $batch)
    {
        $request->merge(['name' => StockName::keep($request->input('name'))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:batches,name,' . $batch->id],
            // One already in use stays, whatever its length.
            'shortcode' => ['required', 'string', 'max:'.max($this->roomForCode(), mb_strlen((string) $batch->shortcode)), 'unique:batches,shortcode,' . $batch->id],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $batch->update(array_merge($validated, [
            'is_active' => $request->boolean('is_active'),
        ]));

        return redirect()->route('admin.batches.index')
            ->with('success', __('Batch updated successfully.'));
    }

    public function destroy(Batch $batch)
    {
        $batch->delete();

        return redirect()->route('admin.batches.index')
            ->with('success', __('Batch deleted successfully.'));
    }
}
