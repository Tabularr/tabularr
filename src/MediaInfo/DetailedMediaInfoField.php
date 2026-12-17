<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\MediaInfo\Parsing\MediaInfoFieldNames;

/**
 * A group of stored MediaInfo fields that a fast read can leave empty or read differently from
 * the detailed read, which a task names when it acts on a file by one of them.
 *
 * Each case is one or more rows of {@see MediaInfoParseSpeed::FAST_DIFFERENCES}, grouped as the
 * tasks use them: a filename token of the audio format reads Format, Format Commercial If Any,
 * and Format Additional Features together, so they are one case. {@see FastReadFacts} says for
 * which tracks the detailed read can change each one.
 */
enum DetailedMediaInfoField: string
{
    /** An audio track's Format, Format Commercial If Any, Format Additional Features, and Compression Mode. */
    case AudioFormat = 'audio_format';

    /** An audio track's Channel Layout and Channel Positions. */
    case AudioChannelLayout = 'audio_channel_layout';

    /** An audio track's Bit Rate. */
    case AudioBitRate = 'audio_bit_rate';

    /** An audio track's Delay, Delay Source, and Video Delay. */
    case AudioDelay = 'audio_delay';

    /** An audio track's Service Kind, which marks a commentary track. */
    case AudioServiceKind = 'audio_service_kind';

    /** A video track's Frame Rate, Frame Rate Mode, and Frame Rate Num and Den. */
    case VideoFrameRate = 'video_frame_rate';

    /** A video track's Frame Count, which a fast read can leave empty. */
    case VideoFrameCount = 'video_frame_count';

    /** A video track's Delay and Delay Source. */
    case VideoDelay = 'video_delay';

    /** A video track's HDR Format and its compatibility. */
    case VideoHdrFormat = 'video_hdr_format';

    /**
     * The file's length and each subtitle track's length, which count from the start of a clock
     * that starts far from 0 only once a read gave the video track's delay, as
     * {@see LateClockLength} reads them.
     */
    case Length = 'length';

    /** @var array<string, self> Each stored column, as `table.column`, that a fast read can get wrong, and its field. */
    private const array COLUMNS = [
        'audio.format'                     => self::AudioFormat,
        'audio.format_commercial_if_any'   => self::AudioFormat,
        'audio.format_additional_features' => self::AudioFormat,
        'audio.compression_mode'           => self::AudioFormat,
        'audio.channel_layout'             => self::AudioChannelLayout,
        'audio.channel_positions'          => self::AudioChannelLayout,
        'audio.bit_rate'                   => self::AudioBitRate,
        'audio.delay'                      => self::AudioDelay,
        'audio.delay_source'               => self::AudioDelay,
        'audio.video_delay'                => self::AudioDelay,
        'audio.service_kind'               => self::AudioServiceKind,
        'video.frame_rate'                 => self::VideoFrameRate,
        'video.frame_rate_mode'            => self::VideoFrameRate,
        'video.frame_rate_num'             => self::VideoFrameRate,
        'video.frame_rate_den'             => self::VideoFrameRate,
        'video.frame_count'                => self::VideoFrameCount,
        'general.frame_rate'               => self::VideoFrameRate,
        'general.frame_count'              => self::VideoFrameCount,
        'video.delay'                      => self::VideoDelay,
        'video.delay_source'               => self::VideoDelay,
        'video.hdr_format'                 => self::VideoHdrFormat,
        'video.hdr_format_compatibility'   => self::VideoHdrFormat,
        'general.duration'                 => self::Length,
        'text.duration'                    => self::Length,
    ];

    /**
     * The field of a stored column, named `table.column` as a `{group.field}` filename token
     * names it, such as `audio.format_commercial_if_any`, or null for a column a fast read stores
     * as the detailed read does.
     */
    public static function forColumn(string $column): ?self
    {
        return self::COLUMNS[$column] ?? null;
    }

    /**
     * The field a MediaInfo condition of a run's File Filters tests, such as `Format_Commercial_IfAny`
     * of an Audio track, or null for a key a fast read stores as the detailed read does. The key
     * matches without regard to case, as the condition does.
     */
    public static function forFilterKey(string $trackType, string $key): ?self
    {
        $columns = match (strtolower($trackType)) {
            'general' => MediaInfoFieldNames::GENERAL,
            'video' => MediaInfoFieldNames::VIDEO,
            'audio' => MediaInfoFieldNames::AUDIO,
            default => [],
        };
        foreach ($columns as $name => $column) {
            if (strcasecmp($name, $key) === 0) {
                return self::forColumn(strtolower($trackType) . '.' . $column);
            }
        }

        return null;
    }

    /** Whether the field belongs to an audio track rather than a video track. */
    public function isAudio(): bool
    {
        return match ($this) {
            self::AudioFormat, self::AudioChannelLayout, self::AudioBitRate, self::AudioDelay, self::AudioServiceKind => true,
            self::VideoFrameRate, self::VideoFrameCount, self::VideoDelay, self::VideoHdrFormat, self::Length => false,
        };
    }
}
