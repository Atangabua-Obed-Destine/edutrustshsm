<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\StaffTaxExemption;
use App\Models\TaxGroup;
use App\Models\TaxSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class TaxSettingController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'tax-setting';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('tax-setting.view', ['exemptions']),
            static::can('tax-setting.edit', ['storeExemption']),
            static::can('tax-setting.delete', ['destroyExemption']),
        ];
    }

    public function index(Request $request)
    {
        $query = TaxSetting::with('taxGroup');

        $list = new \App\Support\Listing($request, 'tax-settings', __('Tax Settings'), [
            'title' => ['label' => __('Title'), 'sort' => 'tax_settings.tax_title', 'value' => fn ($s) => $s->tax_title],
            'group' => ['label' => __('Group'),
                'sort' => fn ($q, $dir) => $q->orderBy(TaxGroup::select('title')->whereColumn('tax_groups.id', 'tax_settings.tax_group_id')->limit(1), $dir),
                'value' => fn ($s) => $s->taxGroup?->title ?? __('Standalone')],
            'bracket_order' => ['label' => __('Bracket Order'), 'sort' => 'tax_settings.bracket_order', 'value' => fn ($s) => $s->bracket_order],
            'min' => ['label' => __('Min'), 'sort' => 'tax_settings.min_amount', 'money' => true, 'value' => fn ($s) => $s->min_amount],
            'max' => ['label' => __('Max'), 'sort' => 'tax_settings.max_amount', 'money' => true, 'value' => fn ($s) => $s->max_amount],
            // A rate or a fixed amount, written as the screen writes it.
            'value' => ['label' => __('Value'),
                'value' => fn ($s) => $s->tax_type == 1 ? rtrim(rtrim(number_format((float) $s->percentage, 4), '0'), '.').'%' : number_format((float) $s->fixed_amount, 0)],
            'paid_by' => ['label' => __('Paid By'), 'sort' => 'tax_settings.paid_by', 'value' => fn ($s) => __(ucfirst((string) $s->paid_by))],
        ], default: 'bracket_order');

        if ($download = $list->export($query)) {
            return $download;
        }

        $settings = $list->paginate($query);
        $groups = TaxGroup::where('status', true)->orderBy('display_order')->get();
        $dependables = TaxSetting::where('is_dependent', false)->get(['id', 'tax_title']);
        return view('admin.hr.tax.settings.index', compact('settings', 'groups', 'dependables', 'list'));
    }

    public function store(Request $request)
    {
        $data = $this->validateSetting($request);
        TaxSetting::create($data);
        return back()->with('success', __('Tax setting created.'));
    }

    public function update(Request $request, TaxSetting $tax_setting)
    {
        $data = $this->validateSetting($request);
        $tax_setting->update($data);
        return back()->with('success', __('Tax setting updated.'));
    }

    public function destroy(TaxSetting $tax_setting)
    {
        $tax_setting->delete();
        return back()->with('success', __('Tax setting deleted.'));
    }

    // ── Exemptions ──
    public function exemptions(TaxSetting $tax_setting)
    {
        $list = StaffTaxExemption::with('user')->where('tax_setting_id', $tax_setting->id)->get();
        $staff = User::staff()->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'staff_id']);
        return response()->json([
            'setting' => ['id' => $tax_setting->id, 'title' => $tax_setting->tax_title],
            'exemptions' => $list->map(fn ($e) => [
                'id' => $e->id,
                'staff' => trim(($e->user->staff_id ? $e->user->staff_id . ' - ' : '') . $e->user->full_name),
                'custom' => $e->custom_percentage ?? $e->custom_fixed_amount,
                'expires_at' => optional($e->expires_at)->toDateString(),
            ]),
            'staff' => $staff->map(fn ($s) => ['id' => $s->id, 'label' => trim(($s->staff_id ? $s->staff_id . ' - ' : '') . $s->full_name)]),
        ]);
    }

    public function storeExemption(Request $request, TaxSetting $tax_setting)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'custom_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'custom_fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:191'],
            'expires_at' => ['nullable', 'date'],
        ]);

        StaffTaxExemption::updateOrCreate(
            ['user_id' => $validated['user_id'], 'tax_setting_id' => $tax_setting->id],
            $validated
        );

        return back()->with('success', __('Exemption saved.'));
    }

    public function destroyExemption(StaffTaxExemption $exemption)
    {
        $exemption->delete();
        return back()->with('success', __('Exemption removed.'));
    }

    private function validateSetting(Request $request): array
    {
        $validated = $request->validate([
            'tax_title' => ['required', 'string', 'max:191'],
            'tax_group_id' => ['nullable', 'exists:tax_groups,id'],
            'bracket_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'min_amount' => ['required', 'numeric', 'min:0'],
            'max_amount' => ['required', 'numeric', 'min:0'],
            'max_no_taxable_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_type' => ['required', 'in:1,2'],
            'percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'employer_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'employer_fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'paid_by' => ['required', 'in:employee,employer,both'],
            'is_shared' => ['nullable', 'boolean'],
            'is_dependent' => ['nullable', 'boolean'],
            'depends_on_type' => ['nullable', 'in:tax_group,tax_setting'],
            'depends_on_id' => ['nullable', 'integer'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date'],
            // Who this tax is owed to (State 447, CNPS 431...).
            'liability_account_id' => ['sometimes', 'nullable', \App\Models\ChartOfAccount::postableRule()->where('class_number', 4)],
        ]);

        // A box that was emptied is a nought, not a missing figure.
        foreach (['bracket_order', 'max_no_taxable_amount', 'percentage', 'fixed_amount', 'employer_percentage', 'employer_fixed_amount'] as $figure) {
            if (array_key_exists($figure, $validated)) {
                $validated[$figure] ??= 0;
            }
        }

        $validated['is_shared'] = $request->boolean('is_shared');
        $validated['is_dependent'] = $request->boolean('is_dependent');
        $validated['status'] = true;

        return $validated;
    }
}
