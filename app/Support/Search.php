<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one way a search box filters a list.
 *
 * - Each word typed must match, in any of the columns: "Bih Ngwa" finds
 *   the pupil whose first name is Bih and last name Ngwa, which a single
 *   LIKE '%Bih Ngwa%' on either name never did.
 * - % and _ are what they look like, not wildcards: typing "%" used to
 *   match every row.
 * - A column may sit on a relation ("enrollment.student.first_name").
 * - Case and, on MySQL's unicode collation, accents are ignored.
 */
class Search
{
    /** Longest term searched: a pasted paragraph must not build a huge query. */
    private const MAX_LENGTH = 100;

    /** @return array<int, string> the words of a search term, at most 6 */
    public static function words(?string $term): array
    {
        $term = mb_substr(trim((string) $term), 0, self::MAX_LENGTH);

        return array_slice(array_values(array_filter(preg_split('/\s+/u', $term) ?: [], fn ($w) => $w !== '')), 0, 6);
    }

    /**
     * Narrow $query to rows where every word of $term appears in at least one
     * of $columns. An empty term leaves the query as it is.
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     * @param  array<int, string>  $columns
     */
    public static function apply($query, ?string $term, array $columns)
    {
        foreach (self::words($term) as $word) {
            $pattern = '%'.self::escape($word).'%';
            $query->where(function ($any) use ($columns, $pattern) {
                foreach ($columns as $column) {
                    self::orLike($any, $column, $pattern);
                }
            });
        }

        return $query;
    }

    /** LIKE with ! as the escape character: portable between MySQL and SQLite. */
    public static function escape(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private static function orLike($query, string $column, string $pattern): void
    {
        $dot = strrpos($column, '.');
        $relation = $dot !== false ? substr($column, 0, $dot) : null;

        // "table.column" on a plain query is a column, not a relation.
        if ($relation && $query instanceof EloquentBuilder && self::isRelation($query, $relation)) {
            $field = substr($column, $dot + 1);
            // Qualified with the related table: through a pivot, a bare
            // student_id would be ambiguous (matricule or foreign key).
            $query->orWhereHas($relation, fn ($q) => $q->whereRaw($q->getQuery()->getGrammar()->wrap($q->getModel()->qualifyColumn($field))." LIKE ? ESCAPE '!'", [$pattern]));

            return;
        }

        $grammar = $query instanceof EloquentBuilder ? $query->getQuery()->getGrammar() : $query->getGrammar();
        $query->orWhereRaw($grammar->wrap($column)." LIKE ? ESCAPE '!'", [$pattern]);
    }

    private static function isRelation(EloquentBuilder $query, string $path): bool
    {
        $model = $query->getModel();
        foreach (explode('.', $path) as $name) {
            if (! method_exists($model, $name)) {
                return false;
            }
            $model = $model->{$name}()->getRelated();
        }

        return true;
    }
}
