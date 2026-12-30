<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LicenceRefusal;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\SchoolSetting;
use App\Services\Licence;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use RuntimeException;

/**
 * The school's licence: until when, for how many pupils, and the box for a
 * new code. The administrator of the school may enter a code, but only a code
 * made by EdutrustPay for this school opens anything.
 */
class LicenceController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'licence';

    protected static function extraMiddleware(): array
    {
        return [static::can('licence.view', ['show']), static::can('licence.enter', ['enter', 'load'])];
    }

    public function show(Licence $licence)
    {
        $roll = $licence->roll();
        $name = SchoolSetting::current()?->school_name;

        return view('admin.licence.show', [
            'now' => $licence->now(), 'licence' => $licence, 'roll' => $roll, 'rates' => $licence->rates(), 'check' => $licence->check($roll),
            'name' => $name, 'other' => $licence->otherName($name), 'loadedAt' => \Illuminate\Support\Facades\DB::table('licence_state')->value('book_loaded_at'),
        ]);
    }

    public function enter(Request $request, Licence $licence)
    {
        $request->validate(['code' => ['required', 'string', 'max:60']]);
        try {
            $opened = $licence->enter($request->input('code'), $request->user()->id);
        } catch (LicenceRefusal $e) {
            return back()->withInput()->withErrors(['code' => $e->getMessage()]);
        }

        return redirect()->route('admin.licence.show')->with('success', __('The code is accepted: :what.', ['what' => $opened]));
    }

    /** The school's list of codes, once: on installation, or through the tunnel. */
    public function load(Request $request, Licence $licence)
    {
        $request->validate(['list' => ['required', 'file', 'max:2048']], ['list.required' => __('Choose the file first.')]);
        try {
            $book = $licence->load((string) file_get_contents($request->file('list')->getRealPath()));
        } catch (RuntimeException $e) {
            return back()->withErrors(['list' => $e->getMessage()]);
        }

        return redirect()->route('admin.licence.show')->with('success', __('The list of codes of :name is loaded. Enter a code to open the year.', ['name' => $book->school()]));
    }
}
