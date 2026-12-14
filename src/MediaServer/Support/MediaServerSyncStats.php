<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Identity\ChangedRows;

/**
 * Mutable counters for one media-server sync run, per connection, shared by the Plex,
 * Jellyfin and Emby syncs, which walk libraries into the same `mediaserver_*` satellites
 * and count the same things. It mirrors the {@see \App\MediaManager\MediaManagerSyncStats}
 * shape, so task runners report a consistent summary line.
 *
 * "Section" in the counter names is Plex's word for a library, and the counters are
 * library-grained on every service.
 */
final class MediaServerSyncStats
{
    private int $titles = 0;
    private int $groups = 0;
    private int $members = 0;
    private int $files = 0;
    private int $unmatchedFiles = 0;
    private int $filesOutsidePaths = 0;
    private int $swept = 0;
    private int $peopleLinks = 0;
    private int $pagesFailed = 0;
    private int $listingsMoved = 0;
    private int $sectionsSkipped = 0;
    private int $sectionsFresh = 0;
    private int $sectionsOutOfScope = 0;
    private int $titlesEnriched = 0;
    private int $entriesEnriched = 0;
    private int $filesEnriched = 0;
    private int $entriesUnplaced = 0;

    /** Why the run read nothing from the connection, '' when it read. See {@see pause()}. */
    private string $paused = '';

    /** The outage the run was left out for, or null when it asked the server. */
    private ?ConnectionOutage $outage = null;

    /** The kind of the first request to the server that failed, or null. */
    private ?ConnectionFailure $failure = null;

    /** Whether the pass stopped before it read everything, because its caller said to. */
    private bool $stoppedEarly = false;

    /**
     * Canonical media_title_ids this run wrote a satellite row against, as a set keyed by
     * id, so repeated hits stay constant-time and de-duplicated.
     *
     * This is the run's merge scope. A post-walk merge that re-materializes every title the
     * connection has ever decorated covers every `mediaserver_titles` row for it, about 47k
     * movie and show titles on the production server, so a plain scan that walks one section
     * and changes three titles pays for all of them. A title is recorded here wherever a
     * mediaserver_titles, mediaserver_entries or mediaserver_files row is written for it, so
     * the scope is what changed.
     *
     * @var array<int, true>
     */
    private array $touchedTitleIds = [];

    /**
     * The titles whose tags this run read: a title row written with its labels, or a title whose
     * full metadata answered. A Plex section listing carries no labels, so a title it wrote has
     * its tags read only once its metadata batch answers, and a batch that failed leaves its
     * titles out. The tag sync records a read of these titles alone, because the satellite of any
     * other title still holds what an earlier read said.
     *
     * @var array<int, true>
     */
    private array $tagsReadTitleIds = [];

    /**
     * Titles a fetch by id found gone from the server, because the item the stored remote id
     * named no longer exists there, each with the remote ids the server answered it does not
     * hold.
     *
     * @var array<int, array<string, true>>
     */
    private array $goneTitleIds = [];

    /**
     * Albums holding a song the server numbers differently from the track it sits on, which
     * the tag step decides again after the walk.
     *
     * @var array<int, true>
     */
    private array $renumberedAlbumIds = [];

    /**
     * How many of the failed pages {@see placeFailedPages()} placed in a library, and the
     * folders of those libraries on this machine, so a scan can keep open only the libraries
     * whose read failed. A failed page no call placed, such as a server that refused its list of
     * libraries, belongs to no one library, so it keeps every library of the connection open.
     */
    private int $placedFailures = 0;

    /** @var array<string, true> */
    private array $failedFolders = [];

    /**
     * The folders on this machine of the server libraries this run read, which a scan's settle
     * compares with each library's paths, so a server's first fill of a library closes only when
     * the run read a server library that lies over that library's folders. See
     * {@see noteReadFolders()}.
     *
     * @var array<string, true>
     */
    private array $readFolders = [];

    /**
     * The folders on this machine of the server libraries whose walk in this run answered every
     * change up to its start with no failed page, which Get Recent Changes from Managers and
     * Servers keeps for the rest of its run, so a later part of the same changes does not walk the
     * same library again. See {@see noteWalkedFolders()}.
     *
     * @var array<string, true>
     */
    private array $walkedFolders = [];

