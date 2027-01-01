<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\GceCandidate;
use App\Models\GceRegistrationSession;
use App\Support\GceCentre;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Whether the school is an approved GCE centre, its centre number, and the
 * two accounts GCE money is kept on. Every change is in the audit trail
 * (settings are audited).
 */
class GceCentreController extends Controller implements HasMiddleware
{
    /** @return array<int, Middleware> */
    public static function middleware(): array
    {
        return [new Middleware('permission:gce-centre.setting')];
    }

    public function edit()
    {
        return view('admin.gce.settings', [
            'enabled' => GceCentre::enabled(),
            'centreNumber' => GceCentre::number(),
            'boardAccountId' => (int) setting('gce.board_account_id') ?: GceCentre::suggested(4),
            'serviceAccountId' => (int) setting('gce.service_account_id') ?: GceCentre::suggested(7),
            'saved' => (bool) setting('gce.board_account_id'),
            'liabilities' => ChartOfAccount::postable()->where('class_number', 4)->orderBy('account_code')->get(),
            'incomes' => ChartOfAccount::postable()->where('class_number', 7)->orderBy('account_code')->get(),
            'unfinished' => $this->unfinishedExternals(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'centre' => ['nullable', 'boolean'],
            'centre_number' => ['nullable', 'string', 'max:20', Rule::requiredIf($request->boolean('centre'))],
            'board_account_id' => ['nullable', 'integer', Rule::exists('chart_of_accounts', 'id')->where('class_number', 4)],
            'service_account_id' => ['nullable', 'integer', Rule::exists('chart_of_accounts', 'id')->where('class_number', 7)],
        ], [
            'centre_number.required' => __('An approved centre has a centre number from the Board. Type it.'),
        ]);
        $data['centre'] = $request->boolean('centre');

        // Outside candidates half way through an open series would be left
        // with nobody able to finish their entry.
        if (GceCentre::enabled() && ! $data['centre'] && ($n = $this->unfinishedExternals()) > 0) {
            return back()->withInput()->with('error', trans_choice(
                '{1} One outside candidate in an open series is not finished. Confirm or withdraw the entry before turning the centre off.|[2,*] :count outside candidates in open series are not finished. Confirm or withdraw their entries before turning the centre off.',
                $n, ['count' => $n]
            ));
        }

        GceCentre::put($data);

        return back()->with('success', $data['centre']
            ? __('The school is an approved GCE centre. Outside candidates can be entered.')
            : __('GCE settings saved.'));
    }

    private function unfinishedExternals(): int
    {
        return GceCandidate::whereNotNull('gce_external_candidate_id')
            ->whereIn('status', ['draft', 'submitted'])
            ->whereIn('gce_registration_session_id', GceRegistrationSession::where('status', 'open')->select('id'))
            ->count();
    }
}
