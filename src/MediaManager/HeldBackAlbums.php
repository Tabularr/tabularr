<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\Cast;

/**
 * The albums that wave 1 of a parallel Scan & Update held back, because the scan still read their
 * new files, and the connections whose other titles wave 1 read in a full sync. Wave 2 reads the
 * held-back albums, so for such a connection the two waves together are one full sync, and wave 2
 * counts for these albums what a full sync counts, such as an album whose artist a person deleted
 * in Lidarr. See docs/MEDIA_MANAGERS.md "Titles a media manager no longer lists".
 */
final readonly class HeldBackAlbums
{
    /**
     * @param list<int> $titleIds The albums wave 1 held back.
     * @param list<int> $fullSyncs The connections wave 1 read in full but for these albums, as
     *        {@see MediaManagerSyncStats::fullSyncs()} answered them.
     */
    public function __construct(
        public array $titleIds,
        public array $fullSyncs,
    ) {}

    /** Whether wave 2 completes the full sync wave 1 began for this connection. */
    public function completeFullSyncOf(int $connectionId): bool
    {
        return in_array($connectionId, $this->fullSyncs, true);
    }

    /** @return array{titleIds: list<int>, fullSyncs: list<int>} The albums as plain values, which {@see fromSaved()} reads back. */
    public function toSaved(): array
    {
        return ['titleIds' => $this->titleIds, 'fullSyncs' => $this->fullSyncs];
    }

    /** The albums {@see toSaved()} wrote, or null for a value of another shape. */
    public static function fromSaved(mixed $saved): ?self
    {
        return is_array($saved)
            ? new self(Cast::toPositiveIntList($saved['titleIds'] ?? null), Cast::toPositiveIntList($saved['fullSyncs'] ?? null))
            : null;
    }
}