    /**
     * The change keys of the items this pass read, kept only when {@see keepReadKeys()} asked for
     * them, which Get Recent Changes from Managers and Servers does. See {@see MediaServerReadKeys}.
     */
    private ?MediaServerReadKeys $readKeys = null;

    /** The rows of any level this run changed, which a scan announces to the Media Table. */
    private readonly ChangedRows $changedRows;

    public function __construct()
    {
        $this->changedRows = new ChangedRows();
    }

    /** The rows of any level this run changed. */
    public function changedRows(): ChangedRows
    {
        return $this->changedRows;
    }

    public function incrementTitles(): void
    {
        $this->titles++;
    }

    public function incrementGroups(): void
    {
        $this->groups++;
    }

    public function incrementMembers(): void
    {
        $this->members++;
    }

    public function incrementFiles(): void
    {
        $this->files++;
    }

    public function incrementUnmatchedFiles(): void
    {
        $this->unmatchedFiles++;
    }

    /**
     * Counts a remote file under a library path that does not name this connection. It is
     * not unmatched, so it never feeds the no-match verdict.
     */
    public function incrementFilesOutsidePaths(): void
    {
        $this->filesOutsidePaths++;
    }

    public function setSwept(int $swept): void
    {
        $this->swept = $swept;
    }

    public function addPeopleLinks(int $count): void
    {
        $this->peopleLinks += $count;
    }

    public function getPeopleLinks(): int
    {
        return $this->peopleLinks;
    }

    /**
     * Ends the run before it reads anything, for the reason given. The run counts as one that
     * could not read everything, so nothing sweeps, no watermark moves, and owed reads stay owed.
     */
    public function pause(string $why): void
    {
        $this->paused = $why;
        $this->pagesFailed++;
    }

    /** Why the run read nothing, or '' when it read. */
    public function pausedBecause(): string
    {
        return $this->paused;
    }

    /**
     * Ends the run before it asks anything, because the connection monitor holds the server
     * unavailable, so a request could not succeed. The run counts as one that could not read
     * everything, as {@see pause()} does.
     */
    public function leaveOut(ConnectionOutage $outage): void
    {
        $this->outage = $outage;
        $this->pagesFailed++;
    }

    /** The outage the run was left out for, or null when it asked the server. */
    public function outage(): ?ConnectionOutage
    {
        return $this->outage;
    }

    /** Keeps the kind of the first request to the server that failed, which a task's message names. */
    public function recordFailure(ConnectionFailure $failure): void
    {
        $this->failure ??= $failure;
    }

    /** The kind of the first request to the server that failed, or null when none did or none said why. */
    public function failure(): ?ConnectionFailure
    {
        return $this->failure;
    }

    /**
     * Adds the server to `$notRead` when the run did not read it: left out for an outage, or a
     * request that did not answer. A run that failed only some of its pages read the server,
     * so it is not added.
     */
    public function noteNotRead(Connection $connection, ConnectionsNotRead $notRead): void
    {
        if ($this->outage !== null) {
            $notRead->leftOut($connection, $this->outage);
        } elseif ($this->failure !== null && $this->pagesFailed > 0) {
            $notRead->failed($connection, $this->failure);
        }
    }

    /**
     * Ends the pass before it read everything, because the caller's check said to stop. What it
     * read stays written, and nothing it did not read is swept, because only a library it read
     * to the end is swept, and no failed page is counted, because nothing failed.
     */
    public function stopEarly(): void
    {
        $this->stoppedEarly = true;
    }

    /** Whether the pass stopped before it read everything, because its caller said to. */
    public function stoppedEarly(): bool
    {
        return $this->stoppedEarly;
    }

    public function incrementPagesFailed(): void
    {
        $this->pagesFailed++;
    }

    /**
     * Counts a request that failed, as {@see incrementPagesFailed()} does, and keeps its kind
     * when it is the first one, so a task can say why the server did not answer.
     *
     * @param Result<mixed> $failed
     */
    public function failedRead(Result $failed): void
    {
        $this->pagesFailed++;
        $kind = ConnectionFailure::of($failed);
        if ($kind !== null) {
            $this->failure ??= $kind;
        }
    }

    public function getPagesFailed(): int
    {
        return $this->pagesFailed;
    }

