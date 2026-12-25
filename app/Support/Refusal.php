<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What a person is told when something is not saved. The program's own
 * refusals are written for people. What MySQL says is not: it was shown as it
 * came, SQL and all, or as an error page that lost the form, because a
 * database error is a RuntimeException like the program's own.
 */
class Refusal
{
    /** MySQL's codes for a value the column cannot hold, a record already there, and one still in use. */
    private const TOO_LONG = 1406;
    private const TOO_LARGE = 1264;
    private const NOT_KNOWN = [1265, 1292, 1366];
    private const EMPTY = 1048;
    private const TWICE = 1062;
    private const IN_USE = 1451;

    /** The words for the person, whoever refused. What the database said goes to the log. */
    public static function says(Throwable $e): string
    {
        if (! $e instanceof PDOException) {
            return $e->getMessage();
        }
        report($e);

        return self::inWords($e);
    }

    /**
     * A form whose answer the database could not keep goes back to the person
     * as it was, saying which box: null when it is another kind of fault.
     */
    public static function respond(Throwable $e, Request $request): ?Response
    {
        if (! $e instanceof PDOException || $request->isMethodSafe() || self::code($e) === null) {
            return null;
        }
        $said = self::inWords($e);
        if ($request->expectsJson()) {
            return response()->json(['message' => $said], 422);
        }
        $typed = array_filter($request->input(), fn ($key) => ! str_contains((string) $key, 'password'), ARRAY_FILTER_USE_KEY);

        return back()->withInput($typed)->with('error', $said);
    }

    private static function inWords(PDOException $e): string
    {
        $field = self::field($e);

        return match (self::code($e)) {
            self::TOO_LONG => __('Not saved: ":field" is too long. Shorten it and try again.', ['field' => $field]),
            self::TOO_LARGE => __('Not saved: the number in ":field" is too large.', ['field' => $field]),
            self::EMPTY => __('Not saved: ":field" cannot be left empty.', ['field' => $field]),
            self::TWICE => __('Not saved: the same record is already there.'),
            self::IN_USE => __('Not deleted: other records still use this one.'),
            null => __('Not saved: the database refused it. Try again; if it happens again, tell the person who looks after EduTrust.'),
            default => __('Not saved: what is in ":field" cannot be kept there. Correct it and try again.', ['field' => $field]),
        };
    }

    /** The code when it is one of those above; the test database has its own words for two of them. */
    private static function code(PDOException $e): ?int
    {
        $said = $e->getMessage();
        if (str_contains($said, 'NOT NULL constraint failed')) {
            return self::EMPTY;
        }
        if (str_contains($said, 'UNIQUE constraint failed')) {
            return self::TWICE;
        }
        $code = preg_match('/^SQLSTATE\[\w+\]: [^:]+: (\d{4}) /', $said, $m) ? (int) $m[1] : null;

        return in_array($code, [self::TOO_LONG, self::TOO_LARGE, self::EMPTY, self::TWICE, self::IN_USE, ...self::NOT_KNOWN], true) ? $code : null;
    }

    /** The box it was about, in the words of the screens. */
    private static function field(PDOException $e): string
    {
        $said = $e->getMessage();
        $column = match (1) {
            preg_match('/NOT NULL constraint failed: \w+\.(\w+)/', $said, $m) => $m[1],
            preg_match("/column '([^']+)'/i", $said, $m) => $m[1],
            preg_match('/column (?:`[^`]+`\.)*`([^`]+)`/i', $said, $m) => $m[1],
            default => '',
        };

        // As the forms call it: the word their own checks use, then the word of the screens.
        if (Lang::has('validation.attributes.'.$column)) {
            return Str::ucfirst(Lang::get('validation.attributes.'.$column));
        }
        $column = (string) preg_replace('/_id$/', '', $column);

        return Lang::has($title = Str::headline($column)) && ! Lang::has(Str::ucfirst(str_replace('_', ' ', $column))) ? __($title) : say_code($column);
    }
}
