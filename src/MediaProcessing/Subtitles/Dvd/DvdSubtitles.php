<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Dvd;

/**
 * The VobSub tracks of a VOB file that Tabularr can read with what the DVD's IFO file says of them,
 * or why it can read none.
 */
final readonly class DvdSubtitles
{
    /**
     * @param list<DvdSubtitleStream> $streams the tracks the VOB holds, in the order of their substreams
     * @param string $gap why the languages and the colors are not known, a sentence a report prints
     *     after the one that names the track, or '' when they are
     */
    public function __construct(public array $streams, public string $gap = '') {}
}
