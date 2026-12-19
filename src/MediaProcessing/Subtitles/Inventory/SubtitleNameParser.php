<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleNameLabels;

/**
 * Reads language and flags from a subtitle file name.
 *
 * With the video's stem, every dot segment after the stem is a tag, in any order, so
 * `.forced.en.srt` and `.en.forced.srt` read alike. Without it, only the last segments are
 * read, from the right, and the first one that is not a flag decides, because anything
 * further left is the title. A language counts only when {@see LanguageUtils} knows it, so
 * `Part.II.srt` names no language. The sub-labels are those of {@see SubtitleNameLabels},
 * which {@see \App\Core\Utils\SubtitleLanguageFromName} skips too, so both read one name
 * as the same language. A descriptor such as `signs` is skipped and sets no flag.
 */
final readonly class SubtitleNameParser
{
    /** How far left of the extension a name without the stem is read. */
    private const int SEGMENTS_READ = 3;

    public function __construct(
        private LanguageUtils $languageUtils,
    ) {}

    /** The contiguous language and flag segments before the extension, preserving their spelling. */
    public function tagSuffix(string $fileName): string
    {
        $base = pathinfo($fileName, PATHINFO_FILENAME);
        $segments = explode('.', $base);
        $flags = ['forced' => false, 'hearing' => false, 'commentary' => false, 'default' => false];
        $languageFound = false;
        while (count($segments) > 1) {
            $segment = (string) end($segments);
            if (!$this->readFlag($segment, $flags) && !SubtitleNameLabels::isDescriptor($segment)) {
                if ($languageFound || $this->language($segment) === []) {
                    break;
                }
                $languageFound = true;
            }
            array_pop($segments);
        }

        return substr($base, strlen(implode('.', $segments)));
    }

    /** @return list<string> Language names, codes, aliases and sub-labels accepted in filename segments. */
    public function tagWords(): array
    {
        $words = SubtitleNameLabels::all();
        foreach ($this->languageUtils->languages() as $code => $language) {
            $words[] = strtolower($code);
            $words[] = strtolower($language['name']);
            foreach ($language['aliases'] as $alias) {
                $words[] = strtolower($alias);
            }
        }
        foreach (array_keys($this->languageUtils->unmappedLanguages()) as $code) {
            $words[] = $code;
        }

        return array_values(array_unique($words));
    }

    /** @return list<string> The sub-labels accepted as dot segments in subtitle filenames, which are not languages. */
    public function flagWords(): array
    {
        return SubtitleNameLabels::all();
    }

    public function parse(string $fileName, ?string $videoStem = null): SubtitleNameTags
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $base = pathinfo($fileName, PATHINFO_FILENAME);
        $flags = ['forced' => false, 'hearing' => false, 'commentary' => false, 'default' => false];

        $stemTags = $this->stemTags($base, $videoStem);
        $language = $stemTags === null
            ? $this->readTrailingSegments($base, $flags)
            : $this->readStemTags($stemTags, $flags);

        return new SubtitleNameTags(
            extension: $extension,
            language: $language[0] ?? '',
            languageCode: $language[1] ?? '',
            forced: $flags['forced'],
            hearingImpaired: $flags['hearing'],
            commentary: $flags['commentary'],
            default: $flags['default'],
        );
    }

    /**
     * The part of a file name that is not a tag, which a rename keeps when the name stays.
     *
     * A name that starts with the video's stem keeps the stem as the name spells it. Any
     * other name loses the dot segments {@see parse()} reads as tags, from the right, so
     * `Show.S01E06.720p.eng.sdh.srt` keeps `Show.S01E06.720p`. Tags written as words inside
     * one segment stay, because they cannot be cut out cleanly.
     */
    public function titlePart(string $fileName, ?string $videoStem = null): string
    {
        $base = pathinfo($fileName, PATHINFO_FILENAME);
        if ($this->stemTags($base, $videoStem) !== null) {
            return substr($base, 0, strlen((string) $videoStem));
        }

        $segments = explode('.', $base);
        $flags = ['forced' => false, 'hearing' => false, 'commentary' => false, 'default' => false];
        // A descriptor is skipped on the way to the language and stays in the title part.
        $descriptors = [];
        for ($read = 0; $read < self::SEGMENTS_READ && count($segments) > 1; $read++) {
            $segment = (string) end($segments);
            if ($this->readFlag($segment, $flags)) {
                array_pop($segments);
                continue;
            }
            if (SubtitleNameLabels::isDescriptor($segment)) {
                $descriptors[] = (string) array_pop($segments);
                continue;
            }
            if ($this->language($segment) !== []) {
                array_pop($segments);
            }
            break;
        }

        return implode('.', [...$segments, ...array_reverse($descriptors)]);
    }

    /**
     * The dot segments after the video's stem that are neither a flag nor the language, such
     * as a Keep Both counter or `Signs & Songs`, joined by dots. A name that does not start
     * with the stem has none, because its title part already holds them.
     */
    public function descriptorPart(string $fileName, ?string $videoStem = null): string
    {
        $segments = $this->stemTags(pathinfo($fileName, PATHINFO_FILENAME), $videoStem);
        if ($segments === null) {
            return '';
        }

        $flags = ['forced' => false, 'hearing' => false, 'commentary' => false, 'default' => false];
        $kept = [];
        $languageFound = false;
        foreach (array_reverse($segments) as $segment) {
            if ($this->readFlag($segment, $flags)) {
                continue;
            }
            if (!$languageFound && $this->language($segment) !== []) {
                $languageFound = true;
                continue;
            }
            if (trim($segment) !== '') {
                $kept[] = $segment;
            }
        }

        return implode('.', array_reverse($kept));
    }

    /**
     * The dot segments after the video's stem, or null when the name does not start with it.
     *
     * @return list<string>|null
     */
    private function stemTags(string $base, ?string $videoStem): ?array
    {
        if ($videoStem === null || $videoStem === '') {
            return null;
        }

        $lowerBase = strtolower($base);
        $lowerStem = strtolower($videoStem);
        if ($lowerBase === $lowerStem) {
            return [];
        }
        if (!str_starts_with($lowerBase, $lowerStem . '.')) {
            return null;
        }

        return explode('.', substr($base, strlen($videoStem) + 1));
    }

    /**
     * @param list<string> $segments
     * @param array{forced: bool, hearing: bool, commentary: bool, default: bool} $flags
     * @return array{0: string, 1: string}|array{}
     */
    private function readStemTags(array $segments, array &$flags): array
    {
        $language = [];
        foreach (array_reverse($segments) as $segment) {
            if ($this->readFlag($segment, $flags)) {
                continue;
            }
            if ($language === []) {
                $language = $this->language($segment);
            }
        }

        return $language;
    }

    /**
     * @param array{forced: bool, hearing: bool, commentary: bool, default: bool} $flags
     * @return array{0: string, 1: string}|array{}
     */
    private function readTrailingSegments(string $base, array &$flags): array
    {
        $segments = explode('.', $base);
        $last = (string) end($segments);
        // The first segment is the title, never a tag, so `en.srt` names no language.
        $candidates = array_slice($segments, 1);

        for ($read = 0; $read < self::SEGMENTS_READ; $read++) {
            $segment = array_pop($candidates);
            if ($segment === null) {
                break;
            }
            if ($this->readFlag($segment, $flags) || SubtitleNameLabels::isDescriptor($segment)) {
                continue;
            }

            $language = $this->language($segment);
            if ($language !== []) {
                return $language;
            }
            break;
        }

        return $this->readWords($last, $flags);
    }

    /**
     * Flags and a language written as words inside the last segment, such as `HL_07_forced`
     * or `Show 1x03 [English]`. A two-letter code is not read here, because a word such as
     * `It` or `No` in a title would read as one.
     *
     * @param array{forced: bool, hearing: bool, commentary: bool, default: bool} $flags
     * @return array{0: string, 1: string}|array{}
     */
    private function readWords(string $segment, array &$flags): array
    {
        $language = [];
        $words = preg_split('/[\s_\[\]()\-]+/', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_reverse($words) as $word) {
            if ($this->readFlag($word, $flags) || $language !== [] || strlen($word) < 4) {
                continue;
            }
            $language = $this->language($word);
        }

        return $language;
    }

    /** @param array{forced: bool, hearing: bool, commentary: bool, default: bool} $flags */
    private function readFlag(string $segment, array &$flags): bool
    {
        $word = strtolower(trim($segment));
        $flag = match (true) {
            in_array($word, SubtitleNameLabels::FORCED, true) => 'forced',
            in_array($word, SubtitleNameLabels::HEARING_IMPAIRED, true) => 'hearing',
            in_array($word, SubtitleNameLabels::COMMENTARY, true) => 'commentary',
            in_array($word, SubtitleNameLabels::DEFAULT, true) => 'default',
            default => null,
        };
        if ($flag === null) {
            return false;
        }

        $flags[$flag] = true;

        return true;
    }

    /**
     * The language a segment names, as the tag and its two-letter code, or an empty array.
     *
     * A code that stands for a regional tag, such as `pob` for `pt-BR`, reads as that tag, and the
     * code of a language with no two-letter code, such as `enm` for Middle English, as itself,
     * as a track's tag reads.
     *
     * @return array{0: string, 1: string}|array{}
     */
    private function language(string $segment): array
    {
        $word = strtolower(trim($segment));
        if ($word === '' || LanguageUtils::isFileNameWord($word)) {
            return [];
        }

        // A region written after an underscore, as in `pt_BR`, is the same tag.
        if (preg_match('/^[a-z]{2,3}(?:_[a-z0-9]{2,8})+$/', $word) === 1) {
            $word = str_replace('_', '-', $word);
        }
        $isTag = preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/', $word) === 1;
        $lookup = $isTag ? explode('-', $word)[0] : $word;
        $iso2 = $this->languageUtils->normalizeToIso2($lookup);
        if ($iso2 === null) {
            $unmapped = $this->languageUtils->unmappedLanguageCode($word);

            return $unmapped === null ? [] : [$unmapped, $unmapped];
        }
        if ($this->languageUtils->getNameFromIso2($iso2) === null) {
            return [];
        }

        $code = strtolower($iso2);
        $whole = $isTag && !str_contains($word, '-') ? $this->languageUtils->wholeTag($word) : null;
        if ($whole !== null && str_contains($whole, '-')) {
            $word = $whole;
        }

        return [$isTag ? self::formatTag($word) : $code, $code];
    }

    /** A region is written in upper case and a script in title case, as BCP 47 spells them. */
    private static function formatTag(string $tag): string
    {
        $subtags = explode('-', $tag);
        foreach ($subtags as $index => $subtag) {
            if ($index === 0) {
                continue;
            }
            $subtags[$index] = match (strlen($subtag)) {
                2 => strtoupper($subtag),
                4 => ucfirst($subtag),
                default => $subtag,
            };
        }

        return implode('-', $subtags);
    }
}
