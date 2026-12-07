<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Models\GeneralSearchResult;
use App\Web\Query\CloseSearchMatch;
use App\Web\Query\GeneralSearchFamily;
use App\Web\Query\GeneralSearchFileBranch;
use App\Web\Query\GeneralSearchMusicBrainz;
use App\Web\Query\SearchDeadline;
use App\Web\Query\SearchQueryParser;
use Closure;

/**
 * Executes indexed cross-entity searches for the app-wide search dropdown.
 */
class GeneralSearchRepository
{
    private readonly SqliteStatementRunner $statementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly GeneralSearchFileScan $fileScan,
        private readonly GeneralSearchFamilies $families,
        private readonly GeneralSearchCloseMatches $closeMatches,
    ) {
        $this->statementRunner = $runnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /** The order the families are read in, the cheapest after the titles. The list shows them in their own. */
    private const array READ_ORDER = ['title', 'artist', 'person', 'file', 'entry'];

    /**
     * The first part of the list, each kind's best rows in turn.
     *
     * A family's next rows are read only while the page has room for them. The titles are read
     * whole, and what else a row can do without stops at the deadline, so a cold database on a
     * slow disk answers in about a second with the titles in place.
     *
     * @param list<string> $types
     * @return Result<array{items: list<GeneralSearchResult>, has_more: bool, stopped: bool, close_search: bool}>
     */
    public function search(string $term, array $types, int $limit): Result
    {
        if (trim($term) === '' || $types === []) {
            return Result::successWithArray(
                ['items' => [], 'has_more' => false, 'stopped' => false, 'close_search' => false],
                'Empty search scope.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $startedAt = $this->monotonicClock->now();
        $deadline = SearchDeadline::in($this->monotonicClock, SettingsRegistry::GENERAL_SEARCH_LIST_SECONDS);
        $families = $this->families->of($term, $types, $this->workFolderRoots(), $deadline);
        $page = $this->page($families, $limit, $deadline);
        if ($page->isFailure()) {
            return Result::databaseFailure($page->getMessage());
        }
        $rows = $page->getValue()['rows'];
        $hasMore = $page->getValue()['has_more'];
        $closeSearch = !$hasMore && GeneralSearchCloseMatches::applies($term) && !$this->hasCompleteTitleMatch($term, $rows);
        $rows = $this->attachLibraryPresence($rows, $deadline);
        $rows = $this->attachArtworkAvailability($rows, $deadline);

        $this->logger->debug(sprintf(
            'Indexed search completed in %.2fms (term_len=%s types=%s rows=%s has_more=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            CountFormatter::format(strlen($term)),
            CountFormatter::format(count($types)),
            CountFormatter::format(count($rows)),
            $hasMore ? 'true' : 'false',
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(
            [
                'items' => self::results($rows),
                'has_more' => $hasMore,
                'stopped' => !$hasMore && ($deadline->wasCut() || array_any($families, static fn(GeneralSearchFamily $family): bool => $family->stopped())),
                'close_search' => $closeSearch,
            ],
            'Search results loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The close matches of a misspelled query, a part of the list that is asked for on its own.
     *
     * @param list<string> $types
     * @param list<string> $shown the `type:id` keys of the rows the list shows
     * @return Result<array{items: list<GeneralSearchResult>}>
     */
    public function searchClose(string $term, array $types, int $limit, array $shown): Result
    {
        $deadline = SearchDeadline::in($this->monotonicClock, SettingsRegistry::GENERAL_SEARCH_CLOSE_SECONDS);
        $found = $this->closeMatches->find($term, $types, $limit, $this->workFolderRoots(), array_fill_keys($shown, true), $deadline);
        if ($found->isFailure()) {
            return Result::databaseFailure($found->getMessage());
        }
        $rows = $this->attachLibraryPresence($found->getValue(), $deadline);
        $rows = $this->attachArtworkAvailability($rows, $deadline);

        return Result::successWithArray(['items' => self::results($rows)], 'Close matches loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The best rows of every family in turn, the first of each, then the second of each, and
     * whether there are more.
     *
     * Every family is first asked for its share. What some lack the others are asked for, until
     * the page is full or nothing is left. A page that takes past the deadline is a short one.
     *
     * @param array<string, GeneralSearchFamily> $families
     * @return Result<array{rows: list<array<string, mixed>>, has_more: bool}>
     */
    private function page(array $families, int $limit, SearchDeadline $deadline): Result
    {
        $read = array_fill_keys(array_keys($families), []);
        $open = array_values(array_filter(self::READ_ORDER, static fn(string $name): bool => isset($families[$name])));
        $want = $limit + 1;
        $short = false;
        while ($open !== []) {
            $count = array_sum(array_map(count(...), $read));
            if ($count > 0 && !$short && $deadline->passed()) {
                $short = true;
                $want = min($want, max($count, SettingsRegistry::GENERAL_SEARCH_SLOW_PAGE_ROWS));
            }
            if ($count >= $want) {
                break;
            }
            // A share is at most a short page, so the deadline is looked at before a longer one.
            $share = min(intdiv($want - $count + count($open) - 1, count($open)), SettingsRegistry::GENERAL_SEARCH_SLOW_PAGE_ROWS + 1);
            foreach ($open as $name) {
                $taken = $families[$name]->take($share, $deadline);
                if ($taken->isFailure()) {
                    return Result::databaseFailure($taken->getMessage());
                }
                $read[$name] = [...$read[$name], ...$taken->getValue()];
            }
            $open = array_values(array_filter($open, static fn(string $name): bool => !$families[$name]->exhausted() && !$families[$name]->stopped()));
        }
        $rows = [];
        for ($rank = 0; array_any($read, static fn(array $list): bool => isset($list[$rank])); $rank++) {
            foreach ($read as $list) {
                if (isset($list[$rank])) {
                    $rows[] = $list[$rank];
                }
            }
        }

        return Result::successWithArray([
            'rows' => array_slice($rows, 0, $limit),
            'has_more' => count($rows) > $limit || ($short && $open !== []),
        ], 'Page assembled.', LogLevel::Debug);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<GeneralSearchResult>
     */
    private static function results(array $rows): array
    {
        return array_map(static fn(array $row): GeneralSearchResult => GeneralSearchResult::fromRow($row), $rows);
    }

    /**
     * The files whose names hold the query anywhere, besides those the list shows already, and
     * whether every name was read. None for a query that {@see walksFilenames()} answers no to.
     *
     * @param list<string> $types
     * @param list<int> $shownFileIds
     * @return Result<array{items: list<GeneralSearchResult>, has_more: bool, complete: bool}>
     */
    public function searchFiles(string $term, array $types, int $limit, array $shownFileIds): Result
    {
        if (!$this->walksFilenames($term, $types)) {
            return Result::successWithArray(['items' => [], 'has_more' => false, 'complete' => true], 'No filenames to walk.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $startedAt = $this->monotonicClock->now();
        $terms = GeneralSearchFileBranch::terms((new SearchQueryParser())->parse($term), $term);
        if ($terms === []) {
            return Result::databaseFailure('The walk of the filenames has no term.');
        }
        $deadline = SearchDeadline::in($this->monotonicClock, SettingsRegistry::GENERAL_SEARCH_FILE_ROWS_SECONDS);
        $found = $this->fileScan->find($terms, $limit + 1, $shownFileIds);
        if ($found->isFailure()) {
            return Result::databaseFailure($found->getMessage());
        }
        $ids = $found->getValue()['ids'];
        $shown = array_slice($ids, 0, $limit);
        $rows = [];
        if ($shown !== []) {
            $read = $this->families->filesOfIds($shown, $deadline);
            if ($read->isFailure()) {
                return Result::databaseFailure($read->getMessage());
            }
            $rows = $this->attachArtworkAvailability($read->getValue(), $deadline);
        }
        // A file whose row was not read in time is one the search did not get to.
        $complete = $found->getValue()['complete'] && count($rows) === count($shown);
        $this->logger->debug(sprintf(
            'Filenames searched in %.2fms (term_len=%s rows=%s complete=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            CountFormatter::format(strlen($term)),
            CountFormatter::format(count($rows)),
            $complete ? 'true' : 'false',
        ), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'items' => self::results($rows),
            'has_more' => count($ids) > $limit,
            'complete' => $complete,
        ], 'Files loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the list has a second part, the files that {@see searchFiles()} finds.
     *
     * @param list<string> $types
     */
    public function walksFilenames(string $term, array $types): bool
    {
        return in_array(GeneralSearchTypeCatalog::FILE, $types, true) && GeneralSearchMusicBrainz::idOf($term) === null
            && GeneralSearchFileBranch::needsWalk((new SearchQueryParser())->parse($term), $term);
    }

    /**
     * The folders of the work folders, whose titles the dropdown leaves out. A work folder's
     * files are hidden from the media table, so a hit there would open a view with no rows.
     *
     * @return list<string>
     */
    private function workFolderRoots(): array
    {
        $roots = [];
        foreach ($this->libraryRegistry->getWorkFolders() as $workFolder) {
            foreach ($workFolder->paths as $path) {
                $roots[] = $path->path;
            }
        }

        return $roots;
    }

    /**
     * Checks existing results before issuing any close match probes.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function hasCompleteTitleMatch(string $term, array $rows): bool
    {
        $parsed = (new SearchQueryParser())->parse($term);
        $matcher = new CloseSearchMatch();
        $words = $matcher->words(implode(' ', $parsed->terms));
        foreach ($rows as $row) {
            if ($matcher->matchesTitle($words, RowCast::string($row['title'] ?? null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves what each hit actually has in the library: the one file an entry names,
     * and whether a title has any live file at all.
     *
     * Both answers exist because the canonical tables outlive the files. A title whose
     * folder was emptied keeps its `media_titles` row, since identity is never
     * auto-deleted, and Servarr contributes an episode row for everything it knows, whether
     * downloaded or not. Without this stage those hits look identical to real ones and open
     * onto an empty table with no explanation.
     *
     * There are two independent lookups, so one failing degrades alone. A failure, and a
     * deadline that passes, leaves rows unannotated, which the model reads as present. That is the optimistic
     * default, because flagging the whole library missing on a transient error is the
     * worse answer.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachLibraryPresence(array $rows, SearchDeadline $deadline): array
    {
        $entryIds = [];
        $titleIds = [];
        foreach ($rows as $row) {
            $entityType = RowCast::string($row['entity_type'] ?? null);
            if (GeneralSearchTypeCatalog::entryKindOf($entityType) !== null) {
                $entryId = RowCast::int($row['entity_id'] ?? null);
                if ($entryId > 0) {
                    $entryIds[$entryId] = true;
                }
                continue;
            }
            // An artist or person hit spans many titles, so whether it has files has no
            // single answer, and those rows are left unannotated.
            if (GeneralSearchTypeCatalog::titleKindOf($entityType) === null) {
                continue;
            }
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            if ($titleId > 0) {
                $titleIds[$titleId] = true;
            }
        }

        $fileByEntry = $this->inSlices(array_keys($entryIds), $deadline, $this->fetchEntryFiles(...));
        $titlesWithFiles = $this->inSlices(array_keys($titleIds), $deadline, $this->fetchTitlesWithFiles(...));

        foreach ($rows as &$row) {
            $entityType = RowCast::string($row['entity_type'] ?? null);
            if (GeneralSearchTypeCatalog::entryKindOf($entityType) !== null) {
                $entryId = RowCast::int($row['entity_id'] ?? null);
                if (!array_key_exists($entryId, $fileByEntry)) {
                    continue;
                }
                $file = $fileByEntry[$entryId] ?? ['id' => 0, 'path' => ''];
                $filePath = $file['path'];
                $row['library_file_path'] = $filePath;
                $row['library_file_id'] = $file['id'];
                $row['in_library'] = $filePath === '' ? 0 : 1;
                continue;
            }
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            if (GeneralSearchTypeCatalog::titleKindOf($entityType) === null || !array_key_exists($titleId, $titlesWithFiles)) {
                continue;
            }
            $row['in_library'] = $titlesWithFiles[$titleId] === null ? 0 : 1;
        }
        unset($row);

        return $rows;
    }

    /**
     * What $fetch answers for the ids, a slice at a time until the deadline. An id the answer
     * lacks is null, and an id that was not asked, or whose slice failed, is absent.
     *
     * @template T
     * @param list<int> $ids
     * @param Closure(non-empty-list<int>): (array<int, T>|null) $fetch
     * @return array<int, T|null>
     */
    private function inSlices(array $ids, SearchDeadline $deadline, Closure $fetch): array
    {
        $answers = [];
        foreach (array_chunk($ids, SettingsRegistry::GENERAL_SEARCH_ENTRY_SLICE) as $slice) {
            if ($deadline->passed()) {
                break;
            }
            $fetched = $fetch($slice);
            foreach ($fetched === null ? [] : $slice as $id) {
                $answers[$id] = $fetched[$id] ?? null;
            }
        }

        return $answers;
    }

    /**
     * The first live file behind each entry, keyed by `media_entries.id`.
     *
     * "First" is the entry's own ordering (`media_entry_items.position`), so a
     * multi-part episode opens on part 1 rather than on whichever row SQLite returned
     * first. Null means the lookup failed and callers must not conclude anything.
     *
     * @param non-empty-list<int> $entryIds
     * @return array<int, array{id: int, path: string}>|null
     */
    private function fetchEntryFiles(array $entryIds): ?array
    {
        $in = SqlBoundValues::of($entryIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $fetch = $this->statementRunner->fetchAll(
            'SELECT mei.media_entry_id AS media_entry_id,
                    mf.id AS file_id,
                    mf.file_path AS file_path
               FROM media_entry_items mei
               JOIN media_files mf ON mf.media_item_id = mei.media_item_id
              WHERE mei.media_entry_id IN (' . $in->sql . ')
                AND mf.deleted_at IS NULL
              ORDER BY mei.media_entry_id, mei.position, mf.id',
            $in->bindings,
            'fetchEntryFiles',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return null;
        }

        $fileByEntry = [];
        foreach ($fetch->getValue() as $row) {
            $entryId = RowCast::int($row['media_entry_id'] ?? null);
            if (!isset($fileByEntry[$entryId])) {
                $fileByEntry[$entryId] = [
                    'id'   => RowCast::int($row['file_id'] ?? null),
                    'path' => RowCast::string($row['file_path'] ?? null),
                ];
            }
        }

        return $fileByEntry;
    }

    /**
     * The subset of the given titles that still have at least one live file.
     * Null means the lookup failed.
     *
     * @param non-empty-list<int> $titleIds
     * @return array<int, true>|null
     */
    private function fetchTitlesWithFiles(array $titleIds): ?array
    {
        $in = SqlBoundValues::of($titleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        // CROSS JOIN pins the drive from media_items. With no statistics a plain JOIN drives
        // from media_files through an index that holds every live row, which on a 706k-file
        // library walks the whole library.
        $fetch = $this->statementRunner->fetchAll(
            'SELECT DISTINCT mi.media_title_id AS media_title_id
               FROM media_items mi
               CROSS JOIN media_files mf ON mf.media_item_id = mi.id
              WHERE mi.media_title_id IN (' . $in->sql . ')
                AND mf.deleted_at IS NULL',
            $in->bindings,
            'fetchTitlesWithFiles',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return null;
        }

        $titlesWithFiles = [];
        foreach ($fetch->getValue() as $row) {
            $titlesWithFiles[RowCast::int($row['media_title_id'] ?? null)] = true;
        }

        return $titlesWithFiles;
    }

    /**
     * Adds source presence and tri-state artwork masks, for as many titles as the deadline leaves.
     * A title without them stays unknown, so search remains available and the proxy fetches its
     * poster on demand.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachArtworkAvailability(array $rows, SearchDeadline $deadline): array
    {
        $titleIds = [];
        foreach ($rows as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            if ($titleId > 0) {
                $titleIds[$titleId] = true;
            }
        }
        $availabilityByTitle = $this->inSlices(array_keys($titleIds), $deadline, $this->fetchArtworkAvailability(...));
        foreach ($rows as &$row) {
            $row = array_merge($row, $availabilityByTitle[RowCast::int($row['media_title_id'] ?? null)] ?? []);
        }
        unset($row);

        return $rows;
    }

    /**
     * @param non-empty-list<int> $titleIds
     * @return array<int, array<string, mixed>>|null
     */
    private function fetchArtworkAvailability(array $titleIds): ?array
    {
        $in = SqlFragment::placeholders($titleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        // A remote id is TEXT, a Plex rating key or a Jellyfin GUID, so presence is a
        // non-empty remote_id other than the '0' placeholder, the test the linked predicate uses.
        $mediaServerColumns = '';
        foreach (MediaServerService::cases() as $service) {
            $flags = MediaServerWinningRow::titleWinningColumnSubquery('artwork_flags', 'mt.id', $service);
            $remoteId = MediaServerWinningRow::titleWinningColumnSubquery('remote_id', 'mt.id', $service);
            $mediaServerColumns .= ",\n                    {$flags} AS {$service->value}_artwork_flags"
                . ",\n                    CASE WHEN COALESCE({$remoteId}, '') NOT IN ('', '0') THEN 1 ELSE 0 END AS {$service->value}_artwork_present";
        }
        /* sql-identifier: a run of named placeholders, one per bound id */
        $fetch = $this->statementRunner->fetchAll(
            'SELECT mt.id AS media_title_id,
                    mmt.artwork_flags AS servarr_artwork_flags,
                    CASE WHEN CAST(mmt.remote_id AS INTEGER) > 0 THEN 1 ELSE 0 END AS servarr_artwork_present'
                    . $mediaServerColumns . '
               FROM media_titles mt
               LEFT JOIN mediamanager_titles mmt ON mmt.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
              WHERE mt.id IN (' . $in->sql . ')',
            $in->bindings,
            'attachArtworkAvailability',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return null;
        }
        $availabilityByTitle = [];
        foreach ($fetch->getValue() as $availability) {
            $availabilityByTitle[RowCast::int($availability['media_title_id'] ?? null)] = $availability;
        }

        return $availabilityByTitle;
    }
}
