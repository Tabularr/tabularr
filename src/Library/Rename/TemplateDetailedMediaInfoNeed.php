<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;

/**
 * The MediaInfo fields a filename template fills its tokens from that a fast read can get
 * wrong, so a rename by the template can wait for a file's Detailed MediaInfo.
 *
 * A naming token such as `{MediaInfo AudioCodec}` reads the first audio track or the first
 * video track, as {@see TemplateContextLoader} fills it. A `{group.field}` token reads a
 * library column, which may gather every track of its kind, so one of those asks about every
 * track. A template with neither kind of token needs nothing, and its files never wait.
 */
final class TemplateDetailedMediaInfoNeed
{
    /** @var array<string, DetailedMediaInfoField> Each naming token's simplified name and the field it renders from. */
    private const array NAMING_TOKENS = [
        'mediainfoaudio'                 => DetailedMediaInfoField::AudioFormat,
        'mediainfoaudiocodec'            => DetailedMediaInfoField::AudioFormat,
        'mediainfosimple'                => DetailedMediaInfoField::AudioFormat,
        'mediainfofull'                  => DetailedMediaInfoField::AudioFormat,
        'mediainfoaudiochannels'         => DetailedMediaInfoField::AudioChannelLayout,
        'mediainfovideodynamicrange'     => DetailedMediaInfoField::VideoHdrFormat,
        'mediainfovideodynamicrangetype' => DetailedMediaInfoField::VideoHdrFormat,
    ];

    /** @var array<string, DetailedMediaInfoField> Each library column a `{group.field}` token can name, and its field. */
    private const array CATALOG_FIELDS = [
        'audio.format'                     => DetailedMediaInfoField::AudioFormat,
        'audio.format_commercial_if_any'   => DetailedMediaInfoField::AudioFormat,
        'audio.format_additional_features' => DetailedMediaInfoField::AudioFormat,
        'audio.compression_mode'           => DetailedMediaInfoField::AudioFormat,
        'audio.channel_layout'             => DetailedMediaInfoField::AudioChannelLayout,
        'audio.channel_positions'          => DetailedMediaInfoField::AudioChannelLayout,
        'audio.bit_rate'                   => DetailedMediaInfoField::AudioBitRate,
        'audio.delay'                      => DetailedMediaInfoField::AudioDelay,
        'audio.delay_source'               => DetailedMediaInfoField::AudioDelay,
        'audio.video_delay'                => DetailedMediaInfoField::AudioDelay,
        'audio.service_kind'               => DetailedMediaInfoField::AudioServiceKind,
        'video.frame_rate'                 => DetailedMediaInfoField::VideoFrameRate,
        'video.frame_rate_mode'            => DetailedMediaInfoField::VideoFrameRate,
        'video.frame_rate_num'             => DetailedMediaInfoField::VideoFrameRate,
        'video.frame_rate_den'             => DetailedMediaInfoField::VideoFrameRate,
        'video.frame_count'                => DetailedMediaInfoField::VideoFrameCount,
        'general.frame_rate'               => DetailedMediaInfoField::VideoFrameRate,
        'general.frame_count'              => DetailedMediaInfoField::VideoFrameCount,
        'video.delay'                      => DetailedMediaInfoField::VideoDelay,
        'video.delay_source'               => DetailedMediaInfoField::VideoDelay,
        'video.hdr_format'                 => DetailedMediaInfoField::VideoHdrFormat,
        'video.hdr_format_compatibility'   => DetailedMediaInfoField::VideoHdrFormat,
    ];

    public static function of(FilenameTemplate $template): DetailedMediaInfoNeed
    {
        $fields = [];
        $everyTrack = false;
        foreach ($template->parts as $part) {
            if ($part->kind === 'naming') {
                $field = self::NAMING_TOKENS[$part->simplifiedName()] ?? null;
            } elseif ($part->kind === 'field') {
                $field = self::CATALOG_FIELDS[strtolower($part->group . '.' . $part->field)] ?? null;
                $everyTrack = $everyTrack || $field !== null;
            } else {
                $field = null;
            }
            if ($field !== null) {
                $fields[] = $field;
            }
        }
        if ($fields === []) {
            return DetailedMediaInfoNeed::none();
        }

        return $everyTrack ? DetailedMediaInfoNeed::ofEveryTrack(...$fields) : DetailedMediaInfoNeed::ofFirstTracks(...$fields);
    }
}
