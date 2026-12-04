<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The sub-labels a subtitle file name carries as dot segments where a language may sit, such
 * as `Show - S01E01.en.forced.srt` or `Show - S01E01.en.signs.ass`, which both readers of a
 * subtitle's name skip when they look for its language.
 *
 * {@see SubtitleLanguageFromName} only skips them, and
 * {@see \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser} also reads the flags among
 * them. A descriptor such as `signs` sets no flag, so a rename keeps it in the name. `hi` is the
 * hearing-impaired tag far more often than it is Hindi, and `cc` is closed captions rather than
 * a language at all, so both are labels and never languages.
 */
final class SubtitleNameLabels
{
    /** The labels of a forced subtitle, which plays only where the video speaks another language. */
    public const array FORCED = ['forced', 'foreign'];

    /** The labels of a subtitle for the deaf and hard of hearing. */
    public const array HEARING_IMPAIRED = ['sdh', 'hi', 'cc', 'hearing', 'impaired'];

    public const array COMMENTARY = ['commentary'];

    public const array DEFAULT = ['default'];

    /** Labels that describe what a subtitle holds and set no flag, which a rename keeps. */
    public const array DESCRIPTORS = ['full', 'signs', 'songs'];

    /** @return list<string> Every sub-label, in lowercase. */
    public static function all(): array
    {
        return [...self::FORCED, ...self::HEARING_IMPAIRED, ...self::COMMENTARY, ...self::DEFAULT, ...self::DESCRIPTORS];
    }

    /** Whether the segment, in any case and with spaces around it, is a sub-label. */
    public static function isLabel(string $segment): bool
    {
        return in_array(strtolower(trim($segment)), self::all(), true);
    }

    /** Whether the segment is a descriptor, which sets no flag. */
    public static function isDescriptor(string $segment): bool
    {
        return in_array(strtolower(trim($segment)), self::DESCRIPTORS, true);
    }
}
