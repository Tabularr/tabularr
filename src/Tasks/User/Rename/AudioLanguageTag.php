<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\LanguageUtils;

/**
 * Reads and writes the audio-language tag of a file name, such as `[JA+EN]`.
 *
 * The tag is the last bracket whose codes are all languages the app knows, in two or three
 * letters, so a platform tag such as `[CR]`, `[NF]` or `[DVD]` is never read as one. A
 * missing tag goes right after the audio tag, which is where episode and movie names carry it.
 */
final readonly class AudioLanguageTag
{
    /**
     * The audio tags a name carries, such as `[AAC 2.0]` or `[TrueHD Atmos 7.1]`.
     *
     * @var list<non-empty-string>
     */
    public const array AUDIO_TAG_PATTERNS = [
        '/\[(Vorbis|AAC|MP3|MP2|MP1|WMV|Opus|EAC3|AC3|DTS|DTS-HD MA|FLAC|TrueHD)(\sAtmos)?\s[0-9]\.[0-9]\]/i',
        '/\[(E-AC-3|AC-3|DTS-HD|TrueHD)(\sAtmos)?\s[0-9]\.[0-9]\]/i',
    ];

    public function __construct(
        private LanguageUtils $languageUtils,
    ) {}

    /** The language tag the name carries, such as `[JA+EN]`, or null when it carries none. */
    public function current(string $name): ?string
    {
        return $this->find($name)[0] ?? null;
    }

    /**
     * The name with its language tag set to `$tag`.
     *
     * A tag the name carries is replaced where it stands, or removed when `$tag` is empty. A
     * name with no tag gains one after its audio tag, else after the bracket before ` - `, else
     * after its last bracket. A name with no bracket at all is returned as it is.
     */
    public function write(string $name, string $tag): string
    {
        $found = $this->find($name);
        if ($found !== null) {
            return substr_replace($name, $tag, $found[1], strlen($found[0]));
        }
        if ($tag === '') {
            return $name;
        }
        $offset = $this->insertOffset($name);

        return $offset === null ? $name : substr_replace($name, $tag, $offset, 0);
    }

    /**
     * The last bracket of language codes and its byte offset.
     *
     * @return array{0: string, 1: int}|null
     */
    private function find(string $name): ?array
    {
        if (preg_match_all('/\[([A-Z]{2,3}(?:\+[A-Z]{2,3})*)]/', $name, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return null;
        }
        foreach (array_reverse($matches) as $match) {
            $codes = explode('+', $match[1][0]);
            if (array_filter($codes, $this->isLanguageCode(...)) === $codes) {
                return [$match[0][0], $match[0][1]];
            }
        }

        return null;
    }

    /**
     * Whether a code in a tag names a language.
     *
     * A two-letter code is a language the app knows. A three-letter code is an ISO 639-2 code
     * of one, such as `FIL`, or `UND`, `MUL` or `ZXX`, so a platform tag such as `[DVD]` or
     * `[MAX]` is never read as one, and neither is a word such as `[ICE]`.
     */
    private function isLanguageCode(string $code): bool
    {
        if (strlen($code) === 2) {
            return isset($this->languageUtils->languages()[$code]);
        }

        return ($this->languageUtils->normalizeToIso2($code) !== null && !LanguageUtils::isFileNameWord($code))
            || isset($this->languageUtils->specialCodes()[strtolower($code)]);
    }

    /** The byte offset a new tag goes at, or null when the name has no bracket. */
    private function insertOffset(string $name): ?int
    {
        $offset = null;
        foreach (self::AUDIO_TAG_PATTERNS as $pattern) {
            if (preg_match_all($pattern, $name, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$text, $start]) {
                    $offset = max($offset ?? 0, $start + strlen($text));
                }
            }
        }
        if ($offset !== null) {
            return $offset;
        }
        if (preg_match('/]\s*-\s/', $name, $match, PREG_OFFSET_CAPTURE) === 1) {
            return $match[0][1] + 1;
        }
        $last = strrpos($name, ']');

        return $last === false ? null : $last + 1;
    }
}
