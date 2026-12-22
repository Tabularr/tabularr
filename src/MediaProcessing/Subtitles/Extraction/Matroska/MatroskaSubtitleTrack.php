<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * A subtitle track's entry in the Tracks of a Matroska file, as the index read needs it.
 *
 * `$id` is mkvmerge's id of the track, its place among the track entries counted from 0, which
 * `mkvextract tracks` takes. `$encodingProblem` says why the read cannot undo the track's content
 * encoding, and is empty for a track it can undo or that has none.
 */
final readonly class MatroskaSubtitleTrack
{
    /** No content compression. */
    public const int NO_COMPRESSION = -1;

    /** zlib, ContentCompAlgo 0. */
    public const int ZLIB = 0;

    /** Header stripping, ContentCompAlgo 3, whose stripped bytes come back in front of every frame. */
    public const int HEADER_STRIPPING = 3;

    public function __construct(
        public int $id,
        public int $number,
        public int $uid,
        public string $codecId,
        public string $codecPrivate,
        public int $defaultDurationNs,
        public int $compression,
        public string $strippedHeader,
        public string $encodingProblem,
    ) {}
}
