<?php

declare(strict_types=1);

namespace App\MediaInfo;

/**
 * Which values a fast MediaInfo read stores can hide another value that the detailed read
 * finds, for each field a task acts by.
 *
 * The rules are the table in docs/MEDIAINFO_PARSE_SPEED.md "Which fast values can hide another
 * value", which compares a fast and a detailed read of every file of the lab media. A track
 * waits for a field only when its fast values match a rule here, so an AAC, Opus, FLAC, or
 * Vorbis track never waits for its format, its channel layout, or its bit rate.
 *
 * A rule keys on what the fast read stored, because that is all Tabularr knows before the
 * detailed read. An AC-3, E-AC-3, DTS, or TrueHD track that a fast read did not open has no
 * Format Commercial If Any, while one the fast read opened carries it and reads the same in
 * detail. A plain DTS track has none at either read, so a DTS track with no commercial name
 * always waits for its format, because a fast read gives DTS-HD Master Audio as that too.
 */
final class FastReadFacts
{
    /** Audio formats whose stream a fast read can leave unopened, so its commercial name is empty and its other details with it. */
    private const array UNOPENED_WHEN_NO_COMMERCIAL_NAME = ['AC-3', 'E-AC-3', 'DTS', 'TrueHD'];

    /** Audio formats whose fast Channel Layout can be empty where the detailed read has one. */
    private const array LAYOUT_CAN_BE_EMPTY = ['AC-3', 'E-AC-3', 'DTS', 'TrueHD', 'MLP FBA'];

    /** Audio formats whose fast Bit Rate can be another figure than the detailed read's whatever else the fast read stored. */
    private const array BIT_RATE_ALWAYS_WAITS = ['MPEG Audio'];

    /**
     * Whether the detailed read can change any field of `$need` for these fast-read tracks.
     *
     * @param list<array<string, string>> $audio Each audio track's `format`, `format_commercial_if_any`, `channel_layout`, and `service_kind`.
     * @param list<array<string, string>> $video Each video track's `format`, `hdr_format`, `frame_count`, and `delay`.
     */
    public static function canHideAny(DetailedMediaInfoNeed $need, array $audio, array $video): bool
    {
        if ($need->firstTracksOnly) {
            $audio = array_slice($audio, 0, 1);
            $video = array_slice($video, 0, 1);
        }
        foreach ($need->fields as $field) {
            foreach ($field->isAudio() ? $audio : $video as $track) {
                if (self::canHide($field, $track)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the detailed read can change `$field` for one track, judged by what the fast
     * read stored for it.
     *
     * @param array<string, string> $track
     */
    public static function canHide(DetailedMediaInfoField $field, array $track): bool
    {
        $format = $track['format'] ?? '';
        $unopened = in_array($format, self::UNOPENED_WHEN_NO_COMMERCIAL_NAME, true) && ($track['format_commercial_if_any'] ?? '') === '';

        return match ($field) {
            DetailedMediaInfoField::AudioFormat => $unopened,
            DetailedMediaInfoField::AudioChannelLayout => in_array($format, self::LAYOUT_CAN_BE_EMPTY, true) && ($track['channel_layout'] ?? '') === '',
            DetailedMediaInfoField::AudioBitRate => $unopened || in_array($format, self::BIT_RATE_ALWAYS_WAITS, true),
            DetailedMediaInfoField::AudioServiceKind => $unopened && ($track['service_kind'] ?? '') === '',
            // A fast read leaves the delays empty, or the frame rate mode turned around, for
            // tracks of every format, and nothing it stores tells which.
            DetailedMediaInfoField::AudioDelay, DetailedMediaInfoField::VideoFrameRate, DetailedMediaInfoField::VideoDelay => true,
            // A fast read that stored a frame count stored the detailed read's.
            DetailedMediaInfoField::VideoFrameCount => ($track['frame_count'] ?? '') === '',
            // A fast read that left the video track's delay empty kept the length that counts
            // from 0 of a clock that may start far from it, and one that stored the delay kept
            // the length the file plays for.
            DetailedMediaInfoField::Length => ($track['delay'] ?? '') === '',
            // A fast read gives Dolby Vision without the HDR10 fallback the detailed read adds.
            DetailedMediaInfoField::VideoHdrFormat => str_contains($track['hdr_format'] ?? '', 'Dolby Vision')
                && !str_contains($track['hdr_format'] ?? '', 'SMPTE ST 2086'),
        };
    }
}
