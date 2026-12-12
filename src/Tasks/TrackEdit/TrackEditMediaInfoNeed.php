<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;

/**
 * The fields of the stored MediaInfo that an Edit Tracks recipe can read, which a fast read can
 * get wrong. The launch plans each file by them and the run acts by that plan, so both ask the
 * same question: whether the row the plan is made from can hide a value of one of them.
 */
final class TrackEditMediaInfoNeed
{
    /**
     * A recipe's conditions, its sort rules, and its track titles read a track's codec, channel
     * layout, bit rate, service kind, and HDR format, and every recipe names them all, because a
     * recipe is not read here for the ones it uses.
     */
    public static function fields(): DetailedMediaInfoNeed
    {
        return DetailedMediaInfoNeed::ofEveryTrack(
            DetailedMediaInfoField::AudioFormat,
            DetailedMediaInfoField::AudioChannelLayout,
            DetailedMediaInfoField::AudioBitRate,
            DetailedMediaInfoField::AudioServiceKind,
            DetailedMediaInfoField::VideoHdrFormat,
        );
    }
}
