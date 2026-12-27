<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Requires the scheduler to be running:
|   * * * * * cd /path-to-project && php artisan schedule:run >> /dev/null 2>&1
|
*/

// The school's backup. Every hour, because an office computer is off at night:
// the command itself decides whether the day's backup is still to be made, and
// copies what the second disk missed while it was away. Once a month it also
// reads a backup back.
Schedule::command('edutrust:backup --if-due')
    ->hourly()
    ->withoutOverlapping(120)
    ->onOneServer();

// What the system does by itself to the school's books and families stops with
// its licence (App\Services\Licence); backups and reports go on.

// Late-payment penalties. Accrual is a recompute, so a missed day or a double
// run costs nothing — the figure is derived from the bands, not accumulated.
Schedule::command('fees:accrue-fines')
    ->when(fn () => \App\Services\Licence::allows())
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->onOneServer();

// Recurring journal entries. Generation is idempotent per run date, so a
// missed day or a repeated run cannot produce duplicates.
Schedule::command('accounting:recurring-entries')
    ->when(fn () => \App\Services\Licence::allows())
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->onOneServer();

// Outstanding-fee reminders. One message per guardian covering every child,
// and a fee already chased inside the interval is left alone — a daily run
// must not mail the same parent every morning.
Schedule::command('fees:remind')
    ->when(fn () => \App\Services\Licence::allows())
    ->weeklyOn(1, '07:00')
    ->withoutOverlapping()
    ->onOneServer();

// The automatic WhatsApp messages: the day's lists, then what is due, a few
// at a time. Does nothing until the school has connected its number.
Schedule::command('whatsapp:work')
    ->when(fn () => \App\Services\Licence::allows('whatsapp'))
    ->everyTwoMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| EdutrustPay reporting
|--------------------------------------------------------------------------
|
| This school PUSHES a signed monthly summary to its body's console. Nothing
| reaches in here: outbound HTTPS only, no inbound endpoint, no tunnel.
|
| Three jobs rather than one, because they fail differently. Building the report
| needs the database and nothing else; delivering it needs the network, which at
| a school office comes and goes; and the heartbeat has to keep going on the days
| there is nothing to build, because otherwise a quiet month and a dead server
| look identical from the other end.
|
| All three are no-ops unless EDUTRUSTPAY_ENABLED is true.
*/

// Daily, not monthly: it files any month not yet filed and refiles any recent
// month that has since changed. Unchanged months are skipped. --to-date adds the
// month in progress, so the console shows this month's money up to last night
// (provisional until the month is over) instead of nothing until it ends.
Schedule::command('edutrustpay:report --months=3 --to-date')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// Its own job, so a large daybook failing cannot hold the report back.
Schedule::command('edutrustpay:daybook --months=3 --to-date')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('edutrustpay:budget-sheet --months=3 --to-date')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();

// Delivery retries on its own schedule; the outbox decides what is due.
Schedule::command('edutrustpay:flush')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('edutrustpay:heartbeat')
    ->dailyAt('05:30')
    ->onOneServer();
