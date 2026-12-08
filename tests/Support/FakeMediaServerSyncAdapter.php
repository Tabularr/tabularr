<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Sync\MediaServerLibrary;
use App\MediaServer\Sync\MediaServerLibraryWalk;
use App\MediaServer\Sync\MediaServerSyncAdapter;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerSyncRun;
use App\MediaServer\Sync\MediaServerWalkCover;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use Closure;
use stdClass;

/**
 * A media-server sync adapter with no server behind it, for pipeline tests. It reports the
 * libraries it was given, walks each by recording its id, and answers each walk with the
 * outcome the test set, optionally failing a page first.
 *
 * A targeted fetch reports every remote item as fetched from its stored library, unless
 * `$fetchItem` answers false for it, which records a failed request instead.
 *
 * @implements MediaServerSyncAdapter<stdClass, stdClass>
 * @phpstan-import-type MediaServerRemoteItem from MediaServerTargetRepository
 */
final class FakeMediaServerSyncAdapter implements MediaServerSyncAdapter
{
    /** @var list<string> library ids walked, in order */
    public array $walked = [];

    /** @var list<string> the calls made, in order */
    public array $calls = [];

    /** @var list<MediaServerWalkCover|null> the cover of the run each library walk was handed, in order */
    public array $walkCovers = [];

    /** @var list<string> the remote ids a targeted fetch was asked for, in order */
    public array $targetedRemoteIds = [];

    /** @var list<MediaServerSyncRequest> the requests options were built from, in order */
    public array $requests = [];

    /** @var list<object> the options each walk opened with, in order */
    public array $walkOptions = [];

    /** @var array<int, non-empty-list<array{remote_id: string, library_type: string|null, remote_library_id: string|null}>> */
    public array $located = [];

    /** @var list<int> */
    public array $locatedTitleIds = [];

    /** @var array<int, string> the name each searched title was handed over with, by title id */
    public array $locatedTitleNames = [];

    /** @var array<int, int|null> the TMDB id each searched title was handed over with, by title id */
    public array $locatedTmdbIds = [];

    public bool $locateFails = false;

    public function locateTitles(MediaServerSyncRun $run, array $titles): array
    {
        $this->calls[] = 'locateTitles';
        $this->locatedTitleIds = [...$this->locatedTitleIds, ...array_keys($titles)];
        foreach ($titles as $id => $title) {
            $this->locatedTitleNames[$id] = $title['title'];
            $this->locatedTmdbIds[$id] = $title['tmdb_id'] ?? null;
        }
        if ($this->locateFails) {
            $run->stats->incrementPagesFailed();
            return [];
        }
        return array_intersect_key($this->located, $titles);
    }

    /**
     * @param list<MediaServerLibrary> $libraries
     * @param list<string> $narrowedIds libraries whose walk reports itself narrowed
     * @param bool $failAPage whether every walk records one failed page
     * @param bool $targetedWrites whether a targeted fetch writes a title row per title
     * @param (Closure(MediaServerSyncRun, int, MediaServerRemoteItem): bool)|null $fetchItem
     *        called per remote item of a targeted fetch, answering whether it succeeded
     * @param int $matchedFiles files each walk counts as matched
     * @param int $unmatchedFiles files each walk counts as unmatched
     * @param list<string> $types the types the adapter claims to speak
     * @param bool $failListing whether the library listing fails
     * @param list<string> $throughStartIds libraries whose walk reports itself narrowed but
     *        answering every change of the library up to its start
     */
    public function __construct(
        private readonly array    $libraries,
        private readonly array    $narrowedIds = [],
        private readonly bool     $failAPage = false,
        private readonly bool     $targetedWrites = true,
        private readonly ?Closure $fetchItem = null,
        private readonly int      $matchedFiles = 0,
        private readonly int      $unmatchedFiles = 0,
        private readonly array    $types = ['plex'],
        private readonly bool     $failListing = false,
        private readonly array    $throughStartIds = [],
    ) {}

    public function types(): array
    {
        return $this->types;
    }

    /** Records the request and answers with an empty options object. */
    public function optionsFor(MediaServerSyncRequest $request): stdClass
    {
        $this->requests[] = $request;

        return new stdClass();
    }

    /** @var int how many times the pipeline asked the server for its id */
    public int $confirms = 0;

    /** @var (Closure(MediaServerSyncRun): void)|null what the server's answer to its id does, such as record another server */
    public ?Closure $onConfirm = null;

    public function confirmServer(MediaServerSyncRun $run): void
    {
        $this->confirms++;
        if ($this->onConfirm !== null) {
            ($this->onConfirm)($run);
        }
    }

    public function openWalk(MediaServerSyncRun $run, object $options): stdClass
    {
        $this->calls[] = 'openWalk';
        $this->walkOptions[] = $options;

        return new stdClass();
    }

    /** @return Result<list<MediaServerLibrary>> */
    public function listLibraries(MediaServerSyncRun $run): Result
    {
        $this->calls[] = 'listLibraries';

        return $this->failListing ? Result::dependencyFailure('The server did not answer.') : Result::successWithArray($this->libraries);
    }

    public function reportedState(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, bool $respectWatermark): ?MediaServerLibraryState
    {
        return $library->listingState;
    }

    public function libraryState(MediaServerSyncRun $run, MediaServerLibrary $library): ?MediaServerLibraryState
    {
        $this->calls[] = 'libraryState';

        return $library->listingState;
    }

    public function libraryScannedThrough(MediaServerLibraryState $state): ?int
    {
        return $state->remoteScannedAt;
    }

    public function libraryScanStamp(MediaServerSyncRun $run, MediaServerLibraryState $state): string
    {
        return $state->remoteScannedAt === null ? '' : (string) $state->remoteScannedAt;
    }

    public function walkLibrary(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, ?MediaServerLibraryState $stored, ?MediaServerLibraryState $reported): MediaServerLibraryWalk
    {
        $this->walked[] = $library->id;
        $this->walkCovers[] = $run->walkCover;
        if ($this->failAPage) {
            $run->stats->incrementPagesFailed();
        }
        for ($i = 0; $i < $this->matchedFiles; $i++) {
            $run->stats->incrementFiles();
        }
        for ($i = 0; $i < $this->unmatchedFiles; $i++) {
            $run->stats->incrementUnmatchedFiles();
        }

        if (in_array($library->id, $this->throughStartIds, true)) {
            return MediaServerLibraryWalk::narrowedThroughItsStart();
        }

        return in_array($library->id, $this->narrowedIds, true)
            ? MediaServerLibraryWalk::narrowed()
            : MediaServerLibraryWalk::complete($reported);
    }

    public function finishWalks(object $session, MediaServerSyncRun $run): void
    {
        $this->calls[] = 'finishWalks';
    }

    public function syncTargetedTitles(MediaServerSyncRun $run, array $resolved, object $options): array
    {
        $this->calls[] = 'syncTargetedTitles';
        $fetched = [];
        foreach ($resolved as $titleId => $title) {
            if ($this->targetedWrites) {
                $run->stats->incrementTitles();
                $run->stats->recordTouchedTitle($titleId);
            }
            foreach ($title['remote_items'] as $item) {
                $this->targetedRemoteIds[] = $item['remote_id'];
                if ($this->fetchItem !== null && !($this->fetchItem)($run, $titleId, $item)) {
                    $run->stats->incrementPagesFailed();
                    continue;
                }
                $fetched[] = ['media_title_id' => $titleId, 'remote_library_id' => $item['remote_library_id']];
            }
        }

        return $fetched;
    }
}
