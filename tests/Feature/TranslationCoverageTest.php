<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The app is bilingual by requirement (Cameroon). Coverage was ~53%, so a
 * French session showed a heavily mixed interface. This keeps it from drifting
 * back: any new __('...') string must be translated before it lands.
 */
class TranslationCoverageTest extends TestCase
{
    /** @return array<int, string> every distinct __() literal in views and app code */
    private function translatableStrings(): array
    {
        $keys = [];

        foreach (['resources/views', 'app'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($dir))
            );

            foreach ($iterator as $file) {
                if ($file->isDir() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = file_get_contents($file->getPathname());

                // Single-quoted __() arguments, honouring escaped quotes.
                preg_match_all('/__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $matches);

                foreach ($matches[1] as $raw) {
                    // Undo PHP single-quote escaping to recover the runtime key:
                    // a backslash before any character just yields that character.
                    $keys[preg_replace('/\\\\(.)/', '$1', $raw)] = true;
                }
            }
        }

        return array_keys($keys);
    }

    private function french(): array
    {
        return json_decode(
            file_get_contents(lang_path('fr.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    public function test_french_covers_every_translatable_string(): void
    {
        $fr = $this->french();

        $missing = array_values(array_filter(
            $this->translatableStrings(),
            // A key like auth.failed lives in lang/fr/auth.php, not fr.json.
            fn (string $key) => ! array_key_exists($key, $fr) && ! \Illuminate\Support\Facades\Lang::hasForLocale($key, 'fr')
        ));

        $this->assertSame([], $missing, sprintf(
            "%d string(s) have no French translation. Add them to lang/fr.json:\n  - %s",
            count($missing),
            implode("\n  - ", array_slice($missing, 0, 25))
        ));
    }

    public function test_no_translation_is_empty(): void
    {
        $empty = array_keys(array_filter(
            $this->french(),
            fn ($v) => trim((string) $v) === ''
        ));

        $this->assertSame([], $empty, 'these keys have an empty translation: '.implode(', ', $empty));
    }

    public function test_placeholders_survive_translation(): void
    {
        $broken = [];

        foreach ($this->french() as $english => $translated) {
            preg_match_all('/:[a-zA-Z_]+/', $english, $inSource);
            preg_match_all('/:[a-zA-Z_]+/', (string) $translated, $inTarget);

            sort($inSource[0]);
            sort($inTarget[0]);

            if ($inSource[0] !== $inTarget[0]) {
                $broken[] = $english;
            }
        }

        $this->assertSame([], $broken, "placeholders differ between English and French in:\n  - ".implode("\n  - ", array_slice($broken, 0, 20)));
    }

    /**
     * A level's word list swaps "student" for "pupil" in the words, never in a
     * placeholder: renaming :student to :pupil left the cash book printing
     * "Fees — :pupil" on every fee for a nursery and primary school.
     */
    public function test_level_word_lists_keep_their_placeholders(): void
    {
        $broken = [];

        foreach (glob(lang_path('*/*.json')) as $file) {
            foreach (json_decode(file_get_contents($file), true) as $key => $value) {
                preg_match_all('/:[a-zA-Z_]+/', $key, $inKey);
                preg_match_all('/:[a-zA-Z_]+/', (string) $value, $inValue);

                sort($inKey[0]);
                sort($inValue[0]);

                if ($inKey[0] !== $inValue[0]) {
                    $broken[] = basename(dirname($file)).'/'.basename($file).': '.$key;
                }
            }
        }

        $this->assertSame([], $broken, "a word list renames a placeholder in:\n  - ".implode("\n  - ", $broken));
    }

    /** "Batch created successfully." was said in English to a school working in French. */
    public function test_what_is_said_after_saving_can_be_translated(): void
    {
        $raw = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(app_path()) as $file) {
            if (preg_match_all('/->with\(\s*\'(?:success|error|warning|info)\',\s*[\'"][^\n]*/', $file->getContents(), $found)) {
                $raw[$file->getRelativePathname()] = $found[0];
            }
        }
        $this->assertSame([], $raw);
    }

    /** "active", "paid", "StudentFee": words of the database, said on the screen (say_code). */
    public function test_the_words_kept_in_the_database_have_their_french(): void
    {
        $codes = [];
        foreach (glob(database_path('migrations/*.php')) as $file) {
            preg_match_all("/enum\('\w+', *\[([^\]]*)\]/", file_get_contents($file), $lists);
            foreach ($lists[1] as $list) {
                preg_match_all("/'([^']+)'/", $list, $words);
                array_push($codes, ...$words[1]);
            }
        }
        foreach (glob(app_path('Models/*.php')) as $file) {
            $codes[] = basename($file, '.php');
        }
        $this->assertGreaterThan(200, count($codes));

        app()->setLocale('en');
        $fr = $this->french();
        $this->assertSame([], array_values(array_unique(array_filter(array_map('say_code', $codes), fn ($said) => ! isset($fr[$said])))));
        $this->assertSame(['Under review', 'Student fee', 'PTA levy', 'MTN Mobile Money', '—'], array_map('say_code', ['under_review', 'StudentFee', 'PtaLevy', 'mtn_momo', null]));
        app()->setLocale('fr');
        $this->assertSame(['Actif', 'Payé'], [say_code('active'), say_code('paid')]);

        // And no screen prints one as it is.
        $raw = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $file) {
            if (preg_match_all('/\{\{ *(?:(?:ucfirst|ucwords)\((?:str_replace\([^,]+, *\' \', *)?\$|str_replace\(\'_\', *\' \', *\$|\$\w+(?:\??->\w+)*->(?:status|gender|payment_method|residence_type) *(?:\?\?[^}]*)?\}\})[^\n]{0,60}/', $file->getContents(), $found)) {
                $raw[$file->getRelativePathname()] = $found[0];
            }
        }
        $this->assertSame([], $raw);
    }
}
