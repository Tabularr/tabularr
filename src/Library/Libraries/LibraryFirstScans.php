<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Which library paths have finished their first scan, kept in `library_paths.first_scanned_at`,
 * and which have started it, kept in `library_paths.first_scan_started_at`.
 *
 * A scan that walked a path to its end stamps it once, and only Purge Scanned Data clears the
 * stamp, because the scan after a purge reads every file anew. A library scan records the start
 * when it has indexed the first file of a path, and Purge Scanned Data clears that too, so a
 * file a task registers on its own starts no library's first scan. While a path is unstamped and its
 * folder holds anything, a task on it reads each file before working on it and finds no Sonarr,
 * Radarr, Lidarr, or media server ids, so a manual launch warns and a scheduled one waits. A folder that
 * is empty, missing or silent holds nothing a scan has yet to read, so it never waits. A work
 * folder never waits either, because no scan fills it. See docs/LIBRARY_SCAN_CONTRACT.md
 * "First scan".
 */
class LibraryFirstScans
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly UnreachableRootGuard $rootGuard,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Stamps every live path that lies at or under one of `$walkedRoots` and has no stamp yet.
     * The caller passes only the roots its walk finished, so a root lost or skipped stays
     * unstamped.
     *
     * @param list<string> $walkedRoots
     * @return Result<int> The number of paths stamped.
     */
    public function recordWalked(array $walkedRoots): Result
    {
        if ($walkedRoots === []) {
            return Result::successWithInt(0, 'No walked roots to record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $pending = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, path FROM library_paths WHERE deleted_at IS NULL AND first_scanned_at IS NULL',
            [],
            'LibraryFirstScans pending paths',
            LogCategory::forClass(self::class),
        );
        if ($pending->isFailure()) {
            return $pending;
        }

        $covered = [];
        foreach ($pending->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? '');
            foreach ($walkedRoots as $walked) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($walked, $path)) {
                    $covered[] = RowCast::int($row['id'] ?? 0);
                    break;
                }
            }
        }
        if ($covered === []) {
            return Result::successWithInt(0, 'No library path finished its first scan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($covered, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        // A path whose walk finished has started its first scan too, also when the walk found
        // no file to index there.
        $stamped = $this->sqliteStatementRunner->execute(
            'UPDATE library_paths SET first_scanned_at = CURRENT_TIMESTAMP, first_scan_started_at = COALESCE(first_scan_started_at, CURRENT_TIMESTAMP)
              WHERE first_scanned_at IS NULL AND id IN (' . $in->sql . ')',
            $in->bindings,
            'LibraryFirstScans stamp',
            LogCategory::forClass(self::class),
        );
        if ($stamped->isFailure()) {
            return $stamped;
        }
        $this->logger->info(
            CountFormatter::withNoun(count($covered), 'library path', 'library paths') . ' finished a first scan.',
            LogCategory::forClass(self::class),
        );

        return Result::successWithInt(count($covered), 'First scans recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The libraries with a path that has not finished its first scan, whose folder holds
     * something, and that overlaps one of `$targetPaths`, in either direction. No target paths
     * means every library, as a launch with no targets reaches every library.
     *
     * Only unstamped paths are listed on disk, through the guard, so a silent share costs its
     * patience once and reads as holding nothing.
     *
     * @param list<string> $targetPaths
     * @return Result<list<array{id: int, name: string}>>
     */
    public function pendingFor(array $targetPaths): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT l.id, l.name, lp.path
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND lp.first_scanned_at IS NULL
                AND l.deleted_at IS NULL
                AND l.kind = 'library'
              ORDER BY l.name COLLATE NOCASE, l.id",
            [],
            'LibraryFirstScans pending libraries',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $candidates = [];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? '');
            if (self::overlaps($path, $targetPaths)) {
                $candidates[] = ['id' => RowCast::int($row['id'] ?? 0), 'name' => RowCast::string($row['name'] ?? ''), 'path' => $path];
            }
        }
        $listings = $candidates === []
            ? []
            : $this->rootGuard->ask(array_map(static fn(array $candidate): array => [DiskOps::LIST, $candidate['path']], $candidates));

        $libraries = [];
        foreach ($candidates as $index => $candidate) {
            $listing = $listings[$index] ?? null;
            if (isset($libraries[$candidate['id']]) || !is_array($listing) || $listing === []) {
                continue;
            }
            $libraries[$candidate['id']] = ['id' => $candidate['id'], 'name' => $candidate['name']];
        }

        /** @var Result<list<array{id: int, name: string}>> $pending */
        $pending = Result::successWithArray(array_values($libraries), 'Pending first scans read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $pending;
    }

    /**
     * Every live library path that has not finished its first scan, with its library's id and
     * name and when it was added, read from the database alone. It lists no folder, so a silent share costs nothing,
     * and an empty unstamped folder is listed too.
     *
     * @return Result<list<array{library_id: int, name: string, path: string, created_at: string}>>
     */
    public function unstampedPaths(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT l.id, l.name, lp.path, lp.created_at
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND lp.first_scanned_at IS NULL
                AND l.deleted_at IS NULL
                AND l.kind = 'library'
              ORDER BY l.name COLLATE NOCASE, lp.path",
            [],
            'LibraryFirstScans unstamped paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $paths[] = ['library_id' => RowCast::int($row['id'] ?? 0), 'name' => RowCast::string($row['name'] ?? ''), 'path' => RowCast::string($row['path'] ?? ''), 'created_at' => RowCast::string($row['created_at'] ?? '')];
        }

        return Result::successWithArray($paths, 'Unstamped library paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live library path whose first scan has not started: it holds no stamp, and no
     * library scan has recorded that it indexed a file there. A path whose scan was never
     * started is listed, and so is one whose first scan was stopped before it indexed a file,
     * and so is one where only a task registered a file. Read from the database alone in one
     * query. See docs/LIBRARY_SCAN_CONTRACT.md "First scan".
     *
     * @return Result<list<array{library_id: int, name: string, path: string}>>
     */
    public function notStartedPaths(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT l.id, l.name, lp.path
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND lp.first_scanned_at IS NULL
                AND lp.first_scan_started_at IS NULL
                AND l.deleted_at IS NULL
                AND l.kind = 'library'
              ORDER BY l.name COLLATE NOCASE, lp.path",
            [],
            'LibraryFirstScans not started paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $paths[] = ['library_id' => RowCast::int($row['id'] ?? 0), 'name' => RowCast::string($row['name'] ?? ''), 'path' => RowCast::string($row['path'] ?? '')];
        }

        return Result::successWithArray($paths, 'Library paths with no first scan started read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live library path whose first scan has started and has not finished: a library
     * scan indexed a file there, and no walk of the whole path has ended to stamp it. Each
     * comes with its library's id and name and the time its first scan started, read from the
     * database alone in one query. Work folders are left out, because no scan fills them.
     * See docs/LIBRARY_SCAN_CONTRACT.md "A first scan that did not finish".
     *
     * @return Result<list<array{library_id: int, name: string, path: string, started_at: string}>>
     */
    public function unfinishedPaths(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT l.id, l.name, lp.path, lp.first_scan_started_at
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND lp.first_scanned_at IS NULL
                AND lp.first_scan_started_at IS NOT NULL
                AND l.deleted_at IS NULL
                AND l.kind = 'library'
              ORDER BY l.name COLLATE NOCASE, lp.path",
            [],
            'LibraryFirstScans unfinished paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $paths[] = [
                'library_id' => RowCast::int($row['id'] ?? 0),
                'name'       => RowCast::string($row['name'] ?? ''),
                'path'       => RowCast::string($row['path'] ?? ''),
                'started_at' => RowCast::string($row['first_scan_started_at'] ?? ''),
            ];
        }

        return Result::successWithArray($paths, 'Library paths whose first scan has not finished read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live library paths, of libraries and work folders alike, on which no library scan
     * has recorded the start of a first scan, with their ids. A scan reads them once when it
     * begins and records each when it indexes the path's first file.
     *
     * @return Result<list<array{id: int, path: string}>>
     */
    public function unstartedPathIds(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, path FROM library_paths WHERE deleted_at IS NULL AND first_scan_started_at IS NULL ORDER BY id',
            [],
            'LibraryFirstScans unstarted paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $paths[] = ['id' => RowCast::int($row['id'] ?? 0), 'path' => RowCast::string($row['path'] ?? '')];
        }

        return Result::successWithArray($paths, 'Library paths with no first scan start recorded read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that a library scan indexed a file of this path, which starts the path's first
     * scan. Only the scan calls it, so a file that a task registers through
     * {@see \App\Library\Services\LiveFileRegistrar} starts nothing. A path that has started
     * keeps the time it started.
     *
     * @return Result<int> 1 when the start was recorded now, 0 when it was recorded before.
     */
    public function recordStarted(int $libraryPathId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE library_paths SET first_scan_started_at = CURRENT_TIMESTAMP WHERE id = :id AND first_scan_started_at IS NULL',
            [':id' => [$libraryPathId, SQLITE3_INTEGER]],
            'LibraryFirstScans record started',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How far the first scan of every library has come: the live library paths, how many of
     * them carry a stamp, and the newest stamp as a naive-UTC string or null.
     *
     * @return Result<array{paths: int, stamped: int, lastStampedAt: ?string}>
     */
    public function progress(): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            "SELECT COUNT(*) AS paths, COUNT(lp.first_scanned_at) AS stamped, MAX(lp.first_scanned_at) AS last_stamped_at
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND l.deleted_at IS NULL
                AND l.kind = 'library'",
            [],
            'LibraryFirstScans progress',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $values = $row->getValue() ?? [];
        $last = $values['last_stamped_at'] ?? null;

        /** @var Result<array{paths: int, stamped: int, lastStampedAt: ?string}> $progress */
        $progress = Result::successWithArray([
            'paths'         => RowCast::int($values['paths'] ?? 0),
            'stamped'       => RowCast::int($values['stamped'] ?? 0),
            'lastStampedAt' => $last === null ? null : RowCast::string($last),
        ], 'First scan progress read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $progress;
    }

    /**
     * The live library path that finished its first scan last and when it did, or [] when none has.
     *
     * @return Result<array{path: string, stamped_at: string}|array{}>
     */
    public function lastStamped(): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            "SELECT lp.path, lp.first_scanned_at
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND lp.first_scanned_at IS NOT NULL
                AND l.deleted_at IS NULL
                AND l.kind = 'library'
              ORDER BY lp.first_scanned_at DESC, lp.id DESC",
            [],
            'LibraryFirstScans last stamped',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $values = $row->getValue();

        /** @var Result<array{path: string, stamped_at: string}|array{}> $last */
        $last = Result::successWithArray($values === null ? [] : [
            'path'       => RowCast::string($values['path'] ?? ''),
            'stamped_at' => RowCast::string($values['first_scanned_at'] ?? ''),
        ], 'Last first scan read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $last;
    }

    /**
     * Clears the stamp and the recorded start of every path of `$libraryId`, removed paths
     * among them, so the scan after a purge of the library is its first scan again.
     *
     * @return Result<int> The number of paths cleared.
     */
    public function forgetLibrary(int $libraryId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE library_paths SET first_scanned_at = NULL, first_scan_started_at = NULL
              WHERE library_id = :library_id AND (first_scanned_at IS NOT NULL OR first_scan_started_at IS NOT NULL)',
            [':library_id' => [$libraryId, SQLITE3_INTEGER]],
            'LibraryFirstScans forget library',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Clears the stamp and the recorded start of every live path at, under or above `$path`,
     * so the scan after a purge of that folder is a first scan of each path it touched.
     *
     * @param list<string> $keptPaths Configured paths inside `$path` that the purge left alone.
     *        Each keeps its stamp, and so does a path inside one, because none of their files
     *        was purged.
     * @return Result<int> The number of paths cleared.
     */
    public function forgetPath(string $path, array $keptPaths = []): Result
    {
        $stamped = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, path FROM library_paths WHERE deleted_at IS NULL AND (first_scanned_at IS NOT NULL OR first_scan_started_at IS NOT NULL)',
            [],
            'LibraryFirstScans stamped paths',
            LogCategory::forClass(self::class),
        );
        if ($stamped->isFailure()) {
            return $stamped;
        }

        $ids = [];
        foreach ($stamped->getValue() as $row) {
            $stampedPath = RowCast::string($row['path'] ?? '');
            $kept = array_any($keptPaths, static fn(string $keptPath): bool => PathNormalizer::isAncestorOrEqualOnDisk($keptPath, $stampedPath));
            if (!$kept && self::overlaps($stampedPath, [$path])) {
                $ids[] = RowCast::int($row['id'] ?? 0);
            }
        }
        if ($ids === []) {
            return Result::successWithInt(0, 'No stamped path overlaps ' . LogText::path($path) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->sqliteStatementRunner->execute(
            'UPDATE library_paths SET first_scanned_at = NULL, first_scan_started_at = NULL WHERE id IN (' . $in->sql . ')',
            $in->bindings,
            'LibraryFirstScans forget path',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The libraries named in one phrase, as in "Movies and TV Shows".
     *
     * @param list<array{id: int, name: string}> $libraries
     */
    public static function namesOf(array $libraries): string
    {
        return ListWords::joined(array_values(array_map(static fn(array $library): string => $library['name'], $libraries)));
    }

    /** @param list<string> $targetPaths */
    private static function overlaps(string $libraryPath, array $targetPaths): bool
    {
        if ($targetPaths === []) {
            return true;
        }
        foreach ($targetPaths as $target) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($libraryPath, $target) || PathNormalizer::isAncestorOrEqualOnDisk($target, $libraryPath)) {
                return true;
            }
        }

        return false;
    }
}