    /**
     * Places the last `$count` failed pages in the library whose folders on this machine are
     * `$folders`, which a walk calls once it has read a library. A call with no folders places
     * nothing, so those pages keep every library of the connection open.
     *
     * @param list<string> $folders
     */
    public function placeFailedPages(int $count, array $folders): void
    {
        if ($count < 1 || $folders === []) {
            return;
        }
        $this->placedFailures += $count;
        foreach ($folders as $folder) {
            $this->failedFolders[$folder] = true;
        }
    }

    /**
     * The folders on this machine of the libraries whose read failed a page, or null when a failed
     * page lies in no library a walk placed it in, which keeps every library of the connection
     * open. A run that failed no page gives an empty list.
     *
     * @return list<string>|null
     */
    public function failedFolders(): ?array
    {
        if ($this->pagesFailed > $this->placedFailures) {
            return null;
        }

        return array_map(strval(...), array_keys($this->failedFolders));
    }

    /**
     * The folder {@see noteReadFolders()} notes for a server library at the root of a filesystem,
     * which lies over every folder.
     */
    public const string EVERY_FOLDER = '*';

    /**
     * Notes the folders on this machine of a server library this run read: one it walked, found
     * fresh by its stamp, or searched for a title by name, or the folder of a title it read by its
     * ID. A run that reads none, because the server lists no library over Tabularr's folders,
     * notes none.
     *
     * @param list<string> $folders
     */
    public function noteReadFolders(array $folders): void
    {
        foreach ($folders as $folder) {
            if ($folder !== '') {
                $this->readFolders[$folder] = true;
            }
        }
    }

    /**
     * The folders {@see noteReadFolders()} noted.
     *
     * @return list<string>
     */
    public function readFolders(): array
    {
        return array_map(strval(...), array_keys($this->readFolders));
    }

    /**
     * Notes the folders on this machine of a server library whose walk read every page and
     * answered every change of the library up to its start, either a whole walk, which saw every
     * item the library held when its first page answered, or a narrowed walk that read every item
     * saved since the last walk that covered the library, see
     * {@see \App\MediaServer\Sync\MediaServerLibraryWalk}.
     *
     * @param list<string> $folders
     */
    public function noteWalkedFolders(array $folders): void
    {
        foreach ($folders as $folder) {
            if ($folder !== '') {
                $this->walkedFolders[$folder] = true;
            }
        }
    }

    /**
     * Keeps from now on the change key of each item a walk reads, which a pass that serves Get
     * Recent Changes from Managers and Servers asks for, and no other pass pays for.
     */
    public function keepReadKeys(): void
    {
        $this->readKeys ??= new MediaServerReadKeys();
    }

    /** Whether {@see keepReadKeys()} asked for the change keys, so a walk asks for each item's etag. */
    public function keepsReadKeys(): bool
    {
        return $this->readKeys !== null;
    }

    /** Keeps the change key of an item the pass read, when {@see keepReadKeys()} asked for them. */
    public function noteReadKey(string $key): void
    {
        $this->readKeys?->note($key);
    }

    /** The change keys {@see noteReadKey()} kept, none when nothing asked for them. */
    public function readKeys(): MediaServerReadKeys
    {
        return $this->readKeys ?? new MediaServerReadKeys();
    }

    /**
     * The folders {@see noteWalkedFolders()} noted.
     *
     * @return list<string>
     */
    public function walkedFolders(): array
    {
        return array_map(strval(...), array_keys($this->walkedFolders));
    }

    /**
     * Counts a listing that moved while a walk paged through it, which is not a failed page,
     * because the walk that saw it reads the listing once more and counts a second move as a
     * failed page itself. See {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::eachPage()}.
     */
    public function incrementListingsMoved(): void
    {
        $this->listingsMoved++;
    }

    public function getListingsMoved(): int
    {
        return $this->listingsMoved;
    }

    public function incrementSectionsSkipped(): void
    {
        $this->sectionsSkipped++;
    }

    public function getSectionsSkipped(): int
    {
        return $this->sectionsSkipped;
    }

    /** Sections the plain-scan freshness gate skipped on an unchanged watermark. */
    public function incrementSectionsFresh(): void
    {
        $this->sectionsFresh++;
    }

    public function getSectionsFresh(): int
    {
        return $this->sectionsFresh;
    }

