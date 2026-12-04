<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * What a media table selection holds: its files and their size on disk, for the selection band.
 */
final readonly class MediaSelectionTotals
{
    public function __construct(
        public int $files,
        public int $bytes,
    ) {}
}
