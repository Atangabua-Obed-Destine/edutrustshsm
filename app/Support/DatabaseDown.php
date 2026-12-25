<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * MySQL is not running, or refuses the program (round 4, P11). The ordinary
 * error page asks the database for the school's name, so it broke too, and
 * the office was left with an English "Oops". This page asks for nothing and
 * says what to do, in both languages: whose language it is, is not known.
 */
class DatabaseDown
{
    /** MySQL's codes for "nobody there", "too many at once" and "not let in". */
    private const CODES = '/\[(?:1040|1045|2002|2003|2006|2013)\]/';

    public static function is(Throwable $e): bool
    {
        for (; $e; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException && preg_match(self::CODES, $e->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function respond(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => 'The database is not running. Nothing was saved. / La base de données est arrêtée. Rien n\'a été enregistré.'], 503);
        }

        // Opening the address of a form shows nothing: go back to its page.
        $asked = $request->isMethod('GET');

        return response()->view('errors.database', [
            'again' => $asked ? $request->fullUrl() : (LostSession::cameFrom($request) ?? url('/')),
            'typed' => ! $asked,
            'service' => WindowsInstaller::folder() !== null,
        ], 503)->header('Retry-After', '60');
    }
}