    /**
     * Libraries the app tracks that this pass did not cover. They overlap an app
     * library_path, so the overlap gate admits them, and they fall outside the scanned
     * scope.
     *
     * They are counted because the alternative is a `continue` that increments nothing and
     * logs nothing. A run that skipped every one of its libraries that way reports
     * `libraries_walked=0 libraries_fresh=0 libraries_skipped=0`, which gives the reader no
     * way to tell correctly out of scope from broken. That is what a Jellyfin run looks like
     * while it is right, because it carries no TV library and a TV-path scan has nothing for
     * it to do.
     */
    public function incrementSectionsOutOfScope(): void
    {
        $this->sectionsOutOfScope++;
    }

    public function getSectionsOutOfScope(): int
    {
        return $this->sectionsOutOfScope;
    }

    /**
     * Folds another pass's counters into this one. The SPLIT dispatch runs a targeted pass
     * and a narrowed walk against the same connection and reports one summary; see
     * {@see \App\MediaServer\Support\MediaServerScopeDispatch}.
     *
     * `swept` is summed rather than replaced, because the two passes sweep disjoint domains,
     * one by title id and the other by library, so their deletions add up rather than
     * superseding each other.
     */
    public function absorb(self $other): void
    {
        $this->titles += $other->titles;
        $this->groups += $other->groups;
        $this->members += $other->members;
        $this->files += $other->files;
        $this->unmatchedFiles += $other->unmatchedFiles;
        $this->filesOutsidePaths += $other->filesOutsidePaths;
        $this->swept += $other->swept;
        $this->peopleLinks += $other->peopleLinks;
        $this->pagesFailed += $other->pagesFailed;
        $this->placedFailures += $other->placedFailures;
        $this->failedFolders += $other->failedFolders;
        $this->readFolders += $other->readFolders;
        $this->walkedFolders += $other->walkedFolders;
        if ($other->readKeys !== null) {
            $this->readKeys ??= new MediaServerReadKeys();
            $this->readKeys->absorb($other->readKeys);
        }
        $this->listingsMoved += $other->listingsMoved;
        $this->sectionsSkipped += $other->sectionsSkipped;
        $this->sectionsFresh += $other->sectionsFresh;
        $this->sectionsOutOfScope += $other->sectionsOutOfScope;
        $this->titlesEnriched += $other->titlesEnriched;
        $this->entriesEnriched += $other->entriesEnriched;
        $this->filesEnriched += $other->filesEnriched;
        $this->entriesUnplaced += $other->entriesUnplaced;
        if ($other->paused !== '') {
            $this->paused = $other->paused;
        }
        $this->outage ??= $other->outage;
        $this->failure ??= $other->failure;
        $this->stoppedEarly = $this->stoppedEarly || $other->stoppedEarly;
        foreach ($other->touchedTitleIds as $id => $_) {
            $this->touchedTitleIds[$id] = true;
        }
        foreach ($other->tagsReadTitleIds as $id => $_) {
            $this->tagsReadTitleIds[$id] = true;
        }
        foreach ($other->goneTitleIds as $id => $remoteIds) {
            $this->goneTitleIds[$id] = ($this->goneTitleIds[$id] ?? []) + $remoteIds;
        }
        foreach ($other->renumberedAlbumIds as $id => $_) {
            $this->renumberedAlbumIds[$id] = true;
        }
        $this->changedRows->absorb($other->changedRows);
    }

    /** Counts an episode or track whose numbers name no entry the file's item holds, so no row was written. */
    public function incrementEntriesUnplaced(): void
    {
        $this->entriesUnplaced++;
    }

    public function getEntriesUnplaced(): int
    {
        return $this->entriesUnplaced;
    }

    /** Records an album holding a song the server numbers differently from its stored track. */
    public function recordRenumberedAlbum(int $mediaTitleId): void
    {
        if ($mediaTitleId > 0) {
            $this->renumberedAlbumIds[$mediaTitleId] = true;
        }
    }

    /** @return list<int> */
    public function getRenumberedAlbumIds(): array
    {
        return array_keys($this->renumberedAlbumIds);
    }

    public function getTitles(): int
    {
        return $this->titles;
    }

    public function getGroups(): int
    {
        return $this->groups;
    }

    public function getMembers(): int
    {
        return $this->members;
    }

    public function getFiles(): int
    {
        return $this->files;
    }

    public function getUnmatchedFiles(): int
    {
        return $this->unmatchedFiles;
    }

    public function getFilesOutsidePaths(): int
    {
        return $this->filesOutsidePaths;
    }

