<?php

namespace App\Support;

use Illuminate\Translation\FileLoader;

/**
 * The usual translation loader, with one more layer on top: a word list a
 * school level swaps in ("pupil" for "student", "head teacher" for
 * "principal"). Laravel's own addJsonPath puts extra files *under* the
 * main lang/{locale}.json, so in French the main file always won.
 */
class LevelFileLoader extends FileLoader
{
    private ?string $override = null;

    /** @return bool whether that changes anything already read */
    public function overrideWith(?string $path): bool
    {
        $changes = $this->override !== $path;
        $this->override = $path;

        return $changes;
    }

    protected function loadJsonPaths($locale)
    {
        $lines = parent::loadJsonPaths($locale);

        if ($this->override && $this->files->exists($full = "{$this->override}/{$locale}.json")) {
            $lines = array_merge($lines, json_decode($this->files->get($full), true) ?: []);
        }

        // The word lists keep to the same words as everything else.
        return $locale === 'en' ? array_map(HouseWords::say(...), $lines) : $lines;
    }
}
