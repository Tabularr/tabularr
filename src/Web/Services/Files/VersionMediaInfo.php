<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\MediaInfo\Models\MediaInfoRecord;
use App\Web\Presenters\MediaInfoCompare\CompareSource;

/**
 * The MediaInfo of one version of a file and where it was read from.
 *
 * `$capturedAt` is when a snapshot was taken, and empty for any other source.
 */
final readonly class VersionMediaInfo
{
    public function __construct(
        public MediaInfoRecord $record,
        public CompareSource   $source,
        public string          $capturedAt = '',
    ) {}
}
