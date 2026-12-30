<?php

/*
| The staff portal and the parent portal as apps a phone or computer can
| install (App\Http\Controllers\PortalAppController), as on paxhitestbed.
*/

return [

    /*
    | The kill switch. A service worker lives on the phone, not on the server,
    | so a bad one cannot be fixed by updating the school's copy. With
    | PWA_ENABLED=false every phone that has one is sent a worker that throws
    | away its files and removes itself on the next visit.
    */
    'enabled' => env('PWA_ENABLED', true),

    /*
    | Every file the worker keeps is filed under this. Change it and the next
    | visit throws away everything older.
    */
    'version' => env('PWA_VERSION', '1'),

    'staff_theme_color' => '#1e293b',
    'parent_theme_color' => '#0f172a',
    'background_color' => '#f1f5f9',
];
