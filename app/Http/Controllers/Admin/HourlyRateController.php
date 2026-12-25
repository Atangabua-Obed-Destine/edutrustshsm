<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\HourlyRate;
use App\Models\User;
use App\Services\HourlyRateResolver;
use App\Support\LevelContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The hourly rate card: what staff are paid an hour, by member of staff,
 * class, cycle and activity. See HourlyRateResolver for the order in which
 * rates apply.
 */
class HourlyRateController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payroll';

    /** What a rate can be tied to; the rest of a rate is its amount, start date and note. */
    private const CONDITIONS = ['user_id', 'level', 'form_id', 'activity'];

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [static::can('payroll.settings', ['index', 'store', 'update', 'toggle', 'destroy'])];
    }

    public function index(Request $request)
    {
        $rates = HourlyRate::with(['user', 'form'])->withCount('hourLines')->get()
            ->sortBy(fn (HourlyRate $r) => [
                $r->status ? 0 : 1, $r->user_id ? 0 : 1, $r->user?->full_name ?? '', $r->form?->display_order ?? 999,
                $r->level ?? 'zz', $r->activity ?? 'zz', -($r->effective_from?->timestamp ?? 0),
            ])->values();
        $editing = $request->filled('edit') ? $rates->firstWhere('id', $request->integer('edit')) : null;

        // The rate being changed keeps its own person, class and cycle in the
        // lists even when they are no longer in use: left out, the form would
        // send nothing for them and the rate would become everyone's.
        $staff = User::where(fn ($q) => $q->where(fn ($active) => $active->staff()->where('is_active', true))
            ->when($editing?->user_id, fn ($own, $id) => $own->orWhere('id', $id)))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'staff_id', 'first_name', 'last_name', 'other_names', 'salary_type', 'basic_salary', 'is_active']);

        return view('admin.hr.hourly-rates.index', [
            'rates' => $rates,
            'staff' => $staff,
            'hourlyStaff' => $staff->where('salary_type', 2)->where('is_active', true)->values(),
            'forms' => Form::where(fn ($q) => $q->where(fn ($active) => $active->active()->forActiveSchoolLevels())
                ->when($editing?->form_id, fn ($own, $id) => $own->orWhere('id', $id)))->ordered()->get(['id', 'name', 'level']),
            'levels' => collect(LevelContext::options())->flatMap(fn ($l) => Form::levelsFor($l))
                ->merge(array_filter([$editing?->level]))->unique()->values(),
            'activities' => HourlyRate::ACTIVITIES,
            'editing' => $editing,
            'check' => $this->check($request),
        ]);
    }

    /** "Which rate applies?": the same resolver the payslip uses. */
    private function check(Request $request): ?array
    {
        $person = $request->filled('check_staff') ? User::staff()->find($request->integer('check_staff')) : null;
        if (! $person) {
            return null;
        }
        $month = (string) $request->input('check_month');
        $month = Carbon::parse((preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : now()->format('Y-m')).'-01');
        $activity = isset(HourlyRate::ACTIVITIES[$request->input('check_activity')]) ? $request->input('check_activity') : 'lesson';

        return app(HourlyRateResolver::class)->resolve($person, $request->integer('check_form') ?: null, $activity, $month)
            + ['user' => $person, 'month' => $month, 'activity' => $activity];
    }

    public function store(Request $request)
    {
        $values = $this->validated($request);
        $this->notOwn($values['user_id']);
        HourlyRate::create($values + ['status' => true, 'created_by' => auth()->id()]);

        return redirect()->route('admin.hourly-rates.index')->with('success', __('The rate was added to the rate card.'));
    }

    public function update(Request $request, HourlyRate $hourlyRate)
    {
        $values = $this->validated($request, $hourlyRate);
        $this->notOwn($hourlyRate->user_id, $values['user_id']);

        // The payslips keep the rate they paid; changing who a used rate is for
        // would make their history read wrongly. A new rate says it instead.
        $moved = collect(self::CONDITIONS)->contains(fn ($f) => (string) $hourlyRate->{$f} !== (string) $values[$f]);
        if ($moved && $hourlyRate->hourLines()->exists()) {
            return back()->withInput()->with('error', __('This rate has been used on payslips, so who it applies to cannot be changed. Add a new rate instead, and switch this one off.'));
        }
        $hourlyRate->update($values + ['updated_by' => auth()->id()]);

        return redirect()->route('admin.hourly-rates.index')
            ->with('success', __('The rate was updated. Payslips already saved keep the rate they were made with; save an unpaid one again to use the new rate.'));
    }

    public function toggle(HourlyRate $hourlyRate)
    {
        $this->notOwn($hourlyRate->user_id);
        if (! $hourlyRate->status) {
            $this->refuseTwin($hourlyRate->only(self::CONDITIONS) + ['effective_from' => $hourlyRate->effective_from?->toDateString()], $hourlyRate);
        }
        $hourlyRate->update(['status' => ! $hourlyRate->status, 'updated_by' => auth()->id()]);

        return redirect()->route('admin.hourly-rates.index')->with('success', $hourlyRate->status
            ? __('The rate is in use again.')
            : __('The rate is switched off. Payslips already saved keep their rates.'));
    }

    public function destroy(HourlyRate $hourlyRate)
    {
        $this->notOwn($hourlyRate->user_id);
        if ($hourlyRate->hourLines()->exists()) {
            return back()->with('error', __('This rate has been used on payslips and cannot be deleted. Switch it off instead.'));
        }
        $hourlyRate->delete();

        return redirect()->route('admin.hourly-rates.index')->with('success', __('The rate was deleted.'));
    }

    /** A rate that names the signed-in person is their own pay: only a super admin sets it. */
    private function notOwn(int|string|null ...$userIds): void
    {
        if (in_array((int) auth()->id(), array_map('intval', $userIds), true) && ! auth()->user()->isSuperAdmin()) {
            throw ValidationException::withMessages(['rate' => __('You cannot set your own hourly rate. Another administrator must do it.')]);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?HourlyRate $current = null): array
    {
        $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'level' => ['nullable', Rule::in(array_merge(...array_values(Form::LEVELS)))],
            'form_id' => ['nullable', 'integer', 'exists:forms,id'],
            'activity' => ['nullable', Rule::in(array_keys(HourlyRate::ACTIVITIES))],
            'rate' => ['required'],
            'effective_from' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $rate = HourlyRate::typed($request->input('rate'), money: true);
        if (! $rate || $rate <= 0 || $rate > 9999999) {
            throw ValidationException::withMessages(['rate' => __('The rate must be an amount more than 0.')]);
        }
        if ($request->filled('form_id') && $request->filled('level')) {
            throw ValidationException::withMessages(['form_id' => __('Choose a class or a cycle, not both: a class already belongs to its cycle.')]);
        }

        $values = [
            'user_id' => $request->input('user_id') ?: null,
            'level' => $request->input('level') ?: null,
            'form_id' => $request->input('form_id') ?: null,
            'activity' => $request->input('activity') ?: null,
            'effective_from' => $request->filled('effective_from') ? Carbon::parse($request->input('effective_from'))->toDateString() : null,
        ];
        if (! $current || $current->status) {
            $this->refuseTwin($values, $current);
        }

        return $values + ['rate' => round($rate, 2), 'note' => trim((string) $request->input('note')) ?: null];
    }

    /** Two rates in use with the same conditions and start date: which one pays would be luck. */
    private function refuseTwin(array $values, ?HourlyRate $except = null): void
    {
        $twin = HourlyRate::where('status', true)->when($except, fn ($q) => $q->whereKeyNot($except->id));
        foreach (self::CONDITIONS as $field) {
            $values[$field] === null ? $twin->whereNull($field) : $twin->where($field, $values[$field]);
        }
        $values['effective_from'] === null ? $twin->whereNull('effective_from') : $twin->whereDate('effective_from', $values['effective_from']);
        if ($twin->exists()) {
            throw ValidationException::withMessages(['rate' => __('A rate with exactly these conditions and start date is already on the card. Change that one, or give this one a different start date.')]);
        }
    }
}
