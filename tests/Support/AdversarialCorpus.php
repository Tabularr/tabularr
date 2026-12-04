<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Locates the adversarial-input corpus under `tests/Fixtures/AdversarialParserInput/`.
 *
 * The corpus holds the shapes `src/`'s external-input parsers are asked to survive: truncated
 * tool output, recorded failure shapes such as `"media": null`, wrong-typed fields, mixed and
 * legacy encodings, and metadata carrying shell and SQL metacharacters. They are files rather
 * than inline strings for two reasons. Several are byte-exact, in CP1252 and in UTF-16LE with
 * and without a BOM, and would not survive being retyped, and a new case is added by dropping a
 * file in a directory that {@see files()} already walks.
 *
 * `tests/Fixtures/** -text` in `.gitattributes` keeps git from normalizing those bytes.
 *
 * Absurd-size inputs, a 100,000-character filename and a 10 MB single-line SRT, are built in
 * the tests instead. They prove the same contract, and committing megabytes to make that point
 * would be a poor trade.
 */
final class AdversarialCorpus
{
    /** Absolute path of the corpus root. */
    public static function root(): string
    {
        return dirname(__DIR__) . '/Fixtures/AdversarialParserInput';
    }

    /** Absolute path of one corpus file, e.g. `mediainfo/media-null.json`. */
    public static function path(string $relative): string
    {
        return self::root() . '/' . $relative;
    }

    /**
     * Every file in one corpus directory, keyed by basename so a data provider names the
     * offending fixture in its failure message.
     *
     * A directory that has gone empty comes back empty rather than raising. Every test class
     * that drives a corpus directory also asserts it is non-empty, because an empty provider is
     * the one outcome that would leave the suite green while testing nothing.
     *
     * @return array<string, string> basename => absolute path
     */
    public static function files(string $directory): array
    {
        $found = glob(self::root() . '/' . $directory . '/*');

        $files = [];
        foreach ($found === false ? [] : $found as $path) {
            if (is_file($path)) {
                $files[basename($path)] = $path;
            }
        }

        return $files;
    }

    /**
     * A corpus JSON file, decoded the way the app decodes tool output.
     *
     * `JSON_BIGINT_AS_STRING` matches {@see \App\MediaInfo\Services\MediaInfoService} and
     * {@see \App\MediaInfo\Services\FfprobeFallbackProber}. A decode that differed from the
     * production one would test a shape the parsers never receive. A file that does not decode
     * at all, which is what the truncated fixtures are, comes back as an empty array, which is
     * what a parser handed a failed decode would see. The guard that stops it before that is
     * asserted separately.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($decoded)) {
            return [];
        }

        $map = [];
        foreach ($decoded as $key => $value) {
            $map[(string) $key] = $value;
        }

        return $map;
    }
}
