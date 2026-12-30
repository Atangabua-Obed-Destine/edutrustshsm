<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\LevelContext;
use Illuminate\Http\Request;

class LevelContextController extends Controller
{
    /**
     * Switch the admin's active school-level working context.
     */
    public function switch(Request $request)
    {
        $validated = $request->validate([
            'school_level' => ['required', 'in:' . implode(',', LevelContext::options())],
        ]);

        LevelContext::set($validated['school_level']);

        // The same screen again, without what was picked on it: a class of the
        // other level would take the screen back to that level. A page about
        // one child or class has no other level to show.
        $back = strtok(url()->previous(), '?');
        try {
            $record = app('router')->getRoutes()->match(Request::create($back))->parameters() !== [];
        } catch (\Throwable) {
            $record = true;
        }

        return redirect()->to($record ? route($request->user()->homeRoute() ?? 'account.show') : $back);
    }
}
