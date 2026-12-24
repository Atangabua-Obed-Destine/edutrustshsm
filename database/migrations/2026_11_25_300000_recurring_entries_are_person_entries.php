<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A recurring entry is the person's own entry on a schedule they set, not
     * one the system writes for a receipt or a payslip (paxhitestbed parity,
     * 2026-11-25). Entries generated before were marked system-generated,
     * which meant a posted one could never be reversed: Journal Entries
     * refuses system entries, and the template had no reversal of its own.
     * Marking them as the person's lets them be reversed, reviewed and
     * audited like any other entry typed by hand.
     */
    public function up(): void
    {
        DB::table('journal_entries')
            ->where('reference_type', 'recurring_entry')
            ->where('is_system_generated', true)
            ->update(['is_system_generated' => false]);
    }

    public function down(): void
    {
        DB::table('journal_entries')
            ->where('reference_type', 'recurring_entry')
            ->update(['is_system_generated' => true]);
    }
};
