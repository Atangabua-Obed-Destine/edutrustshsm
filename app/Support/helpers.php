<?php

use App\Models\Setting;

if (! function_exists('setting')) {
    /**
     * Read a per-branch setting, or write several at once.
     *
     *   setting('receipt.footer')                  // read with null default
     *   setting('receipt.footer', 'Thank you')     // read with a default
     *   setting(['receipt.footer' => 'Thank you']) // write
     */
    function setting(string|array $key, mixed $default = null): mixed
    {
        if (is_array($key)) {
            Setting::putMany($key);

            return null;
        }

        return Setting::get($key, $default);
    }
}

if (! function_exists('private_file_url')) {
    /**
     * Link to a private upload through the authorised route.
     *
     * Never build these with asset('storage/...') — that is the public web root
     * these files were deliberately moved off.
     */
    function private_file_url(string $source, ?object $model, string $field): ?string
    {
        if (! $model || blank($model->{$field} ?? null)) {
            return null;
        }

        return route('admin.files.show', [
            'source' => $source,
            'id' => $model->getKey(),
            'field' => $field,
        ]);
    }
}

if (! function_exists('format_amount')) {
    /**
     * An amount of money as the school reads it: whole francs, a space between
     * thousands. The one way to print money (agreed with paxhitestbed,
     * 2026-11-23, so both systems print the same figures the same way).
     *
     *   format_amount(1234567.5)        // "1 234 568"
     *   format_amount(-1500)            // "-1 500"
     *   format_amount(-1500, true)      // "(1 500)"  financial statements
     *   format_amount(null)             // "—"
     *
     * The thousands separator is a NON-BREAKING space (U+00A0), so a figure
     * never wraps across two lines; DejaVu draws it in PDFs. CSV exports must
     * NOT use this: they keep raw numbers so Excel can add them up.
     */
    function format_amount(int|float|string|null $value, bool $brackets = false): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $rounded = round((float) $value, 0);   // half away from zero
        if ($rounded == 0.0) {
            return '0';                         // never "-0"
        }

        $text = number_format(abs($rounded), 0, '.', "\u{00A0}");

        if ($rounded < 0) {
            return $brackets ? '('.$text.')' : '-'.$text;
        }

        return $text;
    }
}

if (! function_exists('format_currency')) {
    /**
     * format_amount() followed by the school's currency ("FCFA" unless the
     * settings say otherwise): "1 234 568 FCFA".
     */
    function format_currency(int|float|string|null $value, bool $brackets = false): string
    {
        // once(): one settings read per request, however many figures print.
        $currency = once(fn () => \App\Models\SchoolSetting::current()?->currency ?: 'FCFA');

        $amount = format_amount($value, $brackets);

        return $amount === '—' ? $amount : $amount."\u{00A0}".$currency;
    }
}

if (! function_exists('format_date')) {
    /**
     * A date as the school reads it: day first, "03/04/2026", or with the
     * time "03/04/2026 14:05". The one way to print a date (agreed with
     * paxhitestbed): "Apr 3, 2026" reads as American and 03/04 must always
     * mean the 3rd of April. Inputs keep Y-m-d; this is for display only.
     */
    function format_date(mixed $value, bool $withTime = false): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $date = $value instanceof \DateTimeInterface ? \Illuminate\Support\Carbon::instance($value) : \Illuminate\Support\Carbon::parse($value);

        return $date->format($withTime ? 'd/m/Y H:i' : 'd/m/Y');
    }
}
