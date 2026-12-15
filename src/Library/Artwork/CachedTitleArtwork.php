<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkAsk;
use App\ImageCache\ArtworkCacheEntry;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\ImageCache\OversizedPoster;
use App\Library\Models\ArtworkKind;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\Notifications\NotificationPosters;

/**
 * A title's artwork through the on-disk cache: a fresh entry answers, and otherwise
 * {@see TitleArtworkResolver} walks the source precedence and the cache keeps the image or the
 * miss. A metadata provider's image is read only through {@see providerImage()}, so a chat
 * message never carries one, because a message has no room for TMDB's attribution.
 *
 * The artwork proxy and the chat messages' posters read through it, so a message attaches the
 * poster the pages show and both share one cache key. A message's read stops when its budget is
 * spent and records no miss.
 */
final class CachedTitleArtwork implements NotificationPosters
{
    /**
     * The version of what a title's plain key holds and what its address answers. A browser keeps
     * the answer to an address that names a version, so a change to what an address answers bumps
     * it, and every address a page gives changes with it.
     *
     * It was bumped to 3 when Jellyfin and Emby joined the source list, because a miss recorded
     * before was decided without asking them. It is 4 since the artwork route answers a plain
     * address that no media manager or media server holds an image for with the metadata
     * provider's image, so a browser that kept the 404 of a recorded miss asks again.
     */
    public const int SOURCE_POLICY_VERSION = 4;

