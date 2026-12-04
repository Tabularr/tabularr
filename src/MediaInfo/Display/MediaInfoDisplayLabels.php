<?php

declare(strict_types=1);

namespace App\MediaInfo\Display;

/**
 * Friendly display names for the handful of mediainfo `format` values whose raw text is
 * wrong or unrecognizable, and the reverse mapping filters need to keep matching on them.
 *
 * MediaInfo already normalizes container-specific codec ids into a stable `format`
 * vocabulary, so AAC reports as "AAC" whether the codec id is Matroska's `A_AAC-2`, MP4's
 * `mp4a-40-2`, or absent. Most values therefore need no translation and pass straight
 * through. This class covers the exceptions:
 *
 *  - "UTF-8" for SRT subtitles. Matroska stores SubRip as codec id `S_TEXT/UTF8`, and
 *    mediainfo surfaces the encoding as the format, so an encoding name stands in for a
 *    subtitle format. mkvtoolnix, ffprobe and Plex all call it SRT.
 *  - Raw codec ids that reached `format` unmapped, such as "V_MJPEG" and "S_TEXT/WEBVTT".
 *  - Names used only in a spec document, such as "MLP FBA" for Dolby TrueHD.
 *  - "MPEG Audio", which covers three layers, where only the layer tells MP3 from MP2 and
 *    MP1.
 *
 * The stored data never changes. The `mediainfo_*` tables stay a verbatim record of what
 * mediainfo reported, with no normalized column and no rewrite on ingest. This is a pure
 * function applied when a value is rendered, so the raw mediainfo view remains the
 * provenance view and a user who prefers mediainfo's own vocabulary turns the whole thing
 * off through `ui.mediainfo_friendly_labels`.
 *
 * Nothing outside the display path may call this class. Task and processing code compares
 * raw values, as `FixIncompatibleAac` does by matching `format === 'AAC'`, and routing those
 * through a display label would make a user preference change what a task does rather than
 * what a page shows.
 *
 * {@see label()} returns its input unchanged for anything it does not recognize, which makes
 * an incomplete map safe: a format from a container this library has never seen degrades to
 * raw mediainfo text rather than to a wrong name. New entries are additive, and they belong
 * to values that are wrong or unusable rather than to renaming correct ones. HEVC, AVC,
 * Matroska and E-AC-3 are left alone.
 *
 * The class is pure and reads no configuration, and callers decide whether the preference is
 * enabled. That keeps it unit-testable and safe to call from a long-lived worker process.
 */
final class MediaInfoDisplayLabels
{
    public const string KIND_VIDEO = 'video';
    public const string KIND_AUDIO = 'audio';
    public const string KIND_TEXT  = 'text';

    /** The stream kinds with a translation table. `general`, meaning containers, has none. */
    public const array KINDS = [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT];

    /**
     * The characters left out around a `format_profile` before it is read, which SQLite's
     * `TRIM(x, chars)` takes as they are, so a filter reads a padded "Layer 3" as the table does.
     */
    public const string PROFILE_PADDING = " \t\n\r\x0B";

    /**
     * Entries decided by the `format` value alone, mapping a raw mediainfo format to a
     * display name.
     *
     * `SubRip` maps to `SRT` as well, so Matroska's "UTF-8" and an external .srt file's
     * "SubRip" collapse into one label rather than presenting as two subtitle formats.
     *
     * @var array<string, array<string, string>>
     */
    private const array STATIC_LABELS = [
        self::KIND_VIDEO => [
            'V_MJPEG'       => 'MJPEG',
            'V_QUICKTIME'   => 'QuickTime',
        ],
        self::KIND_AUDIO => [
            'MLP FBA'       => 'TrueHD',
            'DTS LBR'       => 'DTS Express',
        ],
        self::KIND_TEXT => [
            'UTF-8'         => 'SRT',
            'SubRip'        => 'SRT',
            'S_TEXT/WEBVTT' => 'WebVTT',
        ],
    ];

