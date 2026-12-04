<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * The outcome of resolving a media_title_id for a title_path.
 *
 * {@see $existedBefore} distinguishes a row that already existed, which is safe to cache for
 * the rest of a scan, from one created inside the caller's still-open write transaction, where
 * caching would leave a dangling cache entry if that transaction rolled back. See the per-scan
 * title cache in {@see \App\Library\Scanner\ScanState}.
 *
 * {@see $withheld} is true when no title holds the path and the file may not make one, so the
 * file is registered without a title. See {@see \App\Library\Identity\TitleMakingFileRule}.
 */
final readonly class TitleResolution
{
    public function __construct(
        public int  $id,
        public bool $existedBefore,
        public bool $withheld = false,
    ) {}

    /** No title holds the path and the file may not make one. */
    public static function withheld(): self
    {
        return new self(0, false, true);
    }

    /** Whether this resolution created the title or moved one to the path just now. */
    public function isNew(): bool
    {
        return $this->id > 0 && !$this->existedBefore;
    }
}
