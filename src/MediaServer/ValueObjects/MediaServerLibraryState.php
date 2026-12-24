<?php

declare(strict_types=1);

namespace App\MediaServer\ValueObjects;

use App\Core\Utils\Cast;

/**
 * Immutable snapshot of one media-server library's identity and freshness watermark, as
 * reported by the server or as stored in the `mediaserver_libraries` registry. See
 * docs/MEDIA_SERVERS.md "How the app reads a server".
 *
 * The three stamps are opaque rather than times. `$remoteUpdatedAt`, `$remoteScannedAt` and
 * `$remoteContentChangedAt` are raw version stamps whose only operation is equality against
 * the next reported tuple; see {@see self::isFreshAgainst()}. They are never converted to
 * this app's clock, never displayed and never compared with `<`, except where
 * {@see \App\MediaServer\Sync\MediaServerSyncAdapter::libraryScannedThrough()} reads one
 * as a time a file's mtime is compared with. Each service fills whichever it can:
 *
 * | service | updated | scanned | contentChanged |
 * |---|---|---|---|
 * | plex | `updatedAt` | `scannedAt` | `contentChangedAt`, all unix epoch |
 * | jellyfin | none | none | the newest item's `DateCreated` as unix epoch |
 *
 * Jellyfin exposes no library-level version counter, because `DateLastSaved` is absent from
 * both the listing and the detail, so its stamp is derived by a one-item probe; see
 * {@see fromJellyfinFamilyLibrary()}.
 *
 * `$libraryId` is TEXT because the family holds Plex's integers, Emby's numeric strings and
 * Jellyfin's 32-hex ids alike.
 */
