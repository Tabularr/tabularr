<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\OwnFileReaders;
use App\Core\Files\PageReads;

/**
 * Everything of Tabularr's own that can hold a library file open for a page: the conversions of its
 * players, and the reads {@see PageReads} lists.
 */
final readonly class TabularrFileReaders implements OwnFileReaders
{
    public function __construct(
        private HlsSessionStopper $playback,
        private PageReads         $pageReads,
    ) {}

    #[\Override]
    public function letGoOf(string $path): void
    {
        $this->playback->freeForReplacement($path);
        $this->pageReads->letGoOf($path);
    }
}
