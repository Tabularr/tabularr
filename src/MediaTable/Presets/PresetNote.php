<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\VisibleText;

/**
 * One part of a preset the app cannot use, and what becomes of it.
 *
 * A save refuses the preset with the problem. An import and the builder go on without the part
 * and say the whole note.
 */
final readonly class PresetNote
{
    /** The most notes one message says in full. */
    private const int SHOWN = 10;

    /**
     * @param string $problem A sentence such as `Style 2: “red;” is not a color.`
     * @param string $outcome A sentence such as `Its text color was removed.`
     */
    public function __construct(
        public string $problem,
        public string $outcome,
    ) {}

    public function sentence(): string
    {
        return $this->problem . ' ' . $this->outcome;
    }

    /** A part's own text as a message quotes it, shortened and without characters that do not show. */
    public static function quote(string $text): string
    {
        $text = VisibleText::withoutStackedMarks(VisibleText::clean(mb_substr(mb_scrub($text, 'UTF-8'), 0, 200, 'UTF-8')));

        return '“' . (mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . '…' : $text) . '”';
    }

    /**
     * Why a file's version is not one, as a refusal says it. A whole number written as `1.0`, or
     * as the text `"1"`, is told to be written as the number.
     *
     * @param string $of what the file holds, such as `a tag set`
     */
    public static function notAVersion(mixed $version, string $of): string
    {
        if (is_float($version) && $version >= 1 && $version < 1e9 && floor($version) === $version) {
            return 'The version of ' . $of . ' is written as a whole number, ' . (int) $version . ', not as ' . number_format($version, 1, '.', '') . '.';
        }
        if (is_string($version) && preg_match('/^[1-9][0-9]{0,8}$/D', $version) === 1) {
            return 'The version of ' . $of . ' is written as a whole number, ' . $version . ', not as the text ' . self::quote($version) . '.';
        }

        return self::quote(Cast::toString($version)) . ' is not the version of ' . $of . '.';
    }

    /**
     * The notes as sentences, the last of which counts those not listed.
     *
     * @param list<self> $notes
     * @return list<string>
     */
    public static function sentences(array $notes): array
    {
        $sentences = array_map(static fn(self $note): string => $note->sentence(), array_slice($notes, 0, self::SHOWN));
        $more = count($notes) - self::SHOWN;
        if ($more > 0) {
            $sentences[] = CountFormatter::withNoun($more, 'more part was changed.', 'more parts were changed.');
        }

        return $sentences;
    }
}