final readonly class MediaServerLibraryState
{
    /**
     * `$lastWalkedAt` is storage-side bookkeeping, being the canonical datetime of the last
     * complete walk from `mediaserver_libraries.last_walked_at`, rather than part of the
     * server-reported tuple. It is null on states built from an API response, populated on
     * states loaded from the registry, and excluded from {@see self::isFreshAgainst()}. The
     * sync's app-scope staleness check compares it against `media_files.created_at`.
     *
     * `$remoteSavedWatermark` and `$walkedEntryTotal` are the incremental baseline, a second
     * piece of storage-side bookkeeping, equally absent from the reported tuple and equally
     * excluded from {@see self::isFreshAgainst()}. They answer where a filtered walk may
     * resume and what total it must reconcile against, rather than whether the server
     * changed. Both null means no baseline, which every caller reads as walk in full; see
     * {@see hasIncrementalBaseline()}.
     */
    public function __construct(
        public string  $libraryId,
        public ?string $uuid,
        public ?string $title,
        public ?string $libraryType,
        public ?int    $remoteUpdatedAt,
        public ?int    $remoteScannedAt,
        public ?int    $remoteContentChangedAt,
        public ?string $lastWalkedAt = null,
        /** Unix epoch in the server's clock domain rather than this app's. */
        public ?int    $remoteSavedWatermark = null,
        /** Unfiltered entry-grain `TotalRecordCount` observed when that watermark was taken. */
        public ?int    $walkedEntryTotal = null,
        /** Whether the library reads NFO files, null where the server does not say. */
        public ?bool   $readsNfo = null,
        /**
         * The server's id of the episode order the library's series follow when they set none,
         * such as Plex's `tmdbAiring` or `aired`, or for Jellyfin and Emby the provider whose aired
         * order that is, `tmdb` or `tvdb`, null where the server does not say.
         */
        public ?string $episodeOrder = null,
    ) {}

    /**
     * A copy carrying the incremental baseline a completed full walk established.
     *
     * Only a full walk may call this, because the pair claims that as of this watermark the
     * library held exactly this many items and the app has rows for all of them, which a
     * filtered walk has not earned. The filtered path advances the same two values through
     * the repository's narrow update, so it cannot reach the columns a full walk owns.
     */
    public function withIncrementalBaseline(?int $remoteSavedWatermark, ?int $walkedEntryTotal): self
    {
        return new self(
            libraryId             : $this->libraryId,
            uuid                  : $this->uuid,
            title                 : $this->title,
            libraryType           : $this->libraryType,
            remoteUpdatedAt       : $this->remoteUpdatedAt,
            remoteScannedAt       : $this->remoteScannedAt,
            remoteContentChangedAt: $this->remoteContentChangedAt,
            lastWalkedAt          : $this->lastWalkedAt,
            remoteSavedWatermark  : $remoteSavedWatermark,
            walkedEntryTotal      : $walkedEntryTotal,
            readsNfo              : $this->readsNfo,
            episodeOrder          : $this->episodeOrder,
        );
    }

    /**
     * Whether this state can anchor a filtered walk.
     *
     * Both halves are required, and the `&&` is the invariant rather than a convenience. A
     * watermark with no total gives a walk no way to prove it missed a deletion, and a total
     * with no watermark gives it nothing to filter on. Either alone is a walk that reports
     * success without having checked anything, which is worse than being slow.
     */
    public function hasIncrementalBaseline(): bool
    {
        return $this->remoteSavedWatermark !== null && $this->walkedEntryTotal !== null;
    }

    /**
     * Builds the reported state from a raw Plex `/library/sections` `Directory` entry, or
     * null when the section carries no usable numeric key and there is nothing to gate on.
     *
     * @param array<array-key, mixed> $section
     * @param string|null $episodeOrder The order the section's series follow when they set none,
     *                                  which the section's own settings hold, or null where it was not read.
     */
    public static function fromPlexSection(array $section, ?string $episodeOrder = null): ?self
    {
        $sectionId = Cast::toIntOrNull($section['key'] ?? null);
        if ($sectionId === null || $sectionId < 1) {
            return null;
        }
        return new self(
            libraryId             : (string) $sectionId,
            uuid                  : self::nonEmptyString($section['uuid'] ?? null),
            title                 : self::nonEmptyString($section['title'] ?? null),
            libraryType           : self::nonEmptyString($section['type'] ?? null),
            remoteUpdatedAt       : self::positiveIntOrNull($section['updatedAt'] ?? null),
            remoteScannedAt       : self::positiveIntOrNull($section['scannedAt'] ?? null),
            remoteContentChangedAt: self::positiveIntOrNull($section['contentChangedAt'] ?? null),
            episodeOrder          : $episodeOrder === null || trim($episodeOrder) === '' ? null : trim($episodeOrder),
        );
    }

    /**
     * Builds the reported state for a Jellyfin or Emby library from its
     * `/Library/VirtualFolders` entry and the newest contained item's `DateCreated`, as a
     * unix epoch, that the caller's freshness probe obtained.
     *
     * `$newestCreatedEpoch` is the only freshness signal these servers offer, and it signals
     * a content addition: it moves when an item is added and not when one is deleted or when
     * metadata is edited in place. That is the right gate for a plain scan, which populates
     * what it discovered; see docs/LIBRARY_SCAN_CONTRACT.md. Deletions and edits belong to
     * the force refresh, which never consults a watermark.
     *
     * `uuid` is null, because `/Library/VirtualFolders` returns `Guid: null` on Jellyfin
     * 10.11.11 and `ItemId` is already the `remote_library_id`, so restating it as the uuid would
     * add a second copy of the same key rather than an independent identity check. Returns
     * null when the folder has no `ItemId`, since there is nothing to key a row on.
     *
     * @param array<array-key, mixed> $virtualFolder
     * @param string|null $episodeProvider The provider the library reads its episodes from, `tmdb` or
     *     `tvdb`, whose aired order its series follow, null where the server did not say, see
     *     {@see \App\MediaServer\EpisodeOrders\LibraryEpisodeProvider}.
     */
    public static function fromJellyfinFamilyLibrary(array $virtualFolder, ?int $newestCreatedEpoch, ?string $episodeProvider = null): ?self
    {
        $libraryId = trim(Cast::toString($virtualFolder['ItemId'] ?? ''));
        if ($libraryId === '') {
            return null;
        }
        return new self(
            libraryId             : $libraryId,
            uuid                  : null,
            title                 : self::nonEmptyString($virtualFolder['Name'] ?? null),
            libraryType           : self::nonEmptyString($virtualFolder['CollectionType'] ?? null),
            remoteUpdatedAt       : null,
            remoteScannedAt       : null,
            remoteContentChangedAt: $newestCreatedEpoch !== null && $newestCreatedEpoch > 0 ? $newestCreatedEpoch : null,
            readsNfo              : self::readsNfo($virtualFolder),
            episodeOrder          : $episodeProvider,
        );
    }

    /**
     * Whether the library's own options leave its NFO reader on, null when it lists none.
     *
     * @param array<array-key, mixed> $virtualFolder
     */
    private static function readsNfo(array $virtualFolder): ?bool
    {
        $options = $virtualFolder['LibraryOptions'] ?? null;
        $disabled = is_array($options) ? $options['DisabledLocalMetadataReaders'] ?? null : null;

        return is_array($disabled) ? !in_array('Nfo', $disabled, true) : null;
    }

    /**
     * Whether this state carries any usable freshness signal at all.
     *
     * A state with all three stamps null compares fresh against another all-null state
     * forever, pinning a library to never being re-walked, which is the failure the Jellyfin
     * probe produces whenever it fails or the library is empty. Callers gate
     * {@see isFreshAgainst()} on this, so no signal means walk.
     */
    public function hasFreshnessSignal(): bool
    {
        return $this->remoteUpdatedAt !== null
            || $this->remoteScannedAt !== null
            || $this->remoteContentChangedAt !== null;
    }

    /**
     * Whether this stored state still matches the freshly `$reported` one, meaning the same
     * library identity in `uuid` and an unchanged stamp tuple.
     *
     * Any difference is stale and the library is re-walked: a value that advanced, meaning
     * the server changed something; a value that moved backwards, from a server restore or
     * rebuild; or a `uuid` mismatch, where Plex reused the section key for a different
     * library. `title` and `libraryType` are excluded, so cosmetic drift does not force a
     * walk.
     */
    public function isFreshAgainst(self $reported): bool
    {
        return $this->uuid === $reported->uuid
            && $this->remoteUpdatedAt === $reported->remoteUpdatedAt
            && $this->remoteScannedAt === $reported->remoteScannedAt
            && $this->remoteContentChangedAt === $reported->remoteContentChangedAt;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        $string = Cast::toString($value);
        return $string !== '' ? $string : null;
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        $int = Cast::toIntOrNull($value);
        return $int !== null && $int > 0 ? $int : null;
    }
}
