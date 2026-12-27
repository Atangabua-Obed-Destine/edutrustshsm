<?php

namespace App\Support\Licence;

use RuntimeException;

/**
 * The list of codes of one school, made and signed by EdutrustPay and loaded
 * once. It holds no code, only the print of each (Code::print), in an order
 * that says what the code opens:
 *
 *   for each year, for each part of it, for each size  -> a year
 *   for each year, for each item sold apart            -> that item for the year
 *   then the codes that put the clock right
 *
 * Three lines after the first: the heading, the prints and the signature.
 */
final class Book
{
    public const FIRST_LINE = 'EDUTRUST-LICENCE-1';

    /** How far a code goes into its year. */
    public const PARTS = [1 => '12-31', 2 => '03-31', 3 => '08-31'];

    private const PRINT = 10;

    private function __construct(public readonly array $head, private readonly string $prints)
    {
    }

    /**
     * @param  list<string>  $keys  the public keys whose signature is taken, as PEM text
     *
     * @throws RuntimeException when it is not a list, or was not made by EdutrustPay
     */
    public static function open(string $text, array $keys): self
    {
        $lines = preg_split('/\R/', trim($text)) ?: [];
        if (count($lines) !== 4 || $lines[0] !== self::FIRST_LINE) {
            throw new RuntimeException(__('This file is not a licence list.'));
        }
        [, $head, $prints, $signature] = $lines;
        $signed = false;
        foreach ($keys as $key) {
            $signed = $signed || openssl_verify($head."\n".$prints, (string) base64_decode($signature, true), $key, OPENSSL_ALGO_SHA256) === 1;
        }
        if (! $signed) {
            throw new RuntimeException(__('This licence list was changed after it was made, or was not made by EduTrust. Ask for a new one.'));
        }
        $head = json_decode((string) base64_decode($head, true), true);
        $prints = (string) base64_decode($prints, true);
        $book = is_array($head) ? new self($head, $prints) : null;
        if (! $book || strlen($prints) !== self::PRINT * $book->length()) {
            throw new RuntimeException(__('This file is not a licence list.'));
        }

        return $book;
    }

    public function school(): string
    {
        return (string) $this->head['name'];
    }

    /**
     * What this code opens at this school, or null when it is none of its codes.
     *
     * @return array{kind: 'year', year: int, part: int, size: int}|array{kind: 'item', year: int, item: string}|array{kind: 'clock', n: int}|null
     */
    public function read(string $code): ?array
    {
        $print = Code::print((string) $this->head['school'], $code);
        for ($at = strpos($this->prints, $print); $at !== false; $at = strpos($this->prints, $print, $at + 1)) {
            if ($at % self::PRINT === 0) {
                return $this->meaning(intdiv($at, self::PRINT));
            }
        }

        return null;
    }

    private function length(): int
    {
        $h = $this->head;

        return $h['years'] * (count($h['parts']) * count($h['sizes']) + count($h['items'])) + $h['clocks'];
    }

    private function meaning(int $n): array
    {
        ['first' => $first, 'years' => $years, 'parts' => $parts, 'sizes' => $sizes, 'items' => $items] = $this->head;
        $aYear = count($parts) * count($sizes);
        if ($n < $years * $aYear) {
            $in = $n % $aYear;

            return ['kind' => 'year', 'year' => $first + intdiv($n, $aYear), 'part' => (int) $parts[intdiv($in, count($sizes))], 'size' => (int) $sizes[$in % count($sizes)]];
        }
        $n -= $years * $aYear;
        if ($n < $years * count($items)) {
            return ['kind' => 'item', 'year' => $first + intdiv($n, count($items)), 'item' => (string) $items[$n % count($items)]];
        }

        return ['kind' => 'clock', 'n' => $n - $years * count($items)];
    }
}
