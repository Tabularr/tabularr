<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * The result of inserting a new media_files row through
 * {@see \App\Library\Services\LiveFileRegistrar::insertNewFileRow()}: the new file id,
 * its resolved media_item_id, the resolved title id, and whether that title already existed.
 *
 * A scan uses the last of those to decide whether to cache the title id for the rest of the
 * run, because a title created inside a still-open transaction is not cached. See
 * {@see TitleResolution}.
 *
 * A file without a title has item id 0 and title id 0. {@see $adoptedFileIds} are the files
 * without a title that joined the title this insert created. {@see $movedEpisodes} is set where the file
 * had a row before and its line went to other episodes of its series, and {@see $leftTitleId} is the
 * title its line left for another one, or 0.
 */
final readonly class RegisteredFileRow
{
    /** @param list<int> $adoptedFileIds */
    public function __construct(
        public int  $mediaFileId,
        public int  $mediaItemId,
        public int  $titleId,
        public bool $titleExistedBefore,
        public array $adoptedFileIds = [],
        public ?MovedEpisodes $movedEpisodes = null,
        public int  $leftTitleId = 0,
    ) {}

    /** Whether the file was registered without a title. */
    public function isUntitled(): bool
    {
        return $this->titleId < 1;
    }
}
