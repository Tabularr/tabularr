<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Core\ScriptTaskApi;

/**
 * Where the bitrate {@see VideoBitrate} gives a video track comes from, stored beside it as the
 * track's `bit_rate_figure_source`, where null means MediaInfo's own figure for the track.
 */
#[ScriptTaskApi('Where the figure VideoBitrate answers comes from.')]
enum VideoBitrateSource: string
{
    /** The video stream's size over its length, because MediaInfo gives the track no bitrate. */
    case StreamSize = 'stream_size';

    /** The file's overall bitrate less its audio, because MediaInfo gives the track no bitrate and no size. */
    case File = 'file';

    /** The file's overall bitrate less its audio, because the track's own figure is far from it. */
    case FileFarFromTrack = 'file_far';

    /**
     * The file's overall bitrate less the audio bitrates the file's own streams give, because the
     * file kept the statistics tags of the file it was made from.
     */
    case FileWithCopiedStatistics = 'file_copied';

    /**
     * The sentence that says where the figure comes from, which the Bitrate column's tooltip and Find
     * Low Bitrate for Resolution show. `$trackFigure` is the track's own figure in words, as 3.0 Mbps,
     * which the sentence of a figure far from it names when it is given.
     */
    public function sentence(?string $trackFigure = null): string
    {
        return match ($this) {
            self::StreamSize               => "The video stream's size over its length, because MediaInfo gives the video no bitrate",
            self::File                     => "The file's overall bitrate less its audio",
            self::FileFarFromTrack         => $trackFigure === null
                ? "The file's overall bitrate less its audio, because the video track's own bitrate is far from it"
                : sprintf("The file's overall bitrate less its audio, because the video track's %s is far from it", $trackFigure),
            self::FileWithCopiedStatistics => "The file's overall bitrate less its audio, because the file kept the statistics tags of the file it was made from, so MediaInfo's track bitrates are that file's",
        };
    }
}
