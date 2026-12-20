<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Tasks\Batch\Models\ListedFilesTable;
use App\Tasks\Batch\Models\RunTitle;
use App\Tasks\Batch\Models\RunTitles;

/**
 * The working table of a batch run that works a page of titles at a time: the files the run found,
 * then the files it listed in the order it lists them, and what it learned of each, kept in
 * temporary tables of the worker's own connection rather than in PHP memory.
 *
 * SQLite keeps a temporary table in a file of its own under the system's temporary folder and
 * frees it with the connection, so a worker that ends however it ends leaves nothing behind, and
 * the run holds a page of rows at a time whatever its size.
 *
 * - `temp.run_found` takes each path the search accepts in the order the walk or the library read
 *   meets it, and gives them back sorted byte by byte with each path once, which is the order a
 *   run sorts its list in.
 * - `temp.run_list` holds each listed file at its place in that order with its title folder.
 * - `temp.run_titles` holds each title folder's count of files, which a title's completion waits
 *   for, with its first file and that file's place, which a task's `beforeRun()` reads the run's
 *   titles by, and `temp.run_batches` the first place and the count of each title folder or each season
 *   or title row, which orders the batches of a run that works a title, a season, or a unit at a
 *   time as {@see BatchFileDiscoverer::buildBatches()} and the report units order them: by the
 *   place of each one's first file.
 * - `temp.run_unit_of`, `temp.run_units`, and `temp.run_ids` hold each file's season or title row,
 *   each such row's key, name, and batch, and each file's library ID, as the run learns them.
 * - `temp.run_seed` holds the few thousand files the run's list of files takes next, which
 *   {@see \App\Tasks\Execution\History\JobListedFileRepository::seedFromWorkingTable()} writes
 *   and reads.
 */
class RunList implements RunTitles, ListedFilesTable
{
    /** Rows one INSERT writes, the size that kept the prototype's listing no slower than develop's. */
    private const int ROWS_PER_INSERT = 500;

    /** Rows one read of a table gives back. */
    public const int PAGE_ROWS = 2_000;

    private readonly SqliteStatementRunner $runner;

    /** @var list<list<int|string>> Found paths not written yet, each with whether the run takes it. */
    private array $found = [];

    /** @var list<list<int|string>> Listed rows not written yet: the path and its title folder. */
    private array $listed = [];

    /** How many rows the run's list holds, written or not. */
    private int $count = 0;

    /** What a batch of the run holds, as {@see orderBy()} last set it: a title folder, a season or title row, or a named folder. */
    private string $batchedBy = 'title';

    /** @var Result<mixed>|null The first read of {@see titles()} or {@see filesOf()} the table did not answer. */
    private ?Result $titlesFailure = null;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $runnerFactory,
        LoggerInterface $logger,
        /** Rows one page holds, smaller only in a test that runs titles over several pages. */
        private readonly int $pageRows = self::PAGE_ROWS,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Makes the run's tables empty, dropping what an earlier run on this connection left.
     *
     * @return Result<null>
     */
    public function open(): Result
    {
        $this->titlesFailure = null;
        $this->found = [];
        $this->listed = [];
        $this->count = 0;

        return $this->each([
            ...self::dropAll(),
            'CREATE TEMP TABLE run_found (path TEXT NOT NULL, accepted INTEGER NOT NULL)',
            'CREATE TEMP TABLE run_list (seq INTEGER PRIMARY KEY, path TEXT NOT NULL, title TEXT NOT NULL, grp TEXT NOT NULL, dir TEXT NOT NULL)',
            'CREATE TEMP TABLE run_unit_of (seq INTEGER PRIMARY KEY, unit_id INTEGER NOT NULL)',
            'CREATE TEMP TABLE run_ids (seq INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL)',
            'CREATE TEMP TABLE run_relabels (unit_id INTEGER PRIMARY KEY, label TEXT NOT NULL)',
            'CREATE TEMP TABLE run_units (unit_id INTEGER PRIMARY KEY, unit_key TEXT NOT NULL, label TEXT NOT NULL, title_path TEXT NOT NULL, season TEXT, named TEXT NOT NULL, seq INTEGER NOT NULL)',
        ], 'open');
    }

    /**
     * Keeps one path of the run's scope, in any order and as often as the search meets it, with
     * whether the search accepted it as one of the run's files.
     *
     * @return Result<null>
     */
    public function found(string $path, bool $accepted = true): Result
    {
        $this->found[] = [$path, $accepted ? 1 : 0];

        return count($this->found) >= self::ROWS_PER_INSERT ? $this->flushFound() : Result::success();
    }

