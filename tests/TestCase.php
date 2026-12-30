<?php

namespace Tests;

use App\Models\Setting;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Support\BranchContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // BranchContext and the settings store memoize per request in static
        // state, cleared by middleware on each HTTP request. Tests call models
        // directly as well, and every test shares one PHP process, so reset
        // them here or one test's branch context leaks into the next.
        BranchContext::flush();
        Setting::forget();

        // The scheduler marks are files, which no database rollback clears: each
        // test starts with none, or it sees a scheduler another test started.
        foreach ([SchedulerPulse::path(), SchedulerPulse::tasksPath()] as $mark) {
            @unlink($mark);
        }
    }

    protected function tearDown(): void
    {
        BranchContext::flush();
        Setting::forget();

        parent::tearDown();
    }
}
