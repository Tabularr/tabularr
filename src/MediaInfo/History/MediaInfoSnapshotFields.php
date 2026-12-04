<?php

declare(strict_types=1);

namespace App\MediaInfo\History;

use App\Core\Database\SqlIdentifier;

/**
 * The stored `mediainfo_*` columns a snapshot keeps: the compare's curated field view, the
 * columns a track's label is built from, and the music tags.
 *
 * Each list names real columns, so a snapshot decodes through the same `fromRow()` the live
 * record uses, and a field it does not keep reads as null. `MediaInfoSnapshotFieldsTest`
 * holds every name to the fresh schema.
 */
final class MediaInfoSnapshotFields
{
    /** Container, duration, overall bit rate, size, title, muxing application and stream counts. */
    public const array GENERAL = [
        'format', 'file_size', 'duration', 'overall_bit_rate', 'title', 'encoded_application',
        'video_count', 'audio_count', 'text_count', 'menu_count',
    ];

    /** The ordering and label columns every track kind shares. */
    private const array TRACK_LABEL = [
        'stream_order', 'stream_kind_order', 'format', 'language', 'language_normalized', 'title',
        'default', 'forced',
    ];

    public const array VIDEO = [
        ...self::TRACK_LABEL,
        'format_profile', 'width', 'height', 'bit_depth', 'hdr_format', 'hdr_format_compatibility',
        'frame_rate', 'bit_rate', 'colour_primaries', 'scan_type',
    ];

    /** An audio label reads the codec id and the channel positions, beside the curated fields. */
    public const array AUDIO = [
        ...self::TRACK_LABEL,
        'codec_id', 'format_commercial_if_any', 'format_profile', 'format_additional_features',
        'channels', 'channel_positions', 'channel_layout', 'sampling_rate', 'bit_rate',
        'service_kind', 'delay',
    ];

    /**
     * A subtitle label reads the codec id, and `service_kind` carries hearing impaired. The UID,
     * the line count, and the duration let `EmbeddedTrackLineage` pair a replaced video's
     * tracks with the new video's, so a person's check of a track follows it through a remux.
     */
    public const array TEXT = [
        ...self::TRACK_LABEL,
        'codec_id', 'service_kind', 'element_count', 'unique_id', 'duration',
    ];

    /** Album, album artist, artist, title, track and disc position, year and genre. */
    public const array MUSIC = [
        'album', 'album_performer', 'performer', 'track_title', 'track_position',
        'track_position_total', 'part_position', 'part_position_total', 'genre', 'original_year',
        'recorded_date', 'original_released_date',
    ];

    /**
     * A quoted select list of one of the lists above, since `default` and `forced` are
     * keywords.
     *
     * @param list<string> $columns
     */
    public static function selectList(array $columns): string
    {
        return implode(', ', array_map(
            static fn(string $column): string => (string) SqlIdentifier::quote($column),
            $columns,
        ));
    }
}
