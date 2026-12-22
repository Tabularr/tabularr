<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Formats\QuickTimeLanguages;
use App\MediaProcessing\Formats\VideoContainers;

/**
 * What a video of the MP4 family cannot hold of a track edit. No MP4, M4V, or MOV holds the
 * Original flag, which neither FFmpeg's MP4 muxer nor its MOV muxer writes, and a MOV also cannot
 * hold a language that QuickTime's own table does not hold, as {@see QuickTimeLanguages} says, or
 * the Forced, Hearing Impaired, Visually Impaired, and Commentary flags, none of which the MOV
 * muxer writes. Measured with FFmpeg 7.1.6 and MediaInfo 25.04: the MP4 muxer kept those four
 * flags and the MOV muxer none, and neither kept the Original flag.
 *
 * An edit that would leave such a video with such a language or flag is treated as an MP4 edit
 * that would leave no Default track of a kind is, as {@see Mp4TrackDefaults} says: Edit Tracks
 * converts the video to MKV while Convert Unsupported Videos to MKV is on and skips it while it is
 * off.
 *
 * A stream is a kept track as it would be written, its kind, its Default flag, its language tag,
 * and its flags, as {@see \App\Tasks\TrackEdit\TrackEditDefaultProjection::streams()} projects
 * them, and a stream without a language or flags says nothing about either.
 */
final class MovTrackLimits
{
    /** @var array<string, string> The flags a MOV cannot hold, with the name the Edit Tracks dialog gives each. */
    public const array FLAGS = [
        'forced' => 'Forced',
        'hearing_impaired' => 'Hearing Impaired (SDH)',
        'visual_impaired' => 'Visually Impaired (AD)',
        'commentary' => 'Commentary',
    ];

    /** @var array<string, string> The flags no video of the MP4 family holds, with the name the Edit Tracks dialog gives each. */
    public const array FAMILY_FLAGS = [
        'original' => 'Original',
    ];

    /** Why Edit Tracks does not edit a video of the MP4 family, with the file's container and what it cannot hold in the holes. */
    public const string REFUSAL = '%s cannot hold this edit, because it cannot hold %s. Turn on *Convert Unsupported Videos to MKV* to edit it.';

    private function __construct() {}

    /**
     * The code a track language is written with in a video of the MP4 family: the three letters of
     * an MP4 or an M4V, such as `deu`, and the code of QuickTime's table in a MOV, such as `ger`,
     * or null when the container cannot hold the language.
     */
    public static function languageCode(string $language, string $container, LanguageUtils $languages = new LanguageUtils()): ?string
    {
        $code = $languages->mp4Code($language);
        if ($code === null || !VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $container)) {
            return $code;
        }