    /**
     * Takes back paths the search found that are not files, such as a folder that failed to open
     * and looked like a file.
     *
     * @param list<string> $paths
     * @return Result<null>
     */
    public function forget(array $paths): Result
    {
        $flushed = $this->flushFound();
        if ($flushed->isFailure() || $paths === []) {
            return $flushed;
        }
        foreach (array_chunk($paths, self::ROWS_PER_INSERT) as $chunk) {
            $in = self::list($chunk);
            $gone = $this->runner->execute(
                'DELETE FROM temp.run_found WHERE path IN (' . $in->sql . ')',
                $in->bindings,
                'RunList forget',
                LogCategory::forClass(self::class),
            );
            if ($gone->isFailure()) {
                return $gone;
            }
        }

        return Result::success();
    }

    /**
     * Each found path once, sorted byte by byte, which is the order `sort()` gives a list of
     * paths, read a page at a time from an index made once the search is over.
     *
     * @param \Closure(string): bool $onPath Answers false to stop.
     * @return Result<int> How many paths it gave.
     */
    public function eachFoundInOrder(\Closure $onPath): Result
    {
        $flushed = $this->flushFound();
        if ($flushed->isFailure()) {
            return $flushed;
        }
        $indexed = $this->runner->execute('CREATE INDEX IF NOT EXISTS temp.run_found_path ON run_found (accepted, path)', [], 'RunList index', LogCategory::forClass(self::class));
        if ($indexed->isFailure()) {
            return $indexed;
        }
        $given = 0;
        $after = null;
        while (true) {
            $page = $this->runner->fetchAll(
                $after === null
                    ? 'SELECT DISTINCT path FROM temp.run_found WHERE accepted = 1 ORDER BY path LIMIT ' . self::PAGE_ROWS
                    : 'SELECT DISTINCT path FROM temp.run_found WHERE accepted = 1 AND path > :after ORDER BY path LIMIT ' . self::PAGE_ROWS,
                $after === null ? [] : [':after' => [$after, SQLITE3_TEXT]],
                'RunList found',
                LogCategory::forClass(self::class),
            );
            if ($page->isFailure()) {
                return $page;
            }
            $paths = $page->getValue();
            foreach ($paths as $row) {
                $after = RowCast::string($row['path'] ?? '');
                $given++;
                if (!$onPath($after)) {
                    return Result::successWithInt($given, 'Found paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
            }
            if (count($paths) < self::PAGE_ROWS) {
                break;
            }
        }

        return Result::successWithInt($given, 'Found paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many paths of the run's scope the search found, each counted once.
     *
     * @return Result<int>
     */
    public function scopeCount(): Result
    {
        $flushed = $this->flushFound();
        if ($flushed->isFailure()) {
            return $flushed;
        }
        return $this->runner->fetchScalarInt('SELECT count(DISTINCT path) FROM temp.run_found', [], 'RunList scope', LogCategory::forClass(self::class));
    }

    /**
     * Lists one file of the run, after every file listed before it, with its title folder and, for
     * a run in batches of a named folder, the folder whose batch it goes in.
     *
     * @return Result<null>
     */
    public function add(string $path, string $title, string $folder = ''): Result
    {
        $this->listed[] = [$path, $title, $title !== '' && $title !== $path ? $title : dirname($path), $folder];
        $this->count++;

        return count($this->listed) >= self::ROWS_PER_INSERT ? $this->flushListed() : Result::success();
    }

    /** How many found files one buffer of the listing pass holds, the rows of a page. */
    public function bufferRows(): int
    {
        return $this->pageRows;
    }

    /** How many files the run listed. */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * Puts the files listed so far in the order `$order` gives each folder's files, for a processor
     * that takes the run's files in another order than the run found them. A folder is a title
     * folder, or, for files that are titles of their own, such as the videos directly in a
     * library's own folder, the folder that holds them, so a file and every file it waits for are
     * ordered together, and the run holds one folder's files at a time.
     *
     * A file that `$order` moves ahead goes just before the file that comes after it in the
     * folder's new order, as the order of the whole list puts it just before the file that waits
     * for it, and every other file keeps its place, so the list is in the order that `$order` over
     * the whole list gives. A folder whose order does not hold the same files keeps its own order.
     *
     * @param \Closure(list<string>): list<string> $order
     * @return Result<int> How many files moved.
     */
    public function reorder(\Closure $order): Result
    {
        $flushed = $this->flushListed();
        if ($flushed->isFailure()) {
            return $flushed;
        }
        $prepared = $this->each([
            'CREATE INDEX IF NOT EXISTS temp.run_list_grp ON run_list (grp, seq)',
            'DROP TABLE IF EXISTS temp.run_ord',
            'CREATE TEMP TABLE run_ord (seq INTEGER PRIMARY KEY, ord REAL NOT NULL)',
        ], 'reorder');
        if ($prepared->isFailure()) {
            return $prepared;
        }
        $moved = 0;
        $after = null;
        while (true) {
            $groups = $this->runner->fetchAll(
                'SELECT grp FROM temp.run_list WHERE :first = 1 OR grp > :after GROUP BY grp HAVING count(*) > 1 ORDER BY grp LIMIT :groups',
                [':first' => [$after === null ? 1 : 0, SQLITE3_INTEGER], ':after' => [$after ?? '', SQLITE3_TEXT], ':groups' => [SettingsRegistry::TASK_RUN_LIST_BATCHES_PER_READ, SQLITE3_INTEGER]],
                'RunList groups',
                LogCategory::forClass(self::class),
            );
            if ($groups->isFailure()) {
                return $groups;
            }
            foreach ($groups->getValue() as $group) {
                $after = RowCast::string($group['grp'] ?? '');
                $files = $this->runner->fetchAll(
                    'SELECT seq, path FROM temp.run_list WHERE grp = :grp ORDER BY seq',
                    [':grp' => [$after, SQLITE3_TEXT]],
                    'RunList group',
                    LogCategory::forClass(self::class),
                );
                if ($files->isFailure()) {
                    return $files;
                }
                $seqOf = [];
                foreach ($files->getValue() as $file) {
                    $seqOf[RowCast::string($file['path'] ?? '')] = RowCast::int($file['seq'] ?? null);
                }
                $keys = self::orderKeys($seqOf, $order(array_map(strval(...), array_keys($seqOf))));
                if ($keys === []) {
                    continue;
                }
                $moved += count($keys);
                foreach (array_chunk($keys, self::ROWS_PER_INSERT, true) as $chunk) {
                    $rows = [];
                    foreach ($chunk as $seq => $key) {
                        $rows[] = [$seq, $key];
                    }
                    $values = self::tuples($rows);
                    $written = $this->runner->execute('INSERT INTO temp.run_ord (seq, ord) VALUES ' . $values->sql, $values->bindings, 'RunList order', LogCategory::forClass(self::class));
                    if ($written->isFailure()) {
                        return $written;
                    }
                }
            }
            if (count($groups->getValue()) < SettingsRegistry::TASK_RUN_LIST_BATCHES_PER_READ) {
                break;
            }
        }
        if ($moved > 0) {
            $rebuilt = $this->each([
                'CREATE TEMP TABLE run_list_ordered AS SELECT l.path, l.title, l.grp, l.dir FROM temp.run_list l LEFT JOIN temp.run_ord o ON o.seq = l.seq ORDER BY COALESCE(o.ord, l.seq)',
                'DELETE FROM temp.run_list',
                'INSERT INTO temp.run_list (seq, path, title, grp, dir) SELECT rowid, path, title, grp, dir FROM temp.run_list_ordered ORDER BY rowid',
                'DROP TABLE temp.run_list_ordered',
            ], 'reorder');
            if ($rebuilt->isFailure()) {
                return $rebuilt;
            }
        }
        $dropped = $this->each(['DROP TABLE temp.run_ord', 'DROP INDEX temp.run_list_grp'], 'reorder');
        if ($dropped->isFailure()) {
            return $dropped;
        }

        return Result::successWithInt($moved, 'Listed files ordered.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The order key of each file of one folder that its new order moves, by its place in the list:
     * going from the last file of the new order to the first, a file keeps its place unless the
     * file after it in the new order comes before it, and then goes just before that file.
     *
     * @param array<string, int> $seqOf each file's place, in the folder's own order
     * @param list<string> $ordered the same files in their new order
     * @return array<int, float>
     */
    private static function orderKeys(array $seqOf, array $ordered): array
    {
        if (count($ordered) !== count($seqOf) || array_diff_key(array_flip($ordered), $seqOf) !== []) {
            return [];
        }
        $step = 1.0 / (count($ordered) + 1);
        $keys = [];
        $next = INF;
        for ($index = count($ordered) - 1; $index >= 0; $index--) {
            $seq = $seqOf[$ordered[$index]];
            $key = min((float) $seq, $next - $step);
            if ($key !== (float) $seq) {
                $keys[$seq] = $key;
            }
            $next = $key;
        }

        return $keys;
    }

    /**
     * Writes what is held once the run listed its last file, and counts each title folder's files.
     *
     * @return Result<null>
     */
    public function seal(): Result
    {
        $flushed = $this->flushListed();
        if ($flushed->isFailure()) {
            return $flushed;
        }

        return $this->each([
            'DROP TABLE IF EXISTS temp.run_found',
            'CREATE INDEX temp.run_list_title ON run_list (title, seq)',
            'CREATE TEMP TABLE run_titles (title TEXT PRIMARY KEY, files INTEGER NOT NULL, first INTEGER NOT NULL, first_path TEXT NOT NULL) WITHOUT ROWID',
            'INSERT INTO temp.run_titles (title, files, first, first_path) SELECT title, count(*), min(seq), path FROM temp.run_list GROUP BY title',
            'CREATE UNIQUE INDEX temp.run_titles_first ON run_titles (first)',
        ], 'seal');
    }

    /**
     * Orders the run's batches by the place of the first file of each title folder, of each
     * season or title row once {@see setUnits()} named every file's, or of each named folder the
     * files were listed in, for {@see pageInOrder()}.
     *
     * @return Result<null>
     */
    public function orderBy(bool $units, bool $folders = false): Result
    {
        $this->batchedBy = $units ? 'unit' : ($folders ? 'folder' : 'title');
        if (!$units && $folders) {
            return $this->each([
                'DROP TABLE IF EXISTS temp.run_batches',
                'CREATE INDEX IF NOT EXISTS temp.run_list_dir ON run_list (dir, seq)',
                'CREATE TEMP TABLE run_batches (first INTEGER PRIMARY KEY, batch_key TEXT NOT NULL, files INTEGER NOT NULL)',
                'INSERT INTO temp.run_batches (first, batch_key, files) SELECT min(seq), dir, count(*) FROM temp.run_list GROUP BY dir',
            ], 'order');
        }

        return $this->each($units
            ? [
                'DROP TABLE IF EXISTS temp.run_batches',
                'CREATE INDEX IF NOT EXISTS temp.run_unit_of_unit ON run_unit_of (unit_id, seq)',
                'CREATE TEMP TABLE run_batches (first INTEGER PRIMARY KEY, batch_key TEXT NOT NULL, files INTEGER NOT NULL)',
                'INSERT INTO temp.run_batches (first, batch_key, files) SELECT min(seq), unit_id, count(*) FROM temp.run_unit_of GROUP BY unit_id',
            ]
            : [
                'DROP TABLE IF EXISTS temp.run_batches',
                'CREATE TEMP TABLE run_batches (first INTEGER PRIMARY KEY, batch_key TEXT NOT NULL, files INTEGER NOT NULL)',
                'INSERT INTO temp.run_batches (first, batch_key, files) SELECT min(seq), title, count(*) FROM temp.run_list GROUP BY title',
            ], 'order');
    }

    /**
     * How many files the run listed in each of `$titles`, wherever in the list they are, so a title
     * whose files come apart in the run's order still completes once.
     *
     * @param list<string> $titles
     * @return Result<array<string, int>>
     */
    public function titleTotals(array $titles): Result
    {
        $totals = [];
        foreach (array_chunk(array_values(array_unique($titles)), self::ROWS_PER_INSERT) as $chunk) {
            $in = self::list($chunk);
            $read = $this->runner->fetchAll(
                'SELECT title, files FROM temp.run_titles WHERE title IN (' . $in->sql . ')',
                $in->bindings,
                'RunList titleTotals',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $totals[RowCast::string($row['title'] ?? '')] = RowCast::int($row['files'] ?? 0);
            }
        }

        return Result::successWithArray($totals, 'Title totals read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run's title folders, read a page of titles at a time. A read the table does not answer
     * ends them there, and {@see titlesFailure()} keeps it.
     */
    #[\Override]
    public function titles(): iterable
    {
        $after = 0;
        while (true) {
            $page = $this->titlesAfter($after);
            if ($page->isFailure()) {
                $this->titlesFailure ??= $page;

                return;
            }
            if ($page->getValue() === []) {
                return;
            }
            foreach ($page->getValue() as $title) {
                $after = $title['first'];
                yield new RunTitle($title['title'], $title['first_path'], $title['files']);
            }
        }
    }

    #[\Override]
    public function filesOf(array $titlePaths): array
    {
        $read = $this->pathsOfTitles($titlePaths);
        if ($read->isFailure()) {
            $this->titlesFailure ??= $read;

            return [];
        }

        return $read->getValue();
    }

    /** @return Result<mixed>|null The first read of the run's titles the table did not answer, or null. */
    public function titlesFailure(): ?Result
    {
        return $this->titlesFailure;
    }

    /**
     * The title folders whose first file comes after list place `$afterFirst`, a page of them, in
     * the order of each one's first file, each with that file and its count of files.
     *
     * @return Result<list<array{title: string, first: int, first_path: string, files: int}>>
     */
    public function titlesAfter(int $afterFirst): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT title, first, first_path, files FROM temp.run_titles WHERE first > :after ORDER BY first LIMIT :limit',
            [':after' => [$afterFirst, SQLITE3_INTEGER], ':limit' => [SettingsRegistry::TASK_RUN_LIST_BATCHES_PER_READ, SQLITE3_INTEGER]],
            'RunList titlesAfter',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $titles = [];
        foreach ($read->getValue() as $row) {
            $titles[] = [
                'title'      => RowCast::string($row['title'] ?? ''),
                'first'      => RowCast::int($row['first'] ?? 0),
                'first_path' => RowCast::string($row['first_path'] ?? ''),
                'files'      => RowCast::int($row['files'] ?? 0),
            ];
        }

        return Result::successWithArray($titles, 'Titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The listed files of these title folders, in the list's order.
     *
     * @param list<string> $titles
     * @return Result<list<string>>
     */
    public function pathsOfTitles(array $titles): Result
    {
        $paths = [];
        foreach (array_chunk(array_values(array_unique($titles)), self::ROWS_PER_INSERT) as $chunk) {
            $in = self::list($chunk);
            $read = $this->runner->fetchAll(
                'SELECT seq, path FROM temp.run_list WHERE title IN (' . $in->sql . ')',
                $in->bindings,
                'RunList pathsOfTitles',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $paths[RowCast::int($row['seq'] ?? 0)] = RowCast::string($row['path'] ?? '');
            }
        }
        ksort($paths);

        return Result::successWithArray(array_values($paths), 'Paths of titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The listed files after list place `$after`, at most `$limit` of them or a page, in the list's order.
     *
     * @return Result<list<array{seq: int, path: string, title: string, media_file_id: int, unit_id: int}>>
     */
    public function rowsAfter(int $after, ?int $limit = null): Result
    {
        return $this->rows('l.seq > :after ORDER BY l.seq LIMIT :limit', [':after' => [$after, SQLITE3_INTEGER], ':limit' => [$limit ?? $this->pageRows, SQLITE3_INTEGER]], 'RunList rows');
    }

    /**
     * The listed files of these paths, in the list's order.
     *
     * @param list<string> $paths
     * @return Result<list<array{seq: int, path: string, title: string, media_file_id: int, unit_id: int}>>
     */
    public function rowsOf(array $paths): Result
    {
        $rows = [];
        foreach (array_chunk($paths, self::ROWS_PER_INSERT) as $chunk) {
            $in = self::list($chunk);
            $read = $this->rows('l.path IN (' . $in->sql . ') ORDER BY l.seq', $in->bindings, 'RunList rowsOf');
            if ($read->isFailure()) {
                return $read;
            }
            array_push($rows, ...$read->getValue());
        }

        return Result::successWithArray($rows, 'Listed rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The next page of whole batches in the order {@see orderBy()} set, the order of each batch's
     * first file, after the batch whose first place is `$afterFirst`: at least `$minRows` files, or
     * a page, unless the run has fewer left, and every file of each batch, wherever it is in the list.
     *
     * @return Result<array{rows: list<array{seq: int, path: string, title: string, media_file_id: int, unit_id: int}>, last: int}>
     *         The rows in working order, and the first place of the page's last batch, or `$afterFirst` when none is left.
     */
    public function pageInOrder(int $afterFirst, ?int $minRows = null): Result
    {
        $minRows ??= $this->pageRows;
        $batches = [];
        $files = 0;
        $after = $afterFirst;
        $next = null;
        while ($files < $minRows) {
            $read = $this->runner->fetchAll(
                'SELECT first, batch_key, files FROM temp.run_batches WHERE first > :after ORDER BY first LIMIT ' . (SettingsRegistry::TASK_RUN_LIST_BATCHES_PER_READ + 1),
                [':after' => [$after, SQLITE3_INTEGER]],
                'RunList batches',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $rows = $read->getValue();
            $next = null;
            foreach ($rows as $index => $row) {
                $batch = ['first' => RowCast::int($row['first'] ?? 0), 'key' => RowCast::string($row['batch_key'] ?? ''), 'files' => RowCast::int($row['files'] ?? 0)];
                if ($files >= $minRows || $index === SettingsRegistry::TASK_RUN_LIST_BATCHES_PER_READ) {
                    $next = $batch;
                    break;
                }
                $batches[] = $batch;
                $files += $batch['files'];
                $after = $batch['first'];
            }
            if (count($rows) <= SettingsRegistry::TASK_RUN_LIST_BATCHES_PER_READ) {
                break;
            }
        }
        if ($batches === []) {
            return Result::successWithArray(['rows' => [], 'last' => $afterFirst], 'No rows left.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Batches whose files follow one another, each starting where the one before ends and the
        // last ending where the next batch or the list starts, are exactly the files between the
        // first place and the last, so one range read gives them in order.
        $end = $next['first'] ?? $this->count + 1;
        $chained = true;
        foreach ($batches as $index => $batch) {
            $following = $batches[$index + 1]['first'] ?? $end;
            if ($batch['first'] + $batch['files'] !== $following) {
                $chained = false;
                break;
            }
        }
        $last = $batches[count($batches) - 1]['first'];
        if ($chained) {
            $read = $this->rows(
                'l.seq >= :from AND l.seq < :to ORDER BY l.seq',
                [':from' => [$batches[0]['first'], SQLITE3_INTEGER], ':to' => [$end, SQLITE3_INTEGER]],
                'RunList page',
            );
            if ($read->isFailure()) {
                return $read;
            }

            return Result::successWithArray(['rows' => $read->getValue(), 'last' => $last], 'Page read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $page = [];
        foreach ($batches as $batch) {
            $read = match ($this->batchedBy) {
                'unit' => $this->rows('l.seq IN (SELECT seq FROM temp.run_unit_of WHERE unit_id = :unit_id) ORDER BY l.seq', [':unit_id' => [(int) $batch['key'], SQLITE3_INTEGER]], 'RunList unit'),
                'folder' => $this->rows('l.dir = :dir ORDER BY l.seq', [':dir' => [$batch['key'], SQLITE3_TEXT]], 'RunList folder'),
                default => $this->rows('l.title = :title ORDER BY l.seq', [':title' => [$batch['key'], SQLITE3_TEXT]], 'RunList title'),
            };
            if ($read->isFailure()) {
                return $read;
            }
            array_push($page, ...$read->getValue());
        }

        return Result::successWithArray(['rows' => $page, 'last' => $last], 'Page read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps the season or title row of each listed file, by its place in the list.
     *
     * @param array<int, int> $unitOf Each file's unit row id by its place.
     * @return Result<null>
     */
    public function setUnits(array $unitOf): Result
    {
        return $this->insertPairs('run_unit_of (seq, unit_id)', $unitOf);
    }

    /**
     * Finds the library ID of each listed file after place `$afterSeq` up to place `$lastSeq` and
     * keeps it in `temp.run_ids`. A path that several library rows hold is named by its live row,
     * and of several live rows, or of several gone ones, by the newest, as the run's list of files
     * names it when it reads the rows of a path itself.
     *
     * @return Result<null>
     */
    #[\Override]
    public function resolveIds(int $afterSeq, int $lastSeq): Result
    {
        $found = $this->runner->execute(
            'INSERT OR REPLACE INTO temp.run_ids (seq, media_file_id)
             SELECT seq, media_file_id FROM (
                 SELECT l.seq, (SELECT m.id FROM media_files m WHERE m.file_path = l.path ORDER BY m.deleted_at IS NULL DESC, m.id DESC LIMIT 1) AS media_file_id
                 FROM temp.run_list l WHERE l.seq > :after AND l.seq <= :last
             ) WHERE media_file_id IS NOT NULL',
            [':after' => [$afterSeq, SQLITE3_INTEGER], ':last' => [$lastSeq, SQLITE3_INTEGER]],
            'RunList library IDs',
            LogCategory::forClass(self::class),
        );

        return $found->isFailure() ? $found : Result::success();
    }

    /**
     * Keeps the run's season or title rows: each row's key, name, title folder, season, the folder
     * or file it names, and its place among the run's rows as written.
     *
     * @param list<array{int, string, string, string, ?string, string, int}> $units
     * @return Result<null>
     */
    public function addUnits(array $units): Result
    {
        return $this->insertRows('INSERT INTO temp.run_units (unit_id, unit_key, label, title_path, season, named, seq)', 7, $units, 'RunList units');
    }

    /**
     * The run's season or title rows whose name another of them shares, the rows of as many such
     * names as a page has files at a time in the order of the names after `$after`, each as its
     * name, the folder or
     * file it names, and its season, by its row id, with the last name the page holds, or null once
     * no name is left. Every row of a name is in the same page, because the rows of one name are
     * named apart together.
     *
     * @return Result<array{units: array<int, array{string, string, ?string}>, last: ?string}>
     */
    public function sharedUnits(?string $after = null): Result
    {
        $indexed = $this->runner->execute('CREATE INDEX IF NOT EXISTS temp.run_units_label ON run_units (label)', [], 'RunList label index', LogCategory::forClass(self::class));
        if ($indexed->isFailure()) {
            return $indexed;
        }
        $names = $this->runner->fetchAll(
            'SELECT label FROM temp.run_units WHERE :first = 1 OR label > :after GROUP BY label HAVING count(*) > 1 ORDER BY label LIMIT :names',
            [':first' => [$after === null ? 1 : 0, SQLITE3_INTEGER], ':after' => [$after ?? '', SQLITE3_TEXT], ':names' => [$this->pageRows, SQLITE3_INTEGER]],
            'RunList shared names',
            LogCategory::forClass(self::class),
        );
        if ($names->isFailure()) {
            return $names;
        }
        $labels = array_map(static fn(array $row): string => RowCast::string($row['label'] ?? ''), $names->getValue());
        if ($labels === []) {
            return Result::successWithArray(['units' => [], 'last' => null], 'No shared names left.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = self::list($labels);
        $read = $this->runner->fetchAll(
            'SELECT unit_id, label, named, season FROM temp.run_units WHERE label IN (' . $in->sql . ')',
            $in->bindings,
            'RunList shared units',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $shared = [];
        foreach ($read->getValue() as $row) {
            $shared[RowCast::int($row['unit_id'] ?? 0)] = [RowCast::string($row['label'] ?? ''), RowCast::string($row['named'] ?? ''), Cast::toStringOrNull($row['season'] ?? null)];
        }

        return Result::successWithArray(['units' => $shared, 'last' => $labels[count($labels) - 1]], 'Shared names read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The season or title rows written at another place than the place of their first file in the
     * run's order, each with that place, once {@see orderBy()} ordered the batches by row. A row
     * of a title folder whose files come apart in the run's order, such as the files outside every
     * library in two named folders, is written with its title and placed by its first file here.
     *
     * @return Result<array<int, int>> Each such row's place by its row id.
     */
    public function misplacedUnits(): Result
    {
        $read = $this->runner->fetchAll(
            '/* bulk-read-allow: only the rows of the run written out of their place, which a run whose title folders keep their files together has none of */
             SELECT u.unit_id, r.place FROM temp.run_units u
             JOIN (SELECT CAST(batch_key AS INTEGER) AS unit_id, row_number() OVER (ORDER BY first) AS place FROM temp.run_batches) r ON r.unit_id = u.unit_id
             WHERE r.place <> u.seq',
            [],
            'RunList misplaced units',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $places = [];
        foreach ($read->getValue() as $row) {
            $places[RowCast::int($row['unit_id'] ?? 0)] = RowCast::int($row['place'] ?? 0);
        }

        return Result::successWithArray($places, 'Misplaced units read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps a new name for some of the run's season or title rows, which {@see applyLabels()} gives
     * them once every row that shares a name was named apart.
     *
     * @param array<int, string> $labels Each row's new name by its row id.
     * @return Result<null>
     */
    public function relabel(array $labels): Result
    {
        return $this->insertPairs('run_relabels', $labels);
    }

    /**
     * Gives the season or title rows the new names {@see relabel()} kept.
     *
     * @return Result<null>
     */
    public function applyLabels(): Result
    {
        return $this->each([
            'UPDATE temp.run_units SET label = (SELECT r.label FROM temp.run_relabels r WHERE r.unit_id = run_units.unit_id) WHERE unit_id IN (SELECT unit_id FROM temp.run_relabels)',
            'DELETE FROM temp.run_relabels',
        ], 'labels');
    }

    /**
     * The key, name, title folder, and season of each of `$unitIds`, by its row id.
     *
     * @param list<int> $unitIds
     * @return Result<array<int, array{key: string, label: string, titlePath: string, seasonKey: ?string}>>
     */
    public function units(array $unitIds): Result
    {
        $units = [];
        foreach (array_chunk(array_values(array_unique($unitIds)), self::ROWS_PER_INSERT) as $chunk) {
            $in = self::list($chunk);
            $read = $this->runner->fetchAll(
                'SELECT unit_id, unit_key, label, title_path, season FROM temp.run_units WHERE unit_id IN (' . $in->sql . ')',
                $in->bindings,
                'RunList unit rows',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $units[RowCast::int($row['unit_id'] ?? 0)] = [
                    'key' => RowCast::string($row['unit_key'] ?? ''),
                    'label' => RowCast::string($row['label'] ?? ''),
                    'titlePath' => RowCast::string($row['title_path'] ?? ''),
                    'seasonKey' => Cast::toStringOrNull($row['season'] ?? null),
                ];
            }
        }

        return Result::successWithArray($units, 'Unit rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops every table, so the next run on this connection starts from nothing.
     *
     * @return Result<null>
     */
    public function close(): Result
    {
        $this->found = [];
        $this->listed = [];

        return $this->each(self::dropAll(), 'close');
    }

    /** @return list<string> */
    private static function dropAll(): array
    {
        return array_map(
            static fn(string $table): string => 'DROP TABLE IF EXISTS temp.' . $table,
            ['run_found', 'run_list', 'run_unit_of', 'run_ids', 'run_relabels', 'run_units', 'run_titles', 'run_batches', 'run_seed'],
        );
    }

    /**
     * The listed rows `$where` names, with what the run learned of each.
     *
     * @param array<string, array{0: float|int|string|null, 1: int}> $bindings
     * @return Result<list<array{seq: int, path: string, title: string, media_file_id: int, unit_id: int}>>
     */
    private function rows(string $where, array $bindings, string $context): Result
    {
        $read = $this->runner->fetchAll(
            /* sql-identifier: $where is one of the literal conditions this class passes */
            '/* bulk-read-allow: one page of the working table of the run, which its caller bounds */
             SELECT l.seq, l.path, l.title, coalesce(i.media_file_id, 0) AS media_file_id, coalesce(u.unit_id, 0) AS unit_id
             FROM temp.run_list l
             LEFT JOIN temp.run_ids i ON i.seq = l.seq
             LEFT JOIN temp.run_unit_of u ON u.seq = l.seq
             WHERE ' . $where,
            $bindings,
            $context,
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $rows = [];
        foreach ($read->getValue() as $row) {
            $rows[] = [
                'seq' => RowCast::int($row['seq'] ?? 0),
                'path' => RowCast::string($row['path'] ?? ''),
                'title' => RowCast::string($row['title'] ?? ''),
                'media_file_id' => RowCast::int($row['media_file_id'] ?? 0),
                'unit_id' => RowCast::int($row['unit_id'] ?? 0),
            ];
        }

        return Result::successWithArray($rows, 'Listed rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int, int|string> $pairs
     * @return Result<null>
     */
    private function insertPairs(string $table, array $pairs): Result
    {
        $rows = [];
        foreach ($pairs as $seq => $value) {
            $rows[] = [$seq, $value];
        }

        /* sql-identifier: $table is one of the literal table names this class passes */
        return $this->insertRows('INSERT OR REPLACE INTO temp.' . $table, 2, $rows, 'RunList pairs');
    }

    /**
     * Writes rows of whole numbers, text, and nulls with `$insert`, a few hundred at a time, each
     * few hundred as one JSON text that SQLite takes apart, because binding every value of a large
     * table one by one costs far more than the write itself. A few hundred rows of which a path is
     * not valid UTF-8, which JSON cannot hold, are bound value by value instead, so every path is
     * written as it is on the disk.
     *
     * @param list<list<int|string|null>> $rows
     * @return Result<null>
     */
    private function insertRows(string $insert, int $columns, array $rows, string $context): Result
    {
        $select = [];
        for ($column = 0; $column < $columns; $column++) {
            $select[] = 'json_extract(value, \'$[' . $column . ']\')';
        }
        $fromJson = ' SELECT ' . implode(', ', $select) . ' FROM json_each(:rows)';
        foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
            $json = Json::encodeValue($chunk);
            if ($json !== null) {
                /* sql-identifier: $insert is a literal of this class, and $fromJson reads each column by its number */
                $written = $this->runner->execute($insert . $fromJson, [':rows' => [$json, SQLITE3_TEXT]], $context, LogCategory::forClass(self::class));
            } else {
                $values = self::tuples($chunk);
                /* sql-identifier: $insert is a literal of this class */
                $written = $this->runner->execute($insert . ' VALUES ' . $values->sql, $values->bindings, $context, LogCategory::forClass(self::class));
            }
            if ($written->isFailure()) {
                return $written;
            }
        }

        return Result::success();
    }

    /** @return Result<null> */
    private function flushFound(): Result
    {
        if ($this->found === []) {
            return Result::success();
        }
        $rows = $this->found;
        $this->found = [];

        return $this->insertRows('INSERT INTO temp.run_found (path, accepted)', 2, $rows, 'RunList found write');
    }

    /** @return Result<null> */
    private function flushListed(): Result
    {
        if ($this->listed === []) {
            return Result::success();
        }
        $rows = $this->listed;
        $this->listed = [];

        return $this->insertRows('INSERT INTO temp.run_list (path, title, grp, dir)', 4, $rows, 'RunList list write');
    }

    /**
     * @param list<string> $statements
     * @return Result<null>
     */
    private function each(array $statements, string $context): Result
    {
        foreach ($statements as $sql) {
            /* sql-identifier: each statement is a literal of this class */
            $done = $this->runner->execute($sql, [], 'RunList ' . $context, LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success();
    }

    /**
     * The values as `:r0, :r1` with their bindings, for an `IN` list.
     *
     * @param list<int|string> $values
     */
    private static function list(array $values): SqlFragment
    {
        $rows = self::tuples(array_map(static fn(int|string $value): array => [$value], $values));

        return new SqlFragment(str_replace(['(', ')'], '', $rows->sql), $rows->bindings);
    }

    /**
     * The rows as `(:r0, :r1), (:r2, :r3)` with their bindings, an integer, a real number, and a
     * null each bound as one.
     *
     * @param list<list<int|float|string|null>> $rows
     */
    private static function tuples(array $rows): SqlFragment
    {
        $tuples = [];
        $bindings = [];
        $n = 0;
        foreach ($rows as $row) {
            $names = [];
            foreach ($row as $value) {
                $name = ':r' . $n++;
                $names[] = $name;
                $bindings[$name] = [$value, match (true) {
                    $value === null => SQLITE3_NULL,
                    is_int($value) => SQLITE3_INTEGER,
                    is_float($value) => SQLITE3_FLOAT,
                    default => SQLITE3_TEXT,
                }];
            }
            $tuples[] = '(' . implode(', ', $names) . ')';
        }

        return new SqlFragment(implode(', ', $tuples), $bindings);
    }
}
