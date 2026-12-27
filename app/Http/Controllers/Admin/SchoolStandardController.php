<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Services\SchoolStandard;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;

/** "Finish the set-up": what a school in Cameroon usually has and this one does not yet. */
class SchoolStandardController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'school-settings';

    protected static function extraMiddleware(): array
    {
        return [static::can('school-settings.edit', ['index', 'store'])];
    }

    public function __construct(private SchoolStandard $standard)
    {
    }

    public function index()
    {
        return view('admin.school-standard.index', [
            'parts' => $this->standard->missing(),
            'french' => ! Form::where('education_system', 'french')->exists(),
            'technical' => $this->standard->technicalMissing(),
            'firstFiscalYear' => ! FiscalYear::exists(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'parts' => ['array'],
            'parts.*' => ['string', 'max:40'],
            'accounting_year' => ['nullable', 'in:calendar,school'],
            'trades_from_first' => ['nullable', 'boolean'],
        ]);
        $asked = $validated['parts'] ?? [];
        if ($asked === []) {
            return back()->with('error', __('Tick at least one line.'));
        }

        $labels = collect($this->standard->missing())->map(fn ($part) => $part['label']);
        $classes = in_array('french', $asked, true) ? $this->standard->addFrenchSection() : 0;
        $added = collect($this->standard->add($asked, $validated['accounting_year'] ?? 'calendar'))->map(fn ($part) => $labels[$part] ?? __('Account mappings'));
        if ($classes > 0) {
            $added->push(__('French-speaking section'));
        }
        // After the accounts, so that its practicals fee has one.
        if (in_array('technical', $asked, true) && $this->standard->technicalMissing()) {
            $this->standard->addTechnicalSection($request->boolean('trades_from_first'));
            $added->push(__('Commercial and technical section'));
        }

        return redirect()->route('admin.school-standard.index')->with($added->isEmpty() ? 'error' : 'success', $added->isEmpty()
            ? __('Nothing was added: the school already has all of it.')
            : __('Added: :parts. Look each one over and change what is different at your school.', ['parts' => $added->implode(', ')]));
    }
}
