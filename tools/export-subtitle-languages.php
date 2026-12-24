<?php

declare(strict_types=1);

/**
 * Writes the languages Tabularr can read in a subtitle's text, from `TextLanguageDetector`, into the
 * manual page of Check Actual Subtitle Language and into docs/SUBTITLE_MANAGER.md.
 *
 * Each file holds one line that starts with `SUBTITLE_LANGUAGES_LEAD`, and this replaces that line.
 * Run it after a language gets a word list, and commit both files. `SubtitleLanguagesPageTest` builds
 * the line in memory and compares it, so a stale list fails the build.
 *
 *     php tools/export-subtitle-languages.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;

/** The files that hold the list, from the repository root. */
const SUBTITLE_LANGUAGES_FILES = ['site/content/manual/check-tasks/check-actual-subtitle-language.md', 'docs/SUBTITLE_MANAGER.md'];

/** The words the list's line starts with, which appear nowhere else in either file. */
const SUBTITLE_LANGUAGES_LEAD = 'Tabularr reads text in these languages: ';

/** The whole line, with the languages by name in alphabetical order. */
function subtitle_languages_line(): string
{
    $utils = new LanguageUtils();
    $detector = new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary());
    $names = array_map(static fn(string $code): string => $utils->getNameFromIso2($code) ?? $code, $detector->languages());
    sort($names);
    $last = array_pop($names);

    return SUBTITLE_LANGUAGES_LEAD . implode(', ', $names) . ', and ' . $last . '.';
}

/** A file's text with its line of languages written again. */
function subtitle_languages_text(string $text): string
{
    return preg_replace_callback(
        '/^' . preg_quote(SUBTITLE_LANGUAGES_LEAD, '/') . '.*$/m',
        static fn(): string => subtitle_languages_line(),
        $text,
    ) ?? $text;
}

if (realpath(is_string($_SERVER['SCRIPT_FILENAME'] ?? null) ? $_SERVER['SCRIPT_FILENAME'] : '') === __FILE__) {
    foreach (SUBTITLE_LANGUAGES_FILES as $file) {
        $path = dirname(__DIR__) . '/' . $file;
        file_put_contents($path, subtitle_languages_text((string) file_get_contents($path)));
        echo $file . "\n";
    }
}
