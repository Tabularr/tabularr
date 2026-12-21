<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;

/**
 * Reduces a track language, a list item or a title's original language to one comparable
 * form: a lowercase ISO 639-1 code such as `en`, or the ISO 639-2 code of a language that has
 * none, such as `enm` for Middle English.
 *
 * A two-letter code, a three-letter code, a regional tag and a language name all reduce to
 * the same code, so `EN`, `eng`, `en-US` and `English` compare equal, and `enm` stays `enm`,
 * because Middle English is never English. A blank value, `und`, and a code the map does not
 * know, such as `zxx` or `mul`, reduce to null.
 */
final class TrackLanguageNormalizer
{
    public function __construct(private readonly LanguageUtils $languageUtils) {}

    /**
     * Preserves explicit script and region subtags for diagnostic comparisons. An underscore
     * separates a region as a hyphen does, so `en_US` keeps its region as `en-US` does.
     */
    public function comparisonTag(?string $value): ?string
    {
        $tag = str_replace('_', '-', strtolower(trim((string) $value)));
        $normalized = $this->normalize($tag);
        if ($normalized === null) {
            return null;
        }
        if (preg_match('/^[a-z]{2,3}((?:-[a-z0-9]{2,8})+)$/', $tag, $match) === 1) {
            return $normalized . $match[1];
        }
        return $normalized;
    }

    /** The whole tag of a track language, as {@see LanguageUtils::wholeTag()} reduces it. */
    public function wholeTag(?string $value): ?string
    {
        return $this->languageUtils->wholeTag($value);
    }

    /**
     * The whole tag of a value that states a region or a script, such as `pt-br` for `pt-BR`, or
     * null for a language alone.
     */
    public function regionalTag(string $value): ?string
    {
        $tag = str_replace('_', '-', strtolower(trim($value)));

        return preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{1,8})+$/', $tag) === 1 ? $this->wholeTag($tag) : null;
    }

    /** A language's name as a sentence writes it, as {@see LanguageUtils::listedName()} gives it, so `und` is "undetermined". */
    public function listedName(string $code): string
    {
        return $this->languageUtils->listedName($code);
    }

    /**
     * The lowercase ISO 639-1 code of a value, the ISO 639-2 code of a language that has none such
     * as `enm`, or null when it names no known language.
     */
    public function normalize(?string $value): ?string
    {
        $iso2 = $this->languageUtils->normalizeToIso2($value);

        return $iso2 === null ? $this->languageUtils->unmappedLanguageCode($value) : strtolower($iso2);
    }

    /**
     * Whether a track's language is the one a list or a rule names. A language holds its written
     * forms, so `no` names `nb` and `nn` as well, and `nb` names no other.
     */
    public function isNamedBy(string $code, string $named): bool
    {
        return $code === $named || $this->wholeLanguageOf($code) === $named;
    }

    /** The language a code is a written form of, as {@see LanguageUtils::wholeLanguageOf()} names it, or the code itself. */
    public function wholeLanguageOf(string $code): string
    {
        return $this->languageUtils->wholeLanguageOf($code);
    }

    /** Whether a track's language is the title's original one, whichever of them is the written form. */
    public function isOriginal(string $code, string $original): bool
    {
        return $this->wholeLanguageOf($code) === $this->wholeLanguageOf($original);
    }

    /**
     * The form of a lowercase ISO 639-1 code that a container stores. A video of the MP4 family keeps a
     * track language only as three letters, so `en` becomes `eng` there, and a Matroska file keeps
     * the code as it is.
     */
    public function forContainer(string $code, string $container): string
    {
        if (!VideoContainers::has(VideoContainers::MP4_FAMILY, $container)) {
            return $code;
        }

        return $this->languageUtils->iso639Code($code) ?? $code;
    }

    /** The language an MP4 track is given for a tag, or null when the tag names no known one. */
    public function mp4Code(string $language): ?string
    {
        return $this->languageUtils->mp4Code($language);
    }

    /**
     * The code a track of a video of the MP4 family is given for a tag: three letters in an MP4 or
     * an M4V, and the code of QuickTime's own table in a MOV, or null when the tag names no known
     * language or the container cannot hold it.
     */
    public function writtenCode(string $language, string $container): ?string
    {
        return MovTrackLimits::languageCode($language, $container, $this->languageUtils);
    }

    /**
     * Whether a track carries no language at all: a blank tag or `und`.
     *
     * A tag that does not normalize, such as `zxx` or `mul`, is a language this map does not
     * know rather than a missing one, so Missing Languages leaves it alone.
     */
    public function isMissing(?string $value): bool
    {
        $language = strtolower(trim((string) $value));

        return $language === '' || $language === 'und';
    }
}