    public function getSwept(): int
    {
        return $this->swept;
    }

    // Full-metadata enrichment counters, separate from the titles, members and files
    // counters, which count the walk's own upserts, so a run's summary line shows whether
    // the pass that fills the listing-invisible columns reached anything. Those columns are
    // the ratings, the labels and collections, the markers and the part flags.

    /** A mediaserver_titles row given its ratings and its Label and Collection arrays. */
    public function incrementTitlesEnriched(): void
    {
        $this->titlesEnriched++;
    }

    public function getTitlesEnriched(): int
    {
        return $this->titlesEnriched;
    }

    /** A mediaserver_entries row given its intro and credits marker flags. */
    public function incrementEntriesEnriched(): void
    {
        $this->entriesEnriched++;
    }

    public function getEntriesEnriched(): int
    {
        return $this->entriesEnriched;
    }

    /** A mediaserver_files row given its file_exists and file_accessible disk-check flags. */
    public function incrementFilesEnriched(): void
    {
        $this->filesEnriched++;
    }

    public function getFilesEnriched(): int
    {
        return $this->filesEnriched;
    }

    /**
     * Records a canonical title this run decorated. Non-positive ids are ignored so
     * call sites can pass an unresolved id without guarding.
     */
    public function recordTouchedTitle(int $mediaTitleId): void
    {
        if ($mediaTitleId > 0) {
            $this->touchedTitleIds[$mediaTitleId] = true;
        }
    }

    /**
     * The run's merge scope: every canonical title it wrote a satellite row against.
     *
     * @return list<int>
     */
    public function getTouchedTitleIds(): array
    {
        return array_keys($this->touchedTitleIds);
    }

    /** Records a title whose tags this run read. Non-positive ids are ignored. */
    public function recordTagsRead(int $mediaTitleId): void
    {
        if ($mediaTitleId > 0) {
            $this->tagsReadTitleIds[$mediaTitleId] = true;
        }
    }

    /**
     * The titles whose tags this run read, which the tag sync records as a read of them.
     *
     * @return list<int>
     */
    public function getTagsReadTitleIds(): array
    {
        return array_keys($this->tagsReadTitleIds);
    }

    /**
     * Records a title whose stored remote id `$remoteId` named an item the server no longer
     * holds. A server that rescans a renamed or replaced file can give it a new id, and only a
     * pass that does not fetch by the old id finds the new one. An adapter records it only when
     * the server answered that it does not hold the id, never for a request that failed, so the
     * title's row of that id can be removed.
     */
    public function recordGoneTitle(int $mediaTitleId, string $remoteId): void
    {
        if ($mediaTitleId > 0) {
            $this->goneTitleIds[$mediaTitleId] ??= [];
            if ($remoteId !== '') {
                $this->goneTitleIds[$mediaTitleId][$remoteId] = true;
            }
        }
    }

    /** @return list<int> */
    public function getGoneTitleIds(): array
    {
        return array_keys($this->goneTitleIds);
    }

    /**
     * The remote ids each gone title's server answered it does not hold, keyed by title id.
     *
     * @return array<int, list<string>>
     */
    public function getGoneRemoteIds(): array
    {
        return array_map(static fn(array $remoteIds): array => array_map(strval(...), array_keys($remoteIds)), $this->goneTitleIds);
    }