    /**
     * Entries that need a second column, mapping a raw format to a map from
     * `format_profile` to a display name.
     *
     * `format_profile` is the authority here rather than `codec_id`, for two reasons both
     * visible in the production library. `codec_id` is NULL for every MPEG Audio track
     * inside a bare .mp3 file, of which there are about 295,000, while the profile is
     * populated. And where both exist they disagree, with rows whose codec id says
     * `A_MPEG/L1` while the profile says Layer 3.
     *
     * A format listed here whose profile is missing or unrecognized falls through to
     * {@see STATIC_LABELS} and then to identity, so "MPEG Audio" stays "MPEG Audio" rather
     * than guessing a layer.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private const array PROFILE_LABELS = [
        self::KIND_AUDIO => [
            'MPEG Audio' => [
                'Layer 3' => 'MP3',
                'Layer 2' => 'MP2',
                'Layer 1' => 'MP1',
            ],
        ],
    ];

    /**
     * The display name for one track's format, or the input unchanged when no entry applies.
     *
     * @param string      $kind          One of {@see KINDS}; an unknown kind maps nothing.
     * @param string|null $format        Raw `format` value as stored.
     * @param string|null $formatProfile Raw `format_profile` of the same track row. Required
     *                                   for the MPEG Audio layer rule, ignored otherwise.
     */
    public static function label(string $kind, ?string $format, ?string $formatProfile = null): ?string
    {
        if ($format === null || $format === '') {
            return $format;
        }

        $profileMap = self::PROFILE_LABELS[$kind][$format] ?? null;
        if ($profileMap !== null && $formatProfile !== null) {
            $resolved = $profileMap[trim($formatProfile, self::PROFILE_PADDING)] ?? null;
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return self::STATIC_LABELS[$kind][$format] ?? $format;
    }

    /**
     * The raw values a filter written against `$displayValue` must match.
     *
     * Returns both shapes a caller needs to compile a condition. `formats` holds raw `format`
     * values matched by equality, and always contains `$displayValue` itself, so an unmapped
     * value compiles to the condition it would have without this class. `profiled` holds
     * format and profile pairs matched together, so filtering MP3 does not sweep in the MP2
     * and MP1 tracks that share the format "MPEG Audio".
     *
     * Reverse mapping is independent of the user preference. "SRT" finds SRT subtitles
     * whether or not the toggle is on, and a stats link reading SRT keeps working after its
     * buckets were merged under that label.
     *
     * @return array{formats: list<string>, profiled: list<array{format: string, profile: string}>}
     */
    public static function reverse(string $kind, string $displayValue): array
    {
        $formats = [$displayValue];
        foreach (self::STATIC_LABELS[$kind] ?? [] as $raw => $display) {
            if ($display === $displayValue && !in_array($raw, $formats, true)) {
                $formats[] = $raw;
            }
        }

        $profiled = [];
        foreach (self::PROFILE_LABELS[$kind] ?? [] as $raw => $profileMap) {
            foreach ($profileMap as $profile => $display) {
                if ($display === $displayValue) {
                    $profiled[] = ['format' => $raw, 'profile' => $profile];
                }
            }
        }

        return ['formats' => $formats, 'profiled' => $profiled];
    }

    /**
     * Every translation, for the reference table under the settings toggle.
     *
     * The settings page renders from this and nothing else, so the documentation the user
     * reads cannot drift from the mapping the app performs. A conditional entry carries a
     * readable `from`, such as "MPEG Audio (Layer 3)", rather than exposing the second column.
     *
     * @return list<array{kind: string, from: string, to: string}>
     */
    public static function entries(): array
    {
        $entries = [];
        foreach (self::KINDS as $kind) {
            // Every kind has a static table, which may be empty, and only some have a profile
            // table.
            foreach (self::STATIC_LABELS[$kind] as $raw => $display) {
                $entries[] = ['kind' => $kind, 'from' => $raw, 'to' => $display];
            }
            foreach (self::PROFILE_LABELS[$kind] ?? [] as $raw => $profileMap) {
                foreach ($profileMap as $profile => $display) {
                    $entries[] = ['kind' => $kind, 'from' => $raw . ' (' . $profile . ')', 'to' => $display];
                }
            }
        }

        return $entries;
    }

    /**
     * The rules of one kind, in the order {@see label()} reads them: the format and profile pairs,
     * then the formats decided alone. A filter compiles them into the label a track shows.
     *
     * @return array{profiled: list<array{format: string, profile: string, label: string}>, formats: array<string, string>}
     */
    public static function rules(string $kind): array
    {
        $profiled = [];
        foreach (self::PROFILE_LABELS[$kind] ?? [] as $format => $profileMap) {
            foreach ($profileMap as $profile => $display) {
                $profiled[] = ['format' => $format, 'profile' => $profile, 'label' => $display];
            }
        }

        return ['profiled' => $profiled, 'formats' => self::STATIC_LABELS[$kind] ?? []];
    }

    /**
     * True when `$kind` and `$column` name a column this class can translate, meaning the
     * `format` column of a stream kind that has a table. Callers use it to decide whether to
     * take the translating path.
     */
    public static function translates(string $kind, string $column): bool
    {
        return $column === 'format' && in_array($kind, self::KINDS, true);
    }

    /**
     * Raw columns a caller reads beside `format` for this kind's rules to resolve. That is
     * `format_profile` wherever a layer rule exists, and nothing for kinds decided by the
     * format string alone.
     *
     * Callers ask rather than hardcode, so the fetch list stays in step with
     * {@see PROFILE_LABELS}. Adding a conditional rule for another kind then cannot leave
     * its deciding column unfetched, which would degrade the rule to the raw format with no
     * test noticing.
     *
     * @return list<string>
     */
    public static function extraColumns(string $kind): array
    {
        return isset(self::PROFILE_LABELS[$kind]) ? ['format_profile'] : [];
    }
}
