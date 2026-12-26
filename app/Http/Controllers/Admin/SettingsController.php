<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\GradeScale;
use App\Models\SchoolSetting;
use App\Models\Setting;
use App\Services\CompetenceCard;
use App\Support\CompetenceScale;
use App\Support\ReportPaper;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class SettingsController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'school-settings';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('school-settings.view', ['index']),
            static::can('school-settings.edit', ['update', 'updateGradeScale', 'updateCompetenceScale', 'setLevelMode', 'updateGroup']),
        ];
    }

    public function index()
    {
        if (\App\Support\BranchContext::isAllBranches()) {
            return redirect()->route('admin.dashboard')
                ->with('error', __('Settings are per-branch. Select a specific branch first.'));
        }

        $settings = SchoolSetting::current() ?? new SchoolSetting();
        $gradeScales = GradeScale::orderBy('display_order')->get();
        $kv = Setting::allForBranch();

        $nextReceipt = app(\App\Services\PaymentRecorder::class)->nextReceiptNumber();

        return view('admin.settings.index', compact('settings', 'gradeScales', 'kv', 'nextReceipt'));
    }

    /**
     * Save one tab of key/value settings (receipt, report card, mail, SMS...).
     *
     * Kept as a single endpoint over a typed key/value store rather than the
     * reference system's 22 separate *SettingController classes and 25
     * single-row tables, none of which were tenant-aware.
     */
    public function updateGroup(Request $request, string $group)
    {
        $schema = $this->groupSchema();

        abort_unless(isset($schema[$group]), 404);

        $validated = $request->validate($schema[$group]['rules']);

        foreach ($schema[$group]['fields'] as $key => $type) {
            $value = $validated[str_replace('.', '_', $key)] ?? null;

            if ($type === 'bool') {
                $value = (bool) $value;
            }
            if ($type === 'json') {
                $value = array_filter((array) $value);
            }

            Setting::put($key, $value, $group, $type, $schema[$group]['encrypted'][$key] ?? false);
        }

        return back()->with('success', __('Settings saved.'));
    }

    /**
     * Declarative definition of every key/value settings tab: the keys it owns,
     * their types, which are secrets, and the validation for the form.
     *
     * @return array<string, array{fields: array<string, string>, rules: array<string, mixed>, encrypted?: array<string, bool>}>
     */
    private function groupSchema(): array
    {
        return [
            'receipt' => [
                'fields' => [
                    'receipt.header' => 'string',
                    'receipt.footer' => 'string',
                    'receipt.show_logo' => 'bool',
                    'receipt.signature_label' => 'string',
                ],
                'rules' => [
                    'receipt_header' => ['nullable', 'string', 'max:255'],
                    'receipt_footer' => ['nullable', 'string', 'max:500'],
                    'receipt_show_logo' => ['nullable', 'boolean'],
                    'receipt_signature_label' => ['nullable', 'string', 'max:100'],
                ],
            ],
            'report-card' => [
                'fields' => [
                    'report_card.principal_name' => 'string',
                    'report_card.footer_note' => 'string',
                    'report_card.show_class_average' => 'bool',
                    'report_card.show_rank' => 'bool',
                ],
                'rules' => [
                    'report_card_principal_name' => ['nullable', 'string', 'max:150'],
                    'report_card_footer_note' => ['nullable', 'string', 'max:500'],
                    'report_card_show_class_average' => ['nullable', 'boolean'],
                    'report_card_show_rank' => ['nullable', 'boolean'],
                ],
            ],
            // Whether a family that owes fees sees report cards on the portal.
            'results' => [
                'fields' => [\App\Support\ResultsWhenOwing::SETTING => 'string'],
                'rules' => ['results_when_owing' => ['required', 'in:show,hold']],
            ],
            // Which report card, and the colour of its paper: for each part
            // of the school, and for a class that has its own.
            'report-paper' => [
                'fields' => array_fill_keys(array_map(ReportPaper::setting(...), ReportPaper::LEVELS), 'string') + ['report_paper.classes' => 'json', CompetenceCard::CLASSES => 'json']
                    + array_fill_keys(array_map(CompetenceCard::setting(...), CompetenceCard::LEVELS), 'string'),
                'rules' => array_fill_keys(array_map(fn ($l) => 'report_paper_'.$l, ReportPaper::LEVELS), ['nullable', \Illuminate\Validation\Rule::in(ReportPaper::colours())])
                    + array_fill_keys([...array_map(fn ($l) => 'report_card_design_'.$l, CompetenceCard::LEVELS), 'report_card_design_classes.*'], ['nullable', 'in:marks,competence'])
                    + ['report_card_design_classes' => ['nullable', 'array']]
                    + ['report_paper_classes' => ['nullable', 'array'], 'report_paper_classes.*' => ['nullable', \Illuminate\Validation\Rule::in(ReportPaper::colours())]],
            ],
            // Whole marks, halves, quarters or any two decimals.
            'marks' => [
                'fields' => [\App\Support\MarkStep::SETTING => 'string'],
                'rules' => ['marks_step' => ['required', \Illuminate\Validation\Rule::in(array_map('strval', array_keys(\App\Support\MarkStep::STEPS)))]],
            ],
            // The bilingual Cameroon state block printed above the letterhead
            // on every document (agreed with paxhitestbed: settings, never
            // markup typed into a view).
            'letterhead' => [
                'fields' => [
                    'letterhead.state_block' => 'bool',
                    'letterhead.ministry_en' => 'string',
                    'letterhead.ministry_fr' => 'string',
                    'letterhead.delegation_en' => 'string',
                    'letterhead.delegation_fr' => 'string',
                    // A school that runs both levels: its primary school's own.
                    'letterhead.orders' => 'string',
                    'letterhead.primary_orders' => 'string',
                    'letterhead.primary_ministry_en' => 'string',
                    'letterhead.primary_ministry_fr' => 'string',
                    'letterhead.primary_delegation_en' => 'string',
                    'letterhead.primary_delegation_fr' => 'string',
                ],
                'rules' => [
                    'letterhead_state_block' => ['nullable', 'boolean'],
                    'letterhead_ministry_en' => ['nullable', 'string', 'max:150'],
                    'letterhead_ministry_fr' => ['nullable', 'string', 'max:150'],
                    'letterhead_delegation_en' => ['nullable', 'string', 'max:150'],
                    'letterhead_delegation_fr' => ['nullable', 'string', 'max:150'],
                    'letterhead_orders' => ['nullable', 'string', 'max:300'],
                    'letterhead_primary_orders' => ['nullable', 'string', 'max:300'],
                    'letterhead_primary_ministry_en' => ['nullable', 'string', 'max:150'],
                    'letterhead_primary_ministry_fr' => ['nullable', 'string', 'max:150'],
                    'letterhead_primary_delegation_en' => ['nullable', 'string', 'max:150'],
                    'letterhead_primary_delegation_fr' => ['nullable', 'string', 'max:150'],
                ],
            ],
            'mail' => [
                'fields' => [
                    'mail.host' => 'string',
                    'mail.port' => 'int',
                    'mail.username' => 'string',
                    'mail.password' => 'string',
                    'mail.encryption' => 'string',
                    'mail.from_address' => 'string',
                    'mail.from_name' => 'string',
                ],
                'encrypted' => ['mail.password' => true],
                'rules' => [
                    'mail_host' => ['nullable', 'string', 'max:150'],
                    'mail_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
                    'mail_username' => ['nullable', 'string', 'max:150'],
                    'mail_password' => ['nullable', 'string', 'max:255'],
                    'mail_encryption' => ['nullable', 'in:tls,ssl,none'],
                    'mail_from_address' => ['nullable', 'email', 'max:150'],
                    'mail_from_name' => ['nullable', 'string', 'max:150'],
                ],
            ],
        ];
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'school_name' => ['required', 'string', 'max:200'],
            'school_short_name' => ['nullable', 'string', 'max:50'],
            'school_code' => ['required', 'string', 'max:10'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'po_box' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'website' => ['nullable', 'url', 'max:200'],
            'motto' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'max:10'],
            'receipt_prefix' => ['required', 'string', 'max:20'],
            'receipts_after' => ['nullable', 'integer', 'min:0', 'max:99999999'],
            // Out of what the school marks out of: 50 passes out of 100.
            'pass_mark' => ['required', 'numeric', 'min:0', 'lte:max_mark'],
            'promotion_threshold' => ['required', 'numeric', 'min:0', 'lte:max_mark'],
            'max_mark' => ['required', 'numeric', 'min:1', 'max:100'],
            'logo' => ['nullable', 'image', 'max:2048'],
        ], [
            'pass_mark.lte' => __('The pass mark cannot be more than the maximum mark.'),
            'promotion_threshold.lte' => __('The promotion threshold cannot be more than the maximum mark.'),
        ]);

        $settings = SchoolSetting::current() ?? new SchoolSetting();

        // 17 written as out of 20 would be read as out of 100.
        $was = (float) ($settings->max_mark ?? 20);
        $becomes = (float) $validated['max_mark'];
        if ($settings->exists && $was !== $becomes) {
            $marks = \App\Models\Mark::whereHas('enrollment', fn ($q) => $q->where('academic_session_id', \App\Models\AcademicSession::current()?->id))
                ->where(fn ($q) => $q->whereNotNull('score')->orWhere('is_absent', true))->count();
            if ($marks > 0) {
                return back()->withInput()->withErrors(['max_mark' => trans_choice('{1} :count mark of this year is already written out of :max. The maximum can change between two school years, before the first mark.|[2,*] :count marks of this year are already written out of :max. The maximum can change between two school years, before the first mark.', $marks, ['count' => number_format($marks, 0, '.', ' '), 'max' => SchoolSetting::writeMax($was)])]);
            }
        }

        if ($request->hasFile('logo')) {
            if ($settings->logo) {
                Storage::disk('public')->delete($settings->logo);
            }
            $validated['logo'] = $request->file('logo')->store('logos', 'public');
        }

        $receiptsAfter = $validated['receipts_after'] ?? null;
        unset($validated['receipts_after']);

        $stretched = $settings->exists && $was !== $becomes && GradeScale::exists();
        \Illuminate\Support\Facades\DB::transaction(function () use ($settings, $validated, $stretched, $was, $becomes) {
            $settings->fill($validated);
            $settings->save();
            if ($stretched) {
                $this->stretchScale($becomes / $was, $becomes);
            }
        });

        // After a backup was put back, or paper receipts were given out.
        if (filled($receiptsAfter)) {
            app(\App\Services\PaymentRecorder::class)->continueAfter((int) $receiptsAfter);
        }

        $said = __('School settings updated successfully.');
        if ($stretched) {
            $said .= ' '.__('The grade scale was stretched to :max in the same proportions: look at it below.', ['max' => SchoolSetting::writeMax($becomes)]);
        }

        return redirect()->route('admin.settings.index')->with('success', $said);
    }

    /** The same grades for another maximum: 16 to 20 becomes 80 to 100, with no mark left out between two bands. */
    private function stretchScale(float $by, float $max): void
    {
        $above = null;
        foreach (GradeScale::orderByDesc('min_mark')->get() as $band) {
            $shared = $above !== null && (float) $band->max_mark === $above['was'];
            $was = (float) $band->min_mark;
            $band->update([
                'min_mark' => round($was * $by, 1),
                'max_mark' => $above === null ? $max : round($above['now'] - ($shared ? 0 : 0.1), 1),
            ]);
            $above = ['was' => $was, 'now' => (float) $band->min_mark];
        }
    }

    public function updateGradeScale(Request $request)
    {
        $validated = $request->validate([
            'grades' => ['required', 'array', 'min:1'],
            'grades.*.grade' => ['required', 'string', 'max:5', 'distinct:ignore_case'],
            'grades.*.min_mark' => ['required', 'numeric', 'min:0'],
            'grades.*.max_mark' => ['required', 'numeric', 'min:0'],
            'grades.*.description' => ['required', 'string', 'max:100'],
        ], ['grades.*.grade.distinct' => __('The same grade is written twice.')]);

        $bands = collect($validated['grades'])->sortByDesc(fn ($g) => (float) $g['min_mark'])->values();
        if ($wrong = $this->scaleError($bands)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['grades' => $wrong]);
        }

        // Replace only THIS branch's grade scale (never truncate — that would
        // wipe every branch's scale; truncate also ignores the global scope).
        // Both or neither: a failure half way left the school with no scale
        // and every card without a grade (round 4, A16).
        \Illuminate\Support\Facades\DB::transaction(function () use ($bands) {
            GradeScale::query()->delete();
            foreach ($bands as $i => $grade) {
                GradeScale::create([
                    'grade' => $grade['grade'],
                    'min_mark' => $grade['min_mark'],
                    'max_mark' => $grade['max_mark'],
                    'description' => \App\Support\StockName::keep($grade['description']),
                    'display_order' => $i + 1,
                ]);
            }
        });

        return redirect()->route('admin.settings.index')
            ->with('success', __('Grade scale updated successfully.'));
    }

    /** The grades of the competency report card, and the codes and words of its levels. */
    public function updateCompetenceScale(Request $request)
    {
        $back = redirect()->to(route('admin.settings.index').'#competence-scale');
        if ($request->boolean('original')) {
            CompetenceScale::keep(null);

            return $back->with('success', __('The grades of the competency card are as they were at the start.'));
        }

        $data = $request->validate([
            'cba' => ['required', 'array', 'min:1', 'max:15'],
            'cba.*.grade' => ['required', 'string', 'max:5', 'distinct:ignore_case'],
            'cba.*.from' => ['required', 'numeric', 'min:0', 'lt:'.(float) SchoolSetting::outOf()],
            'cba.*.level' => ['required', \Illuminate\Validation\Rule::in(CompetenceScale::LEVELS)],
            'wording' => ['nullable', 'array:en,fr'],
            'wording.*' => ['array:'.implode(',', CompetenceScale::LEVELS)],
            'wording.*.*' => ['array:0,1'],
            'wording.*.*.0' => ['nullable', 'string', 'max:8'],
            'wording.*.*.1' => ['nullable', 'string', 'max:60'],
        ], [
            'cba.required' => __('Write at least one grade.'),
            'cba.*.grade.distinct' => __('The same grade is written twice.'),
            'cba.*.from.lt' => __('A grade must start below :max, the highest mark.', ['max' => SchoolSetting::writeMax(SchoolSetting::outOf())]),
        ]);

        $grades = collect($data['cba'])->sortByDesc(fn ($g) => (float) $g['from'])->values();
        if ($wrong = CompetenceScale::error($grades)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['cba' => $wrong]);
        }
        CompetenceScale::keep($grades, $data['wording'] ?? []);

        return $back->with('success', __('The grades of the competency card are saved.'));
    }

    /**
     * What is wrong with a grade scale, or null: every mark from 0 to the
     * maximum must fall in one band. Bands written 0 to 10 and 10 to 20 share
     * a mark, which counts in the higher one, as everywhere else.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $bands  highest first
     */
    private function scaleError(\Illuminate\Support\Collection $bands): ?string
    {
        $max = (float) SchoolSetting::outOf();
        $write = fn ($mark) => SchoolSetting::writeMark($mark);

        foreach ($bands as $i => $band) {
            [$low, $high] = [(float) $band['min_mark'], (float) $band['max_mark']];
            if ($low > $high) {
                return __(':grade goes from :min to :max: the first mark must be the lower one.', ['grade' => $band['grade'], 'min' => $write($low), 'max' => $write($high)]);
            }
            if ($high > $max) {
                return __(':grade goes up to :mark, but marks are out of :max.', ['grade' => $band['grade'], 'mark' => $write($high), 'max' => $write($max)]);
            }
            $above = $bands[$i - 1] ?? null;
            if ($above !== null && ($high > (float) $above['min_mark'] || $low === (float) $above['min_mark'])) {
                return __(':a and :b overlap: a mark would have two grades.', ['a' => $above['grade'], 'b' => $band['grade']]);
            }
            // Bands are written to one decimal: 9.9 and then 10 leave nothing out.
            if ($above !== null && round((float) $above['min_mark'] - $high, 2) > 0.1) {
                return __('No grade for marks between :from and :to.', ['from' => $write($high), 'to' => $write($above['min_mark'])]);
            }
        }
        if ((float) $bands->last()['min_mark'] > 0) {
            return __('No grade for marks between :from and :to.', ['from' => '0', 'to' => $write($bands->last()['min_mark'])]);
        }
        if (round($max - (float) $bands->first()['max_mark'], 2) > 0.1) {
            return __('No grade for marks between :from and :to.', ['from' => $write($bands->first()['max_mark']), 'to' => $write($max)]);
        }

        return null;
    }

    /**
     * Set/change the School Level Mode (Nursery/Primary, Secondary, or Both).
     * Used both by the forced-setup modal and the Settings page. Narrowing the
     * mode never deletes data — it warns when classes exist for a level that
     * will be hidden.
     */
    public function setLevelMode(Request $request)
    {
        $validated = $request->validate([
            'school_level_mode' => ['required', 'in:nursery_primary,secondary,both'],
        ]);

        $settings = SchoolSetting::current() ?? new SchoolSetting();
        $settings->school_level_mode = $validated['school_level_mode'];
        $settings->save();

        // Warn (but allow) if narrowing hides existing classes for an excluded level.
        $excluded = array_diff(['nursery_primary', 'secondary'], $settings->activeSchoolLevels());
        $hidden = $excluded
            ? \App\Models\Form::whereIn('school_level', $excluded)->count()
            : 0;

        $label = [
            'nursery_primary' => __('Nursery / Primary only'),
            'secondary' => __('Secondary / High School only'),
            'both' => __('Nursery/Primary and Secondary/High'),
        ][$settings->school_level_mode];

        $message = __('School level mode set to ":mode".', ['mode' => $label]);
        if ($hidden > 0) {
            return redirect()->route('admin.settings.index')
                ->with('warning', $message . ' ' . __(':count existing class(es) for the disabled level are now hidden (not deleted). Re-enable that level to see them again.', ['count' => $hidden]));
        }

        return redirect()->route('admin.settings.index')->with('success', $message);
    }
}
