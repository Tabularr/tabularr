<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

/**
 * The track edits a conversion to MKV writes in the same mkvmerge run, so the new file holds them
 * from the start. The removed tracks are counted, because the output then holds fewer tracks than
 * the source on purpose.
 */
final readonly class MkvTrackChanges
{
    /**
     * @param list<string> $options raw mkvmerge options that stand before the source
     * @param list<string> $order the `--track-order` selectors, or none to keep the source's order
     */
    public function __construct(
        public array $options = [],
        public array $order = [],
        public int $removedAudio = 0,
        public int $removedSubtitles = 0,
    ) {}
}