        return QuickTimeLanguages::code($code);
    }

    /**
     * Every flag a stream projects for these checks, the ones only a MOV cannot hold and the ones no
     * video of the MP4 family holds.
     *
     * @return list<string>
     */
    public static function projectedFlags(): array
    {
        return [...array_keys(self::FLAGS), ...array_keys(self::FAMILY_FLAGS)];
    }

    /**
     * What a video of the MP4 family cannot hold of the edit, as "the language Zulu" or "the
     * *Commentary* flag", or null when it holds all of it or the file is of no such container. A
     * blank language and `und` are no language, which every container holds.
     *
     * @param list<array{kind:string,default?:?bool,language?:string,flags?:array<string,?bool>}> $streams
     */
    public static function unheld(string $container, array $streams, LanguageUtils $languages = new LanguageUtils()): ?string
    {
        if (!VideoContainers::has(VideoContainers::MP4_FAMILY, $container)) {
            return null;
        }
        $mov = VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $container);
        $flags = $mov ? self::FLAGS + self::FAMILY_FLAGS : self::FAMILY_FLAGS;
        foreach ($streams as $stream) {
            $language = trim($stream['language'] ?? '');
            if ($mov && $language !== '' && strtolower($language) !== 'und' && self::languageCode($language, $container, $languages) === null) {
                return 'the language ' . self::languageName($language, $languages);
            }
            foreach ($flags as $flag => $name) {
                if (($stream['flags'][$flag] ?? null) === true) {
                    return NameMark::fromStars('the *' . $name . '* flag');
                }
            }
        }

        return null;
    }

    /** The file a refusal names, by its container, as "A MOV file" or "An MP4 file", read the way each is spoken. */
    public static function fileOf(string $container): string
    {
        $name = strtoupper($container);

        return ($name === 'MOV' ? 'A ' : 'An ') . $name . ' file';
    }

    /**
     * The kind of the first track whose language or flag a MOV cannot hold, as audio, video, or
     * subtitle, or null when it holds the edit.
     *
     * @param list<array{kind:string,default?:?bool,language?:string,flags?:array<string,?bool>}> $streams
     */
    public static function refusedKind(string $container, array $streams): ?string
    {
        foreach ($streams as $stream) {
            if (self::unheld($container, [$stream]) !== null) {
                return $stream['kind'] === 'text' ? 'subtitle' : $stream['kind'];
            }
        }

        return null;
    }

    /**
     * Why Edit Tracks does not edit the file in its own container, or null when the file holds the
     * edit or is of no container of the MP4 family.
     *
     * @param list<array{kind:string,default?:?bool,language?:string,flags?:array<string,?bool>}> $streams
     */
    public static function refusalReason(string $container, array $streams): ?string
    {
        $unheld = self::unheld($container, $streams);

        return $unheld === null ? null : sprintf(NameMark::fromStars(self::REFUSAL), self::fileOf($container), $unheld);
    }

    /**
     * Every language tag a MOV holds, in lower case, as the browser compares the first part of a
     * track's tag: each two-letter code, and each three-letter code a language goes by, whose
     * language QuickTime's table holds under that code or its other ISO 639-2 code.
     *
     * @return list<string>
     */
    public static function heldTags(LanguageUtils $languages = new LanguageUtils()): array
    {
        $held = [];
        foreach ($languages->languages() as $iso2 => $language) {
            foreach ([strtolower($iso2), ...$language['aliases']] as $tag) {
                if (preg_match('/^[a-z]{2,3}$/', $tag) === 1 && self::languageCode($tag, 'mov', $languages) !== null) {
                    $held[$tag] = true;
                }
            }
        }
        foreach (QuickTimeLanguages::heldCodes() as $code) {
            $held[$code] = true;
        }
        $tags = array_map(strval(...), array_keys($held));
        sort($tags);

        return $tags;
    }

    /**
     * What the Edit Tracks dialog needs to say what a video of the MP4 family cannot hold before it
     * asks the server: the containers whose languages and flags are QuickTime's, the tags a MOV holds
     * as {@see heldTags()} lists them, what each tag Tabularr knows and a MOV does not hold is called,
     * what each flag a MOV cannot hold is called, the containers of the family, what each flag none of
     * them holds is called, and how a refusal names a file of each, as {@see fileOf()} does.
     *
     * @return array{containers: list<string>, held: list<string>, unheld: array<string, string>, flags: array<string, string>, family: list<string>, familyFlags: array<string, string>, files: array<string, string>}
     */
    public static function forBrowser(LanguageUtils $languages = new LanguageUtils()): array
    {
        $unheld = [];
        foreach ($languages->languages() as $iso2 => $language) {
            foreach ([strtolower($iso2), ...$language['aliases']] as $tag) {
                if (preg_match('/^[a-z]{2,3}$/', $tag) === 1 && self::languageCode($tag, 'mov', $languages) === null) {
                    $unheld[$tag] = 'the language ' . self::languageName($tag, $languages);
                }
            }
        }
        ksort($unheld);

        return [
            'containers' => VideoContainers::QUICKTIME_LANGUAGES,
            'held' => self::heldTags($languages),
            'unheld' => $unheld,
            'flags' => array_map(static fn(string $name): string => 'the ' . $name . ' flag', self::FLAGS),
            'family' => VideoContainers::MP4_FAMILY,
            'familyFlags' => array_map(static fn(string $name): string => 'the ' . $name . ' flag', self::FAMILY_FLAGS),
            'files' => array_combine(VideoContainers::MP4_FAMILY, array_map(self::fileOf(...), VideoContainers::MP4_FAMILY)),
        ];
    }

    /**
     * The name of the language a tag names, or the tag itself in quotation marks when Tabularr
     * names its language by another one, as it names `fil` Tagalog, whose own code QuickTime's
     * table holds.
     */
    private static function languageName(string $language, LanguageUtils $languages): string
    {
        $iso2 = $languages->normalizeToIso2($language);
        $name = $iso2 === null ? '' : $languages->displayName($iso2);
        if ($name !== '' && $languages->mp4Code($iso2 ?? '') === $languages->mp4Code($language)) {
            return $name;
        }

        return 'code "' . $language . '"';
    }
}