    /**
     * Every count and set of this run as plain values, which a wave 2 lane writes into its summary
     * so the scan's own process reads the pass as if it had run it, see {@see fromSummary()}.
     *
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        $gone = [];
        foreach ($this->goneTitleIds as $titleId => $remoteIds) {
            $gone[] = [$titleId, array_map(strval(...), array_keys($remoteIds))];
        }

        return [
            'counts' => [
                'titles' => $this->titles,
                'groups' => $this->groups,
                'members' => $this->members,
                'files' => $this->files,
                'unmatchedFiles' => $this->unmatchedFiles,
                'filesOutsidePaths' => $this->filesOutsidePaths,
                'swept' => $this->swept,
                'peopleLinks' => $this->peopleLinks,
                'pagesFailed' => $this->pagesFailed,
                'listingsMoved' => $this->listingsMoved,
                'sectionsSkipped' => $this->sectionsSkipped,
                'sectionsFresh' => $this->sectionsFresh,
                'sectionsOutOfScope' => $this->sectionsOutOfScope,
                'titlesEnriched' => $this->titlesEnriched,
                'entriesEnriched' => $this->entriesEnriched,
                'filesEnriched' => $this->filesEnriched,
                'entriesUnplaced' => $this->entriesUnplaced,
                'placedFailures' => $this->placedFailures,
            ],
            'paused' => $this->paused,
            'stoppedEarly' => $this->stoppedEarly,
            'touchedTitleIds' => array_keys($this->touchedTitleIds),
            'tagsReadTitleIds' => array_keys($this->tagsReadTitleIds),
            'goneTitleIds' => $gone,
            'renumberedAlbumIds' => array_keys($this->renumberedAlbumIds),
            'failedFolders' => array_map(strval(...), array_keys($this->failedFolders)),
            'readFolders' => array_map(strval(...), array_keys($this->readFolders)),
            'changedRows' => $this->changedRows->toArray(),
        ];
    }

    /**
     * The run {@see toSummary()} wrote. A value of the wrong type reads as nothing counted, as a
     * lane summary's malformed value does.
     */
    public static function fromSummary(mixed $summary): self
    {
        $stats = new self();
        if (!is_array($summary)) {
            return $stats;
        }
        $counts = is_array($summary['counts'] ?? null) ? $summary['counts'] : [];
        $stats->titles = Cast::toInt($counts['titles'] ?? 0);
        $stats->groups = Cast::toInt($counts['groups'] ?? 0);
        $stats->members = Cast::toInt($counts['members'] ?? 0);
        $stats->files = Cast::toInt($counts['files'] ?? 0);
        $stats->unmatchedFiles = Cast::toInt($counts['unmatchedFiles'] ?? 0);
        $stats->filesOutsidePaths = Cast::toInt($counts['filesOutsidePaths'] ?? 0);
        $stats->swept = Cast::toInt($counts['swept'] ?? 0);
        $stats->peopleLinks = Cast::toInt($counts['peopleLinks'] ?? 0);
        $stats->pagesFailed = Cast::toInt($counts['pagesFailed'] ?? 0);
        $stats->listingsMoved = Cast::toInt($counts['listingsMoved'] ?? 0);
        $stats->sectionsSkipped = Cast::toInt($counts['sectionsSkipped'] ?? 0);
        $stats->sectionsFresh = Cast::toInt($counts['sectionsFresh'] ?? 0);
        $stats->sectionsOutOfScope = Cast::toInt($counts['sectionsOutOfScope'] ?? 0);
        $stats->titlesEnriched = Cast::toInt($counts['titlesEnriched'] ?? 0);
        $stats->entriesEnriched = Cast::toInt($counts['entriesEnriched'] ?? 0);
        $stats->filesEnriched = Cast::toInt($counts['filesEnriched'] ?? 0);
        $stats->entriesUnplaced = Cast::toInt($counts['entriesUnplaced'] ?? 0);
        $stats->placedFailures = Cast::toInt($counts['placedFailures'] ?? 0);
        $stats->paused = Cast::toString($summary['paused'] ?? '');
        $stats->stoppedEarly = ($summary['stoppedEarly'] ?? false) === true;
        $stats->touchedTitleIds = array_fill_keys(Cast::toPositiveIntList($summary['touchedTitleIds'] ?? null), true);
        $stats->tagsReadTitleIds = array_fill_keys(Cast::toPositiveIntList($summary['tagsReadTitleIds'] ?? null), true);
        foreach (is_array($summary['goneTitleIds'] ?? null) ? $summary['goneTitleIds'] : [] as $gone) {
            $titleId = is_array($gone) ? Cast::toInt($gone[0] ?? 0) : 0;
            if (is_array($gone) && $titleId > 0) {
                $stats->goneTitleIds[$titleId] = array_fill_keys(Cast::toNonEmptyStringList($gone[1] ?? null), true);
            }
        }
        $stats->renumberedAlbumIds = array_fill_keys(Cast::toPositiveIntList($summary['renumberedAlbumIds'] ?? null), true);
        $stats->failedFolders = array_fill_keys(Cast::toNonEmptyStringList($summary['failedFolders'] ?? null), true);
        $stats->readFolders = array_fill_keys(Cast::toNonEmptyStringList($summary['readFolders'] ?? null), true);
        $stats->changedRows->absorb(ChangedRows::fromArray($summary['changedRows'] ?? null));

        return $stats;
    }
}
