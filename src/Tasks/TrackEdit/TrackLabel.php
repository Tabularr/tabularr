<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;

/**
 * How a task's report names one track of a file: its language as the tag's text, such as
 * "English" or "Undetermined", and its kind, place, format, and title on hover, such as
 * "Audio 2, DTS, Director's Commentary", so two tracks of one language still read apart.
 */
final class TrackLabel
{
    /** @return array{text: string, title: string} */
    public static function of(LanguageUtils $languageUtils, TrackSnapshot $track): array
    {
        return ['text' => self::language($languageUtils, $track->languageTag()), 'title' => self::place($track)];
    }

    /** The track's name on one line, as "English, Audio 2, DTS, Director's Commentary". */
    public static function line(LanguageUtils $languageUtils, TrackSnapshot $track): string
    {
        $label = self::of($languageUtils, $track);

        return $label['text'] . ', ' . $label['title'];
    }

    /** The name of a language tag, or Undetermined for a blank tag or `und`. */
    public static function language(LanguageUtils $languageUtils, string $code): string
    {
        $code = trim($code);
        if (in_array(strtolower($code), ['', 'und'], true)) {
            return 'Undetermined';
        }
        $name = $languageUtils->displayName($code);
        if ($name === '' || strcasecmp($name, $code) === 0) {
            $iso2 = $languageUtils->normalizeToIso2($code);
            $name = $iso2 !== null ? $languageUtils->displayName($iso2) : $name;
        }

        return $name !== '' ? $name : strtoupper($code);
    }

    /** The track's kind and place among the tracks of its kind, its format, and its title, as "Audio 2, DTS". */
    public static function place(TrackSnapshot $track): string
    {
        $kind = match ($track->streamKind) {
            StreamKind::Audio => 'Audio',
            StreamKind::Text => 'Subtitle',
            StreamKind::Video => 'Video',
        };

        return implode(', ', array_filter(
            [$kind . ' ' . ($track->streamKindOrder + 1), trim($track->format), trim($track->title)],
            static fn(string $part): bool => $part !== '',
        ));
    }
}
