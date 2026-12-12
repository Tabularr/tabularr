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

    public static function of(FilenameTemplate $template): DetailedMediaInfoNeed
    {
        $fields = [];
        $everyTrack = false;
        foreach ($template->parts as $part) {
            if ($part->kind === 'naming') {
                $field = self::NAMING_TOKENS[$part->simplifiedName()] ?? null;
            } elseif ($part->kind === 'field') {
                $field = DetailedMediaInfoField::forColumn(strtolower($part->group . '.' . $part->field));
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
