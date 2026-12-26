<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\ActivitySetting;
use App\Services\Activity\Activity;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

/** Settings of the activity bubble's "Ask": on or off per portal, and questions per person per day. */
class ActivitySettingController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'activity-bubble';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('activity-bubble.view', ['index']),
            static::can('activity-bubble.edit', ['update']),
        ];
    }

    public function index()
    {
        return view('admin.activity-settings.index', [
            'row' => ActivitySetting::current(),
            'usage' => DB::table('ask_questions')->where('created_at', '>=', today())
                ->selectRaw('portal, count(*) as asked, sum(case when answered then 1 else 0 end) as answered, count(distinct person_id) as people')
                ->groupBy('portal')->get()->keyBy('portal'),
            'keySet' => filled(config('services.gemini.api_key')),
        ]);
    }

    public function update(Request $request)
    {
        $rules = [];
        foreach (Activity::PORTALS as $portal) {
            $rules['ask_'.$portal] = ['required', 'boolean'];
            $rules['limit_'.$portal] = ['required', 'integer', 'min:1', 'max:500'];
        }

        $row = ActivitySetting::current();
        $row->fill($request->validate($rules) + ['updated_by' => $request->user()->id])->save();

        return redirect()->route('admin.activity-settings.index')->with('success', __('Settings saved.'));
    }
}
