<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\DepreciationSchedule;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\PaymentAccount;
use App\Services\DepreciationService;
use App\Models\FiscalYear;
use App\Support\SchoolCsv;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;

class FixedAssetController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'fixed-asset';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('fixed-asset.view', ['schedule', 'categories', 'register', 'depreciationReport']),
            static::can('fixed-asset.depreciate', ['generate', 'postPeriod', 'postDue', 'reversePeriod', 'reverseAll', 'prepareEntry']),
            static::can('fixed-asset.dispose', ['dispose']),
            static::can('fixed-asset.create', ['storeCategory']),
        ];
    }

    public function index(Request $request)
    {
        $query = FixedAsset::with('category:id,name')
            ->when($request->input('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->input('category_id'), fn ($q, $v) => $q->where('fixed_asset_category_id', $v));

        $categories = FixedAssetCategory::active()->orderBy('name')->get();
        $statusLabel = fn (?string $status) => __(ucfirst(str_replace('_', ' ', (string) $status)));

        $list = new \App\Support\Listing($request, 'fixed-assets', __('Fixed Assets'), [
            'asset' => ['label' => __('Asset'), 'sort' => 'fixed_assets.name', 'value' => fn ($a) => $a->name],
            'code' => ['label' => __('Asset Code'), 'sort' => 'fixed_assets.code', 'value' => fn ($a) => $a->code],
            'category' => ['label' => __('Category'),
                'sort' => fn ($q, $dir) => $q->orderBy(FixedAssetCategory::select('name')->whereColumn('fixed_asset_categories.id', 'fixed_assets.fixed_asset_category_id')->limit(1), $dir),
                'value' => fn ($a) => $a->category?->name],
            'acquired' => ['label' => __('Acquired on'), 'sort' => 'fixed_assets.acquisition_date', 'value' => fn ($a) => $a->acquisition_date],
            'cost' => ['label' => __('Cost'), 'sort' => 'fixed_assets.cost', 'money' => true, 'value' => fn ($a) => $a->cost],
            'depreciated' => ['label' => __('Depreciated'), 'money' => true, 'value' => fn ($a) => $a->accumulatedDepreciation()],
            'book_value' => ['label' => __('Book Value'), 'money' => true, 'value' => fn ($a) => $a->bookValue()],
            'status' => ['label' => __('Status'), 'sort' => 'fixed_assets.status', 'value' => fn ($a) => $statusLabel($a->status)],
        ], default: 'acquired', defaultDir: 'desc');

        $list->filters([
            __('Status') => $request->input('status') ? $statusLabel($request->input('status')) : null,
            __('Category') => $request->input('category_id') ? FixedAssetCategory::whereKey((int) $request->input('category_id'))->value('name') : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $assets = $list->paginate($query);

        $assets->getCollection()->transform(function (FixedAsset $asset) {
            $asset->accumulated = $asset->accumulatedDepreciation();
            $asset->net_book_value = $asset->bookValue();

            return $asset;
        });

        return view('admin.accounting.assets.index', [
            'assets' => $assets,
            'list' => $list,
            'categories' => $categories,
            'totalCost' => (float) FixedAsset::active()->sum('cost'),
            'dueCount' => DepreciationSchedule::due()
                ->whereHas('asset', fn ($q) => $q->where('status', 'active'))->count(),
        ]);
    }

    public function store(Request $request, DepreciationService $depreciation)
    {
        $validated = $request->validate([
            'fixed_asset_category_id' => ['required', 'exists:fixed_asset_categories,id'],
            'code' => ['required', 'string', 'max:40', 'unique:fixed_assets,code'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:255'],
            // Not a day that has not come yet: depreciation would be booked
            // for an asset the school does not have.
            'acquisition_date' => ['required', 'date', 'before_or_equal:today'],
            'cost' => ['required', 'numeric', 'min:0.01'],
            // Salvage must stay below cost or there is nothing to depreciate.
            'salvage_value' => ['nullable', 'numeric', 'min:0', 'lt:cost'],
            'useful_life_years' => ['required', 'integer', 'min:1', 'max:100'],
            'method' => ['required', 'in:straight_line,declining'],
            'declining_rate' => ['nullable', 'numeric', 'min:0.01', 'max:100', 'required_if:method,declining'],
            'depreciation_before' => ['nullable', 'numeric', 'min:0'],
            'location' => ['nullable', 'string', 'max:150'],
        ], [
            'acquisition_date.before_or_equal' => __('The date it was acquired cannot be in the future.'),
        ]);

        try {
            $asset = DB::transaction(function () use ($validated, $depreciation) {
                $asset = FixedAsset::create([
                    'salvage_value' => $validated['salvage_value'] ?? 0,   // an emptied box is nothing
                    'status' => 'active',
                    'created_by' => auth()->id(),
                ] + $validated);
                $depreciation->generateSchedule($asset);

                return $asset;
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.fixed-assets.schedule', $asset)->with('success',
            __('Asset registered and its depreciation schedule generated.').' '.__('Its cost is not in the books yet: prepare its entry below.'));
    }

    /** Undo every posted period of an asset at once, for a batch that went in wrong. */
    public function reverseAll(Request $request, FixedAsset $fixedAsset, DepreciationService $depreciation)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']]);

        try {
            $count = $depreciation->reverseAll($fixedAsset, $validated['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', trans_choice(':count period reversed. It can be posted again.|:count periods reversed. They can be posted again.', $count, ['count' => $count]));
    }

    /** Prepare, as a draft, the entry that puts the asset's cost in the books. */
    public function prepareEntry(FixedAsset $fixedAsset, DepreciationService $depreciation)
    {
        try {
            $entry = $depreciation->prepareEntry($fixedAsset);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.journal-entries.show', $entry)->with('success', $entry->is_posted
            ? __('This asset\'s entry is already in the books.')
            : __('Draft entry prepared. Check the accounts, then post it.'));
    }

    public function schedule(FixedAsset $fixedAsset)
    {
        return view('admin.accounting.assets.schedule', [
            'asset' => $fixedAsset->load('category', 'schedules.journalEntry'),
            'accounts' => PaymentAccount::active()->orderBy('title')->get(['id', 'title', 'current_balance']),
            // The entry that put its cost in the books, if one was prepared here.
            'assetEntry' => \App\Models\JournalEntry::where('reference_type', DepreciationService::REF_ASSET_ENTRY)
                ->where('reference_id', $fixedAsset->id)->where('is_reversed', false)->first(),
        ]);
    }

    public function generate(FixedAsset $fixedAsset, DepreciationService $depreciation)
    {
        try {
            $count = $depreciation->generateSchedule($fixedAsset);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', trans_choice(
            ':count period generated.|:count periods generated.',
            $count,
            ['count' => $count]
        ));
    }

    public function postPeriod(DepreciationSchedule $schedule, DepreciationService $depreciation)
    {
        try {
            $entry = $depreciation->post($schedule);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Depreciation posted. Entry :n.', ['n' => $entry->entry_number]));
    }

    /**
     * Take a posted period back out of the ledger with a reversing entry. The
     * period returns to pending and can be posted again.
     *
     * Needs the route POST depreciation/{schedule}/reverse
     * (admin.depreciation.reverse); the schedule screen shows the button only
     * once it exists.
     */
    public function reversePeriod(Request $request, DepreciationSchedule $schedule, DepreciationService $depreciation)
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:200'],
        ]);

        try {
            $reversal = $depreciation->reverse($schedule, $validated['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Depreciation reversed. Entry :n. The period can be posted again.', ['n' => $reversal->entry_number]));
    }

    /** Post every period that has come due, across all active assets. */
    public function postDue(DepreciationService $depreciation)
    {
        $result = $depreciation->postDue();

        if ($result['errors']) {
            // Each period posts on its own: say what did post as well as what did not.
            return back()
                ->with('success', $result['posted'] > 0 ? trans_choice(':count period posted.|:count periods posted.', $result['posted'], ['count' => $result['posted']]) : null)
                ->with('error', implode(' | ', $result['errors']));
        }

        return back()->with('success', trans_choice(
            ':count period posted.|:count periods posted.',
            $result['posted'],
            ['count' => $result['posted']]
        ));
    }

    public function dispose(Request $request, FixedAsset $fixedAsset, DepreciationService $depreciation)
    {
        $validated = $request->validate([
            'disposal_date' => ['required', 'date'],
            'disposal_amount' => ['required', 'numeric', 'min:0'],
            'disposal_note' => ['nullable', 'string', 'max:255'],
            // Money received goes into a cash box or bank, so its book and the
            // ledger take it in together.
            'payment_account_id' => [Rule::requiredIf(fn () => (float) $request->input('disposal_amount') > 0), 'nullable', 'exists:payment_accounts,id'],
        ], [
            'payment_account_id.required' => __('Choose the cash box or bank the proceeds were paid into.'),
        ]);

        try {
            $entry = $depreciation->dispose(
                $fixedAsset,
                (float) $validated['disposal_amount'],
                $validated['disposal_date'],
                $validated['disposal_note'] ?? null,
                isset($validated['payment_account_id']) ? (int) $validated['payment_account_id'] : null,
            );
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Asset disposed. Entry :n.', ['n' => $entry->entry_number]));
    }

    public function categories()
    {
        return view('admin.accounting.assets.categories', [
            'categories' => FixedAssetCategory::with(['assetAccount', 'depreciationAccount', 'accumulatedAccount'])
                ->withCount('assets')->orderBy('name')->get(),
            'accounts' => ChartOfAccount::postable()->orderBy('account_code')
                ->get(['id', 'account_code', 'account_name', 'class_number']),
        ]);
    }

    public function storeCategory(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'useful_life_years' => ['required', 'integer', 'min:1', 'max:100'],
            'method' => ['required', 'in:straight_line,declining'],
            'declining_rate' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'asset_account_id' => ['required', \App\Models\ChartOfAccount::postableRule()],
            'depreciation_account_id' => ['required', \App\Models\ChartOfAccount::postableRule()],
            'accumulated_account_id' => ['required', \App\Models\ChartOfAccount::postableRule()],
        ]);

        FixedAssetCategory::create($validated + ['is_active' => true]);

        return back()->with('success', __('Asset category created.'));
    }

    public function edit(FixedAsset $fixedAsset)
    {
        return view('admin.accounting.assets.edit', [
            'asset' => $fixedAsset,
            'categories' => FixedAssetCategory::orderBy('name')->get(),
            // Fixed once depreciation or the asset's own entry is in the ledger.
            'posted' => $fixedAsset->schedules()->where('is_posted', true)->exists() || $this->assetEntry($fixedAsset)?->is_posted,
        ]);
    }

    /**
     * Change an asset.
     *
     * The reference system allows only descriptive fields to change. Here the
     * financial terms — cost, life, method, category — can still be corrected
     * while nothing has been posted, and the schedule is rebuilt from them. Once
     * a period is in the ledger they are fixed: changing them then would leave
     * the posted depreciation computed on terms the asset no longer has.
     */
    public function update(Request $request, FixedAsset $fixedAsset, DepreciationService $depreciation)
    {
        if ($fixedAsset->isDisposed()) {
            return back()->with('error', __('A disposed asset is a closed record and cannot be changed.'));
        }

        $validated = $request->validate([
            'fixed_asset_category_id' => ['required', 'exists:fixed_asset_categories,id'],
            'code' => ['required', 'string', 'max:40', 'unique:fixed_assets,code,'.$fixedAsset->id],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:255'],
            'acquisition_date' => ['required', 'date', 'before_or_equal:today'],
            'cost' => ['required', 'numeric', 'min:0.01'],
            'salvage_value' => ['nullable', 'numeric', 'min:0', 'lt:cost'],
            'useful_life_years' => ['required', 'integer', 'min:1', 'max:100'],
            'method' => ['required', 'in:straight_line,declining'],
            'declining_rate' => ['nullable', 'numeric', 'min:0.01', 'max:100', 'required_if:method,declining'],
            'depreciation_before' => ['nullable', 'numeric', 'min:0'],
            'location' => ['nullable', 'string', 'max:150'],
        ], [
            'acquisition_date.before_or_equal' => __('The date it was acquired cannot be in the future.'),
        ]);

        $validated['salvage_value'] = $validated['salvage_value'] ?? 0;
        $validated['depreciation_before'] = $validated['depreciation_before'] ?? null;
        $changed = $this->changedTerms($fixedAsset, $validated);
        $entry = $this->assetEntry($fixedAsset);
        if ($entry?->is_posted && $changed !== []) {
            return back()->withInput()->with('error', __('The asset\'s entry :n is posted, so these can no longer change: :fields. Reverse that entry first.', [
                'n' => $entry->entry_number,
                'fields' => implode(', ', array_map(fn ($f) => __(ucfirst(str_replace('_', ' ', $f))), $changed)),
            ]));
        }
        $posted = $fixedAsset->schedules()->where('is_posted', true)->exists();

        if ($posted && $changed !== []) {
            return back()->withInput()->with('error', __('Depreciation has already been posted for this asset, so these can no longer change: :fields. Dispose of it and register it again if its terms were wrong.', [
                'fields' => implode(', ', array_map(fn ($f) => __(ucfirst(str_replace('_', ' ', $f))), $changed)),
            ]));
        }

        try {
            DB::transaction(function () use ($fixedAsset, $validated, $changed, $depreciation) {
                $fixedAsset->update($validated);

                if ($changed !== []) {
                    $depreciation->generateSchedule($fixedAsset->fresh());
                    // A draft made from the old figures would put them in the books.
                    $this->dropDraft($fixedAsset);
                }
            });
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.fixed-assets.schedule', $fixedAsset)->with('success', $changed === []
            ? __('Asset updated.')
            : __('Asset updated and its depreciation schedule rebuilt.'));
    }

    /**
     * Delete an asset that never reached the ledger.
     *
     * Anything posted — a depreciation period or a disposal — is a record the
     * accounts depend on, so such an asset is disposed of rather than deleted.
     */
    public function destroy(FixedAsset $fixedAsset)
    {
        if ($fixedAsset->isDisposed() || $fixedAsset->schedules()->where('is_posted', true)->exists()) {
            return back()->with('error', __('This asset has entries in the ledger, so it cannot be deleted. Dispose of it instead.'));
        }
        if ($entry = $this->assetEntry($fixedAsset)) {
            if ($entry->is_posted) {
                return back()->with('error', __('The asset\'s cost is in the ledger through entry :n. Reverse that entry first, or dispose of the asset.', ['n' => $entry->entry_number]));
            }
        }

        DB::transaction(function () use ($fixedAsset) {
            $this->dropDraft($fixedAsset);
            $fixedAsset->delete();
        });

        return redirect()->route('admin.fixed-assets.index')->with('success', __('Asset deleted.'));
    }

    /** Every asset with its cost, depreciation to date and book value. */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
            'category_id' => ['nullable', 'exists:fixed_asset_categories,id'],
            'status' => ['nullable', 'in:active,disposed,written_off'],
        ]);

        $asOf = $validated['as_of'] ?? Carbon::today()->toDateString();

        $rows = FixedAsset::with('category:id,name')
            ->whereDate('acquisition_date', '<=', $asOf)
            ->when($validated['category_id'] ?? null, fn ($q, $v) => $q->where('fixed_asset_category_id', $v))
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            // Charged before these books began counts too: it is in the
            // asset's opening entry.
            ->withSum(['schedules as posted_to_date' => fn ($q) => $q->where(fn ($w) => $w->where('is_posted', true)->orWhere('before_books', true))->whereDate('period_date', '<=', $asOf)], 'amount')
            ->orderBy('code')
            ->get()
            ->map(function (FixedAsset $asset) {
                $accumulated = round((float) $asset->posted_to_date, 2);

                return (object) [
                    'asset' => $asset,
                    'cost' => (float) $asset->cost,
                    'accumulated' => $accumulated,
                    'book_value' => round((float) $asset->cost - $accumulated, 2),
                ];
            });

        $totals = [
            'cost' => $rows->sum('cost'),
            'accumulated' => $rows->sum('accumulated'),
            'book_value' => $rows->sum('book_value'),
        ];

        if ($request->input('export') === 'csv') {
            return $this->csv('asset-register-'.$asOf.'.csv',
                [__('Code'), __('Asset'), __('Category'), __('Acquired on'), __('Status'), __('Cost'), __('Depreciated'), __('Book Value')],
                $rows->map(fn ($r) => [$r->asset->code, $r->asset->name, $r->asset->category?->name, $r->asset->acquisition_date?->format('Y-m-d'),
                    $r->asset->status, $r->cost, $r->accumulated, $r->book_value])->all(),
                ['', __('Total'), '', '', '', $totals['cost'], $totals['accumulated'], $totals['book_value']]);
        }

        return view('admin.accounting.assets.register', [
            'rows' => $rows,
            'totals' => $totals,
            'asOf' => $asOf,
            'categories' => FixedAssetCategory::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Depreciation charged over a period, posted and pending, by category. */
    public function depreciationReport(Request $request)
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'category_id' => ['nullable', 'exists:fixed_asset_categories,id'],
        ]);

        $fiscalYear = FiscalYear::active();
        $from = $validated['from'] ?? ($fiscalYear?->start_date?->toDateString() ?? Carbon::today()->startOfYear()->toDateString());
        $to = $validated['to'] ?? ($fiscalYear?->end_date?->toDateString() ?? Carbon::today()->endOfYear()->toDateString());

        // Periods charged before these books began are not this ledger's.
        $lines = DepreciationSchedule::with(['asset.category:id,name', 'journalEntry:id,entry_number'])
            ->where('before_books', false)
            ->whereDate('period_date', '>=', $from)
            ->whereDate('period_date', '<=', $to)
            ->whereHas('asset', fn ($q) => $q->when($validated['category_id'] ?? null, fn ($a, $v) => $a->where('fixed_asset_category_id', $v)))
            ->orderBy('period_date')
            ->get();

        $byCategory = $lines->groupBy(fn ($l) => $l->asset?->category?->name ?? __('Uncategorised'))
            ->map(fn ($group, $name) => (object) [
                'name' => $name,
                'assets' => $group->pluck('fixed_asset_id')->unique()->count(),
                'posted' => round((float) $group->where('is_posted', true)->sum('amount'), 2),
                'pending' => round((float) $group->where('is_posted', false)->sum('amount'), 2),
            ])
            ->sortKeys()
            ->values();

        $totals = [
            'posted' => round((float) $lines->where('is_posted', true)->sum('amount'), 2),
            'pending' => round((float) $lines->where('is_posted', false)->sum('amount'), 2),
            // Pending periods whose date has already passed: charges the ledger
            // is missing, not charges still to come.
            'overdue' => $lines->where('is_posted', false)->filter(fn ($l) => $l->period_date->lte(Carbon::today()))->count(),
        ];

        if ($request->input('export') === 'csv') {
            return $this->csv('depreciation-'.$from.'-'.$to.'.csv',
                [__('Period'), __('Code'), __('Asset'), __('Category'), __('Amount'), __('Accumulated'), __('Book Value'), __('Status'), __('Entry')],
                $lines->map(fn ($l) => [$l->period_date->format('Y-m-d'), $l->asset?->code, $l->asset?->name, $l->asset?->category?->name,
                    $l->amount, $l->accumulated, $l->book_value, $l->is_posted ? __('Posted') : __('Pending'), $l->journalEntry?->entry_number])->all(),
                ['', '', __('Total posted'), '', $totals['posted'], '', '', '', '']);
        }

        return view('admin.accounting.assets.depreciation-report', [
            'lines' => $lines,
            'byCategory' => $byCategory,
            'totals' => $totals,
            'from' => $from,
            'to' => $to,
            'categories' => FixedAssetCategory::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** The entry that put the asset's cost in the books, prepared here and not reversed. */
    private function assetEntry(FixedAsset $asset): ?\App\Models\JournalEntry
    {
        return \App\Models\JournalEntry::where('reference_type', DepreciationService::REF_ASSET_ENTRY)
            ->where('reference_id', $asset->id)->where('is_reversed', false)->first();
    }

    /** Remove the asset's entry while it is still only a draft. */
    private function dropDraft(FixedAsset $asset): void
    {
        $entry = $this->assetEntry($asset);
        if ($entry && ! $entry->is_posted) {
            $entry->lines()->delete();
            $entry->delete();
        }
    }

    /**
     * The financial terms that differ between an asset and submitted values.
     *
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    private function changedTerms(FixedAsset $asset, array $input): array
    {
        $changed = [];

        foreach (['fixed_asset_category_id', 'acquisition_date', 'cost', 'salvage_value', 'useful_life_years', 'method', 'declining_rate', 'depreciation_before'] as $field) {
            $before = $asset->{$field};
            $after = $input[$field] ?? null;

            $same = match ($field) {
                'acquisition_date' => $before?->toDateString() === Carbon::parse($after)->toDateString(),
                'depreciation_before' => ($before === null) === ($after === null) && abs((float) $before - (float) $after) < 0.005,
                'cost', 'salvage_value', 'declining_rate' => abs((float) $before - (float) $after) < 0.005,
                'method' => (string) $before === (string) $after,
                default => (int) $before === (int) $after,
            };

            if (! $same) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * @param  array<int, string>  $header
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>  $footer
     */
    private function csv(string $filename, array $header, array $rows, array $footer)
    {
        return response()->streamDownload(function () use ($header, $rows, $footer) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            SchoolCsv::put($out, $header);

            foreach ($rows as $row) {
                SchoolCsv::put($out, $row);
            }

            SchoolCsv::put($out, $footer);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
