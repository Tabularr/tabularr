<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

/**
 * The track edits a conversion to MKV writes in the same mkvmerge run, so the new file holds them
 * from the start. The removed tracks are counted, because the output then holds fewer tracks than
 * the source on purpose. The subtitle files are tracks of the source that mkvmerge cannot read out of
 * it, which it adds after the source's own.
 */
final readonly class MkvTrackChanges
{
    /**
     * @param list<string> $options raw mkvmerge options that stand before the source
     * @param list<string> $order the `--track-order` selectors, or none to keep the source's order
     * @param list<string>|null $subtitleFiles the subtitle files whose one track each is added to a
     *     DVD's VOB file, which is then read alone, or null for any other source
     */
    public function __construct(
        public array $options = [],
        public array $order = [],
        public int $removedAudio = 0,
        public int $removedSubtitles = 0,
        public ?array $subtitleFiles = null,
    ) {}
}
