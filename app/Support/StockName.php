<?php

namespace App\Support;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

/**
 * The names EduTrust gives a new school (terms, sequences, fees, departments,
 * kinds of income and expense, posts) in the language of whoever reads them
 * (round 4, section 5, 7). A French-speaking bursar read "Second Term" and
 * "Tuition Fee" on a French screen.
 *
 * They are kept in English and said in French from lang/fr/stock.php. A name
 * the school gave itself is shown exactly as it was typed.
 */
class StockName
{
    /** "Sequence 3" is known as "Sequence :n". */
    private const NUMBER = '/(\d+)$/';

    public static function show(?string $name): ?string
    {
        if ($name === null || App::getLocale() !== 'fr') {
            return $name;
        }
        $french = self::french();
        if (isset($french[$name])) {
            return $french[$name];
        }
        $pattern = preg_replace(self::NUMBER, ':n', $name);

        return $pattern !== $name && isset($french[$pattern])
            ? str_replace(':n', Str::match(self::NUMBER, $name), $french[$pattern])
            : $name;
    }

    /**
     * What to keep of a name typed or left as it was in a form: the French of
     * a stock name goes back to the name it stands for, so that saving a
     * screen in French does not turn it French for everybody.
     */
    public static function keep(mixed $name): mixed
    {
        if (! is_string($name)) {
            return $name;
        }
        $typed = Str::lower(trim($name));
        $pattern = preg_replace(self::NUMBER, ':n', $typed);
        foreach (self::french() as $english => $french) {
            $french = Str::lower($french);
            if ($typed === $french || $pattern === $french) {
                return str_replace(':n', Str::match(self::NUMBER, $typed), $english);
            }
        }

        return $name;
    }

    /** @return array<string, string> */
    private static function french(): array
    {
        static $names;

        return $names ??= require lang_path('fr/stock.php');
    }
}
