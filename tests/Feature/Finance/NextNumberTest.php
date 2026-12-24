<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\JournalEntry;
use App\Support\NextNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Two people saving at the same second (round 4, C1 and M16). That the second
 * waits for the first can only be seen with two processes on MySQL; what is
 * kept here is what each number must be.
 */
class NextNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_series_goes_on_from_what_is_there_and_from_what_was_added_by_hand(): void
    {
        $this->assertSame(8, NextNumber::take('t', fn () => 7));
        // What the list shows inside a transaction may be old: the series is not.
        $this->assertSame(9, NextNumber::take('t', fn () => 7));
        $this->assertSame(151, NextNumber::take('t', fn () => 150));
        $this->assertSame(1, NextNumber::take('other', fn () => null));
    }

    public function test_showing_a_number_does_not_use_it_and_failed_work_gives_it_back(): void
    {
        $this->assertSame([1, 1], [NextNumber::preview('t', fn () => 0), NextNumber::preview('t', fn () => 0)]);
        try {
            DB::transaction(function () {
                NextNumber::take('t', fn () => 0);
                throw new RuntimeException('not saved');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(1, NextNumber::take('t', fn () => 0));
    }

    public function test_the_highest_number_is_read_by_value(): void
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        foreach (['JE-2026-9999', 'JE-2026-10000'] as $number) {
            JournalEntry::create(['branch_id' => $branch->id, 'entry_number' => $number, 'entry_date' => '2026-01-01', 'description' => 'x', 'total_debit' => 0, 'total_credit' => 0]);
        }
        $this->assertSame('JE-2026-10001', JournalEntry::generateEntryNumber('2026-03-01'));
        $this->assertSame(10000, NextNumber::highest(JournalEntry::query(), 'entry_number', 'JE-2026-'));
    }
}