    /** The cache key prefix of an album's cover from its own folder, followed by the title id. */
    public const string FOLDER_PREFIX = ArtworkCacheStore::FOLDER_PREFIX;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly TitleArtworkResolver $artworkResolver,
        private readonly ArtworkCacheStore $artworkCacheStore,
    ) {}

    /**
     * The title's image of one kind, or null when no source has one.
     *
     * @param ArtworkFetchDiagnostics|null $ahead collects why a source gave no image, for
     *        {@see savePoster()}, whose image counts as one nobody opened yet
     */
    public function image(int $mediaTitleId, ArtworkKind $kind, ?ArtworkAsk $ask = null, ?ArtworkFetchDiagnostics $ahead = null): ?CoverImage
    {
        $image = $this->cachedOrResolved(
            self::cacheKey($mediaTitleId, $kind),
            $mediaTitleId,
            fn(): string => $this->artworkResolver->origin($mediaTitleId),
            fn(ArtworkFetchDiagnostics $diagnostics, ?ImageValidator $held): ?ResolvedArtwork => $this->artworkResolver->resolve($mediaTitleId, $kind, diagnostics: $diagnostics, held: $held),
            $kind === ArtworkKind::Poster,
            $ask,
            $ahead,
        );
        if ($image === null && $ask?->wasRefused() !== true) {
            $this->logger->debug('No artwork for media_title_id=' . $mediaTitleId . ' type=' . $kind->value, LogCategory::forClass(self::class));
        }

        return $image;
    }

    /**
     * {@see ArtworkCacheStore::versionOf()} of a title's image of one kind from the source it comes
     * from: its media managers and media servers, its metadata providers, or an album's own folder,
     * against the origin it would come from now, so a new match or a changed cover changes the
     * image's address.
     */
    public function version(int $mediaTitleId, ArtworkKind $kind, ArtworkFrom $from, string $origin): ?string
    {
        return match ($from) {
            ArtworkFrom::Provider => $this->artworkCacheStore->versionOf(MetadataProviderImageKeys::TITLE_PREFIX . $mediaTitleId . '_' . $kind->value, '', static fn(): string => $origin),
            ArtworkFrom::Folder   => $this->artworkCacheStore->versionOf(self::folderKey($mediaTitleId), '', static fn(): string => $origin),
            default               => $this->artworkCacheStore->versionOf(self::cacheKey($mediaTitleId, $kind), self::dueKey($mediaTitleId), static fn(): string => $origin),
        };
    }

    /**
     * Whether the title's media managers and media servers answered that none holds an image of the
     * kind, as a miss the cache still records for the sources the title has now.
     */
    public function sourcesHoldNone(int $mediaTitleId, ArtworkKind $kind, string $origin): bool
    {
        return $this->artworkCacheStore->holdsMiss(self::cacheKey($mediaTitleId, $kind), self::dueKey($mediaTitleId), $origin);
    }

    /**
     * The facts {@see pageSource()} chooses a poster's source by, with the folder cover of each album
     * that can show one. The addresses of a page's posters and Save Posters both take them from here,
     * so the poster that is saved ahead is the one the page shows.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, TitleArtworkFacts>
     */
    public function posterFacts(TitleArtworkFactsReader $reader, array $mediaTitleIds): array
    {
        return $reader->withFolderCovers(
            $reader->forTitles($mediaTitleIds),
            fn(int $id, TitleArtworkFacts $title): bool => $this->sourcesHoldNone($id, ArtworkKind::Poster, $title->origin()),
        );
    }

    /**
     * Where a page reads a title's image of one kind. {@see TitleArtworkFacts::from()} decides it,
     * except that a kind the media managers and media servers may hold, but which the cache records
     * they answered none of, comes from a provider that holds it, or else from the album's own
     * folder, because the artwork route would serve that image anyway. An album whose folder was
     * asked and gave no picture has no source. {@see \App\Web\Services\TitleArtworkUrls} gives the
     * page the address of that source, and {@see TitlePosterSaver} saves its poster ahead of the page.
     */
    public function pageSource(int $mediaTitleId, ?TitleArtworkFacts $facts, ArtworkKind $kind): ArtworkFrom
    {
        if ($facts === null || $mediaTitleId < 1) {
            return ArtworkFrom::Nothing;
        }
        $source = $facts->from($kind);
        if ($source === ArtworkFrom::Sources && ($facts->providerHolds($kind) || $facts->folderHolds($kind))
            && $this->sourcesHoldNone($mediaTitleId, $kind, $facts->origin())) {
            $source = $facts->providerHolds($kind) ? ArtworkFrom::Provider : ArtworkFrom::Folder;
        }
        if ($source === ArtworkFrom::Folder && $this->folderHoldsNone($mediaTitleId, $facts->folderOrigin())) {
            return ArtworkFrom::Nothing;
        }

        return $source;
    }

    /**
     * Whether an album's own folder was asked and gave no picture, as when MediaInfo records a cover
     * its file holds no picture of, as a miss the cache still records for the cover it has now.
     */
    public function folderHoldsNone(int $mediaTitleId, string $origin): bool
    {
        return $this->artworkCacheStore->holdsMiss(self::folderKey($mediaTitleId), '', $origin);
    }

    /**
     * Whether a page that shows the title now waits for its poster to be fetched. It does not where
     * the cache holds the poster, also one whose source is asked after the page shows it, nor
     * where no source holds one.
     */
    public function posterWaits(int $mediaTitleId, ?TitleArtworkFacts $facts): bool
    {
        $kind = ArtworkKind::Poster;
        $source = $this->pageSource($mediaTitleId, $facts, $kind);

        return $facts !== null && $source !== ArtworkFrom::Nothing && $this->version($mediaTitleId, $kind, $source, match ($source) {
            ArtworkFrom::Provider => $facts->providerOrigin($kind),
            ArtworkFrom::Folder   => $facts->folderOrigin(),
            default               => $facts->origin(),
        }) === null;
    }

    /**
     * Saves the title's poster ahead of the pages, from the source {@see pageSource()} named, as an
     * image nobody opened yet. When the media managers and media servers hold none, the artwork
     * route serves the provider's or the album folder's, so that one is saved then. One of them that
     * did not answer saves nothing in its place, because it may hold the poster.
     */
    public function savePoster(int $mediaTitleId, ArtworkFrom $source, ArtworkFetchDiagnostics $ahead): ?CoverImage
    {
        if ($source === ArtworkFrom::Nothing) {
            return null;
        }
        $image = $source === ArtworkFrom::Sources ? $this->image($mediaTitleId, ArtworkKind::Poster, ahead: $ahead) : null;
        if ($image === null && $source !== ArtworkFrom::Folder && $ahead->errors === []) {
            $image = $this->providerImage($mediaTitleId, ArtworkKind::Poster, ahead: $ahead);
        }
        if ($image === null && $source !== ArtworkFrom::Provider && $ahead->errors === []) {
            $image = $this->folderImage($mediaTitleId, ahead: $ahead);
        }

        return $image;
    }

    /**
     * Makes the pictures of the titles asked about at their next look, as a Get Latest of them does.
     *
     * @param list<int> $mediaTitleIds
     */
    public function askAgain(array $mediaTitleIds): void
    {
        $this->artworkCacheStore->markDue(array_map(self::dueKey(...), $mediaTitleIds));
    }

    public function poster(int $titleId, ?\Closure $outOfTime = null): ?CoverImage
    {
        if ($titleId < 1) {
            return null;
        }
        $cacheKey = self::cacheKey($titleId, ArtworkKind::Poster);
        $origin = fn(): string => $this->artworkResolver->origin($titleId);
        $cached = $this->artworkCacheStore->read($cacheKey, $origin, self::dueKey($titleId));
        if ($cached !== null) {
            return $cached->isMiss() ? null : $cached->image;
        }
        // A message does not wait for the question a page asks once it has the image.
        $held = $this->artworkCacheStore->heldEntry($cacheKey);
        if ($held !== null && self::isSameSource($held['origin'], $origin())) {
            return $held['image'];
        }
        // A miss is left unrecorded, because a source that has not read a new title yet would
        // otherwise hide its poster from the pages for the miss's lifetime.
        $resolved = $this->artworkResolver->resolve($titleId, ArtworkKind::Poster, outOfTime: $outOfTime);
        if ($resolved === null) {
            return null;
        }
        $image = OversizedPoster::shrink($resolved->image);
        $this->artworkCacheStore->storeImage($cacheKey, $image, $origin());

        return $image;
    }

    /**
     * A title's image of one kind from its metadata providers, cached under a key of its own so
     * the expiry finds every provider image by its name. See docs/METADATA_PROVIDERS.md "Provider
     * artwork and credits".
     */
    public function providerImage(int $mediaTitleId, ArtworkKind $kind, ?ArtworkAsk $ask = null, ?ArtworkFetchDiagnostics $ahead = null): ?CoverImage
    {
        return $this->cachedOrResolved(
            MetadataProviderImageKeys::TITLE_PREFIX . $mediaTitleId . '_' . $kind->value,
            null,
            fn(): string => $this->artworkResolver->providerOrigin($mediaTitleId, $kind),
            fn(ArtworkFetchDiagnostics $diagnostics): ?ResolvedArtwork => $this->artworkResolver->resolveFromProviders($mediaTitleId, $kind, $diagnostics),
            $kind === ArtworkKind::Poster,
            $ask,
            $ahead,
        );
    }

    /**
     * An album's cover from its own folder, the image file there or the cover embedded in its music,
     * read once and cached under a key of its own whose origin names the file and its stamp, so a
     * changed cover is read again and an unchanged one never is while the cache holds it. A title
     * with no such cover, which every movie and series is, records nothing.
     */
    public function folderImage(int $mediaTitleId, ?ArtworkAsk $ask = null, ?ArtworkFetchDiagnostics $ahead = null): ?CoverImage
    {
        $origin = $this->artworkResolver->folderOrigin($mediaTitleId);
        if ($origin === '') {
            return null;
        }

        return $this->cachedOrResolved(
            self::folderKey($mediaTitleId),
            null,
            static fn(): string => $origin,
            fn(ArtworkFetchDiagnostics $diagnostics): ?ResolvedArtwork => $this->artworkResolver->resolveFromFolder($mediaTitleId, $diagnostics),
            true,
            $ask,
            $ahead,
        );
    }

    /**
     * A season's poster from the media servers that hold it or, with `$fromProvider`, from the
     * title's metadata providers. Each is cached under a key of its own, the provider's under
     * the prefix the expiry deletes by.
     */
    public function seasonImage(int $mediaTitleId, int $seasonNumber, bool $fromProvider, ?ArtworkAsk $ask = null): ?CoverImage
    {
        $suffix = $mediaTitleId . '_s' . $seasonNumber . '_poster';

        return $this->cachedOrResolved(
            $fromProvider ? MetadataProviderImageKeys::TITLE_PREFIX . $suffix : 'v' . self::SOURCE_POLICY_VERSION . '_' . $suffix,
            $fromProvider ? null : $mediaTitleId,
            $fromProvider
                ? fn(): string => $this->artworkResolver->providerSeasonOrigin($mediaTitleId, $seasonNumber)
                : fn(): string => $this->artworkResolver->origin($mediaTitleId),
            fn(ArtworkFetchDiagnostics $diagnostics, ?ImageValidator $held): ?ResolvedArtwork => $fromProvider
                ? $this->artworkResolver->resolveSeasonFromProviders($mediaTitleId, $seasonNumber, $diagnostics)
                : $this->artworkResolver->resolveTitleSeason($mediaTitleId, $seasonNumber, $diagnostics, $held),
            true,
            $ask,
        );
    }

    /**
     * An episode's still from the media servers that hold it or, with `$fromProvider`, from the
     * title's metadata providers, cached as {@see seasonImage()} caches.
     */
    public function episodeImage(int $mediaTitleId, int $seasonNumber, int $episodeNumber, bool $fromProvider, ?ArtworkAsk $ask = null): ?CoverImage
    {
        $suffix = $mediaTitleId . '_s' . $seasonNumber . 'e' . $episodeNumber . '_still';

        return $this->cachedOrResolved(
            $fromProvider ? MetadataProviderImageKeys::TITLE_PREFIX . $suffix : 'v' . self::SOURCE_POLICY_VERSION . '_' . $suffix,
            $fromProvider ? null : $mediaTitleId,
            $fromProvider
                ? fn(): string => $this->artworkResolver->providerEpisodeOrigin($mediaTitleId, $seasonNumber, $episodeNumber)
                : fn(): string => $this->artworkResolver->origin($mediaTitleId),
            fn(ArtworkFetchDiagnostics $diagnostics, ?ImageValidator $held): ?ResolvedArtwork => $fromProvider
                ? $this->artworkResolver->resolveEpisodeFromProviders($mediaTitleId, $seasonNumber, $episodeNumber, $diagnostics)
                : $this->artworkResolver->resolveTitleEpisode($mediaTitleId, $seasonNumber, $episodeNumber, $diagnostics, $held),
            false,
            $ask,
        );
    }

    /**
     * Deletes every cached image and miss of the titles, so the next request asks the sources in their
     * order again. Saving a title's first source, and a provider's fetch that brings other images, call it.
     *
     * @param list<int> $mediaTitleIds
     */
    public function forget(array $mediaTitleIds): void
    {
        $prefixes = [];
        foreach ($mediaTitleIds as $id) {
            $prefixes[] = 'v' . self::SOURCE_POLICY_VERSION . '_' . $id . '_';
            $prefixes[] = MetadataProviderImageKeys::TITLE_PREFIX . $id . '_';
            $prefixes[] = self::FOLDER_PREFIX . $id . '_';
        }
        $this->artworkCacheStore->deleteKeysUnder($prefixes);
    }

    /**
     * The cached image or miss under the key, or else the resolved image, which is cached too.
     *
     * An image past its lifetime, one its source's item changed after, and one Get Latest marked
     * are asked about. A request with an {@see ArtworkAsk} has the held one at once and the question
     * after it. An image of another source is never served, because it may be another work's, so its
     * source is waited for.
     *
     * @param int|null $dueTitleId the title whose mark makes the image asked about, null for none
     * @param (\Closure(): string)|null $origin
     * @param \Closure(ArtworkFetchDiagnostics, ?ImageValidator): ?ResolvedArtwork $resolve
     * @param ArtworkFetchDiagnostics|null $ahead as {@see image()} takes it
     */
    private function cachedOrResolved(string $cacheKey, ?int $dueTitleId, ?\Closure $origin, \Closure $resolve, bool $isPoster, ?ArtworkAsk $ask, ?ArtworkFetchDiagnostics $ahead = null): ?CoverImage
    {
        $read = fn(): ?ArtworkCacheEntry => $this->artworkCacheStore->read($cacheKey, $origin, $dueTitleId === null ? '' : self::dueKey($dueTitleId));
        $cached = $read();
        if ($cached !== null) {
            return $cached->isMiss() ? null : $cached->image;
        }
        $held = $ask === null ? null : $this->artworkCacheStore->heldEntry($cacheKey);
        if ($ask !== null && $held !== null && self::isSameSource($held['origin'], $origin === null ? '' : $origin())) {
            $ask->askLater(function () use ($read, $cacheKey, $origin, $resolve, $isPoster): void {
                // Another request may have asked meanwhile.
                if ($read() === null) {
                    $this->resolveAndStore($cacheKey, $origin, $resolve, $isPoster);
                }
            });

            return $held['image'];
        }
        if ($ask !== null && !$ask->enter()) {
            return null;
        }
        try {
            return $this->resolveAndStore($cacheKey, $origin, $resolve, $isPoster, $ahead);
        } finally {
            $ask?->leave();
        }
    }

    /**
     * Asks the sources for an image and stores the answer. A source may confirm the held image, send
     * another, or say it is gone. One whose sources failed to answer goes on being served and is
     * asked about again an hour later, and so is a first ask no source answered, as a miss that ends
     * then. A miss is cached, because reaching one costs about 25 requests (see ServarrCoverClient's
     * path, filename, and key fan-out).
     *
     * @param (\Closure(): string)|null $origin
     * @param \Closure(ArtworkFetchDiagnostics, ?ImageValidator): ?ResolvedArtwork $resolve
     * @param ArtworkFetchDiagnostics|null $ahead as {@see image()} takes it
     */
    private function resolveAndStore(string $cacheKey, ?\Closure $origin, \Closure $resolve, bool $isPoster, ?ArtworkFetchDiagnostics $ahead = null): ?CoverImage
    {
        $heldEntry = $this->artworkCacheStore->heldEntry($cacheKey);
        // A picture of another item may be another work's, so it never stands in for this one.
        $held = $heldEntry !== null && ($origin === null || self::isSameSource($heldEntry['origin'], $origin())) ? $heldEntry['image'] : null;
        $diagnostics = new ArtworkFetchDiagnostics(quiet: true);
        $resolved = $resolve($diagnostics, $held?->validator);
        $ahead?->add($diagnostics);
        if ($resolved === null) {
            if ($held === null || $diagnostics->errors === []) {
                // A source that did not answer may hold the image, so that miss is asked about
                // again as a held image's would be, an hour later.
                $this->artworkCacheStore->storeMiss($cacheKey, $origin === null ? '' : $origin(), $diagnostics->errors === [] ? null : SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS);

                return null;
            }
            $this->artworkCacheStore->storeImage($cacheKey, $held, $origin === null ? '' : $origin(), SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS);

            return $held;
        }
        $image = $resolved->image->unchanged ? $held : ($isPoster ? OversizedPoster::shrink($resolved->image) : $resolved->image);
        if ($image === null) {
            return null;
        }
        $this->artworkCacheStore->storeImage($cacheKey, $image, $origin === null ? '' : $origin(), neverOpened: $ahead !== null && $held === null);

        return $image;
    }

    /** Whether two origins name the same item of the same sources, whatever its date. */
    private static function isSameSource(string $one, string $other): bool
    {
        return explode('.', $one)[0] === explode('.', $other)[0];
    }

    /** The key of an album's cover from its own folder. */
    private static function folderKey(int $mediaTitleId): string
    {
        return self::FOLDER_PREFIX . $mediaTitleId . '_poster';
    }

    /** The key whose mark makes a title's images asked about at their next look. */
    private static function dueKey(int $mediaTitleId): string
    {
        return 'v' . self::SOURCE_POLICY_VERSION . '_' . $mediaTitleId;
    }

    /**
     * The SOURCE_POLICY_VERSION prefix invalidates every entry at once when the precedence
     * rules change. Bumping the constant orphans the old files rather than serving art
     * chosen under the previous policy.
     */
    private static function cacheKey(int $mediaTitleId, ArtworkKind $kind): string
    {
        return 'v' . self::SOURCE_POLICY_VERSION . '_' . $mediaTitleId . '_' . $kind->value;
    }
}
