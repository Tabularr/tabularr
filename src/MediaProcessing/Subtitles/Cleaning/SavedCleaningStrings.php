<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;

/**
 * The Strings to Keep and Strings to Remove a person saved on Settings, Subtitles, which every
 * clean of a subtitle reads together with its run's own lists.
 *
 * A run's lists come from the task options, a preset, or the run, and the saved lists are joined
 * to them rather than set below them as a default, because a run that lists its own strings still
 * keeps and removes what the person saved for every run. The saved strings come first, and a
 * string in both lists counts once. Each list is stored as one string per line, because a string
 * may hold a comma, and a cue's rows are joined by a space before a string is matched, so no
 * string holds a line break.
 */
final readonly class SavedCleaningStrings
{
    /** The setting that holds the strings whose cues every clean keeps. */
    public const string KEEP_SETTING = 'subtitles.strings_to_keep';

    /** The setting that holds the strings whose cues every clean removes. */
    public const string REMOVE_SETTING = 'subtitles.strings_to_remove';

    public function __construct(private Config $config) {}

    /** `$options`, or the default options, with the saved strings joined before its own. */
    public function joinedWith(?SubtitleCleaningOptions $options): SubtitleCleaningOptions
    {
        return ($options ?? new SubtitleCleaningOptions())->withStringsBefore(
            self::lines($this->config->settingString(self::KEEP_SETTING)),
            self::lines($this->config->settingString(self::REMOVE_SETTING)),
        );
    }

    /**
     * The strings a stored list holds, one per line, trimmed and without a blank line.
     *
     * @return list<string>
     */
    public static function lines(string $stored): array
    {
        return array_values(array_filter(
            array_map(trim(...), preg_split('/\R/u', $stored) ?: []),
            static fn(string $line): bool => $line !== '',
        ));
    }

    /**
     * A stored list with `$string` added at its end, unless it holds it already in any case.
     */
    public static function adding(string $stored, string $string): string
    {
        $lines = self::lines($stored);
        $string = trim(preg_replace('/\R/u', ' ', $string) ?? $string);
        foreach ($lines as $line) {
            if (mb_strtolower($line) === mb_strtolower($string)) {
                return implode("\n", $lines);
            }
        }

        return implode("\n", $string === '' ? $lines : [...$lines, $string]);
    }
}
