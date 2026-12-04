<?php

declare(strict_types=1);

namespace App\MediaInfo;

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

    /** Whether the field belongs to an audio track rather than a video track. */
    public function isAudio(): bool
    {
        return match ($this) {
            self::AudioFormat, self::AudioChannelLayout, self::AudioBitRate, self::AudioDelay, self::AudioServiceKind => true,
            self::VideoFrameRate, self::VideoFrameCount, self::VideoDelay, self::VideoHdrFormat => false,
        };
    }
}
