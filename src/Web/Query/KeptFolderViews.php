<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunEndCount;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\Changes\RunStartBuild;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaInfo\MainVideoStream;

/**
 * Keeps the files and folders of a Folder view across a scan's writes, so a page of the view counts
 * only the files that changed since it was last read rather than the whole view. A Posters view
 * keeps its matches the same way, each title a folder of its files, see {@see copyFolders()}.
 *
 * A view's count is otherwise kept under a stamp or change counts that every commit of a scan
 * moves, so each page opened while a scan runs counted the view again, which took 2 to 6 seconds on
 * a library of more than 500,000 files. A kept view holds, in runtime.db, the number of its files in each
 * folder, spelled byte for byte, and the folder each of its files was counted in, see
 * {@see \App\Core\Database\Schema\RuntimeSchema::keptFolderViewStatements()}. A page reads the files
 * that changed since from {@see MediaChangeJournal} and from the file ids above the highest the
 * view saw, runs each of them through the view's filter again, and moves each file that left the
 * view, joined it, or moved to another folder, so the counts stay those of a full count.
 *
 * The journal covers what a file's own row, its general MediaInfo row, its video, audio, and text
 * tracks, its media item, its title, and its item's entry link hold. A view whose filter reads any of those tables more than once, as a rule over a title's other
 * files does, other than the clause that leaves out the files of hidden work folders, which reads
 * only the file's own row, and the cover image test, which reads only the file's own video tracks,
 * or reads a column the journal does not watch, or a TEMP table, is not kept, and is
 * counted as it was before. Any other table its filter reads is kept by its change count, see
 * {@see TableChangeCounts}: a write to it leaves the view stale, which a page then counts the usual
 * way until the next build.
 *
 * A view is built as a task run starts when a page read it in the last day, see
 * {@see buildBeforeRun()}, the first time it is counted while a run is running when no page read it
 * before, or as a run ends for the views the run end counts, because a build reads every file of
 * the view once, about 2 seconds for a million files, and with no run writing, the usual stored
 * counts answer as fast. A page that built the view while the run's writes went on took up to 5
 * seconds on a library of more than 500,000 files, so the run builds it before its first write. Each build
 * fills TEMP tables in one read of the database, so its files and its journal mark agree, and then
 * copies them to runtime.db in a short write. The caller holds the view's {@see FolderCountLock},
 * so one worker builds or brings up to date a view at a time.
 */
class KeptFolderViews implements RunEndCount, RunStartBuild
{
    /** How often, at most, a page writes that it read a view, so a run knows the views read in the last day. */
    private const int READ_NOTE_SECONDS = 3600;

    /** How long ago a page read a view that a run still builds as it starts. */
    private const int BUILD_READ_WITHIN_SECONDS = 86_400;
    /** The TEMP table of the ids of the files that changed, which {@see FolderGroupQueryBuilder::buildMembershipQuery()} reads. */
    public const string CHANGED_TABLE = 'kept_folder_changed';

    /** The TEMP table of the changed files the view shows now, each with its folder, see {@see move()}. */
    private const string CHANGED_NOW = 'kept_folder_changed_now';

    /** The TEMP table of the changed files that left the folder the view counted them in, see {@see move()}. */
    private const string CHANGED_LEFT = 'kept_folder_changed_left';

    private const string BUILD_FILES = 'kept_folder_build_files';

    private const string BUILD_DIRS = 'kept_folder_build_dirs';

    private const string BUILD_MEMBERS = 'kept_folder_build_members';

    /**
     * The clause {@see MediaTableWhereBuilder::libraryScopeCondition()} writes to leave out the files
     * of hidden work folders, which reads the row of the file it tests under another name.
     */
    private const string HIDDEN_LIBRARIES_CLAUSE = '/mf\.id NOT IN \(SELECT hidden\.id FROM media_files hidden INDEXED BY idx_media_files_library_live WHERE hidden\.library_id IN \([0-9,]+\) AND hidden\.deleted_at IS NULL\)/';

    /**
     * The start of the test {@see MainVideoStream::sqlCondition()} writes for whether another video
     * track of the same file makes a still image a cover image. It reads the video tracks again,
     * but only those of the file it tests, whose every write the journal names.
     */
    private const string SAME_FILE_TRACKS_CLAUSE = '/FROM mediainfo_video_tracks ' . MainVideoStream::OTHER_TRACK_ALIAS
        . ' WHERE ' . MainVideoStream::OTHER_TRACK_ALIAS . '\.media_file_id = \w+\.media_file_id/';

    /** What {@see apply()} says when a table the journal does not cover has changed. */
    private const string FIXED_MOVED = 'fixed moved';

    /** What {@see apply()} says when the view must be built again. */
    private const string REBUILD = 'rebuild';

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    /** @var array<string, true> The query hashes this worker found a journal cannot keep. */
    private array $refused = [];

    /** @var array<string, array{hash: string, at: float}> The views this worker wrote that a page read, and when, on the monotonic clock. */
    private array $noted = [];

    private bool $tempReady = false;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionChangeProbe $probe,
        private readonly RunningWriters $writers,
        private readonly MonotonicClock $clock,
        private readonly FolderCountLock $lock,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * The files and folders of the view `$key`, read from the view kept of it after the files that
     * changed since were applied, or built now when `$build` says so or a task run is running, or
     * null when the view is not kept and is not built now, when its filter cannot be kept, or when a
     * read failed, and then the caller counts the view.
     *
     * `$membership` builds the view's {@see FolderGroupQueryBuilder::buildMembershipQuery()}, of
     * every file with false and of the changed files with true. The text and bindings of the first
     * say which filter the kept view holds, so a view whose filter or hidden libraries changed is
     * built again rather than read.
     *
     * A page's read, `$pageRead` true, is also written down once an hour at most, with both
     * queries, so a run that starts within a day builds the view before its writes, see
     * {@see buildBeforeRun()}. The count a task run makes as it ends passes false, because nobody
     * opened the view then, and a read it wrote would keep the run building the view before every
     * later run long after the last person opened it.
     *
     * @param \Closure(bool): BuiltQuery $membership
     * @return array{total_files: int, total_dirs: int}|null
     */
    public function totals(string $key, \Closure $membership, bool $build = false, bool $pageRead = true): ?array
    {
        $full = $membership(false);
        $hash = self::hashOf($full);
        if (isset($this->refused[$hash])) {
            return null;
        }
        if ($pageRead) {
            $this->noteRead($key, $hash, $full, $membership);
        }

        return $this->keptTotals($key, $hash, $full, $membership, $build);
    }

    /**
     * Builds, as a task run starts, each view a page read in the last day that is not kept, is
     * stale, or must be built again, and brings each other one up to date, from the queries the
     * page wrote, while holding the view's {@see FolderCountLock} as the page does. The run's
     * writes have not begun, so its first pages read the kept view rather than build it while
     * the run writes. A view whose filter the journal cannot keep is forgotten, so no later run
     * tries it again.
     */
    public function buildBeforeRun(): void
    {
        $category = LogCategory::forClass(self::class);
        $rows = $this->ok($this->runner->fetchAll(
            'SELECT view_key, full_sql, full_bindings_json, changed_sql, changed_bindings_json FROM "runtime"."cache_folder_view_reads"
             WHERE read_at >= :since ORDER BY read_at DESC LIMIT :max',
            [':since' => [time() - self::BUILD_READ_WITHIN_SECONDS, SQLITE3_INTEGER], ':max' => [SettingsRegistry::KEPT_FOLDER_VIEWS_MAX, SQLITE3_INTEGER]],
            'kept folder views read in the last day',
            $category,
        ));
        foreach ($rows ?? [] as $row) {
            $key = RowCast::string($row['view_key'] ?? null);
            $full = self::storedQuery(RowCast::string($row['full_sql'] ?? null), RowCast::string($row['full_bindings_json'] ?? null));
            $changed = self::storedQuery(RowCast::string($row['changed_sql'] ?? null), RowCast::string($row['changed_bindings_json'] ?? null));
            if ($full === null || $changed === null) {
                $this->forgetRead($key);
                continue;
            }
            $hash = self::hashOf($full);
            $startedAt = $this->clock->now();
            $totals = $this->lock->run($key, fn(): ?array => $this->keptTotals($key, $hash, $full, static fn(bool $changedOnly): BuiltQuery => $changedOnly ? $changed : $full, true));
            if ($totals === null && isset($this->refused[$hash])) {
                $this->forgetRead($key);
                continue;
            }
            $this->logger->debug(sprintf(
                NameMark::fromStars('Kept *Folder* view made ready as the run starts in %.2fms (files=%s).'),
                ($this->clock->now() - $startedAt) * 1000,
                $totals === null ? 'none' : CountFormatter::format($totals['total_files']),
            ), $category);
        }
    }

    /**
     * Writes that a page read the view `$key`, with the queries a run builds it from, when this
     * worker has not written it within {@see READ_NOTE_SECONDS} or its filter changed.
     *
     * @param \Closure(bool): BuiltQuery $membership
     */
    private function noteRead(string $key, string $hash, BuiltQuery $full, \Closure $membership): void
    {
        $now = time();
        $at = $this->clock->now();
        $noted = $this->noted[$key] ?? null;
        if ($noted !== null && $noted['hash'] === $hash && $noted['at'] > $at - self::READ_NOTE_SECONDS) {
            return;
        }
        $changed = $membership(true);
        $written = $this->unlessBusy(fn(): bool => $this->ok($this->runner->execute(
            'INSERT INTO "runtime"."cache_folder_view_reads" (view_key, full_sql, full_bindings_json, changed_sql, changed_bindings_json, read_at)
             VALUES (:key, :full_sql, :full_bindings_json, :changed_sql, :changed_bindings_json, :now)
             ON CONFLICT (view_key) DO UPDATE SET full_sql = excluded.full_sql, full_bindings_json = excluded.full_bindings_json,
                 changed_sql = excluded.changed_sql, changed_bindings_json = excluded.changed_bindings_json, read_at = excluded.read_at',
            [
                ':key' => [$key, SQLITE3_TEXT],
                ':full_sql' => [$full->sql, SQLITE3_TEXT],
                ':full_bindings_json' => [Json::encodeValue($full->bindings) ?? '{}', SQLITE3_TEXT],
                ':changed_sql' => [$changed->sql, SQLITE3_TEXT],
                ':changed_bindings_json' => [Json::encodeValue($changed->bindings) ?? '{}', SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_INTEGER],
            ],
            'kept folder view read noted',
            LogCategory::forClass(self::class),
        )) !== null, 'note kept folder view read');
        if ($written === true) {
            $this->noted[$key] = ['hash' => $hash, 'at' => $at];
        }
    }

    /** Forgets that a page read the view `$key`, so no run builds it. */
    private function forgetRead(string $key): void
    {
        unset($this->noted[$key]);
        $this->unlessBusy(fn(): bool => $this->ok($this->runner->execute(
            'DELETE FROM "runtime"."cache_folder_view_reads" WHERE view_key = :key',
            [':key' => [$key, SQLITE3_TEXT]],
            'kept folder view read forgotten',
            LogCategory::forClass(self::class),
        )) !== null, 'forget kept folder view read');
    }

    /** The hash that says which filter a kept view holds, of the query of every file it keeps. */
    private static function hashOf(BuiltQuery $full): string
    {
        return sha1($full->sql . "\n" . (Json::encodeValue($full->bindings) ?? ''));
    }

    /**
     * The query `$sql` with the bindings `$json` that {@see noteRead()} wrote, or null when they
     * are not in that shape.
     */
    private static function storedQuery(string $sql, string $json): ?BuiltQuery
    {
        $error = null;
        $decoded = Json::decodeValue($json, $error);
        if ($sql === '' || !is_array($decoded)) {
            return null;
        }
        $bindings = [];
        foreach ($decoded as $name => $binding) {
            if (!is_string($name) || !is_array($binding) || !array_key_exists(0, $binding) || !is_int($binding[1] ?? null)) {
                return null;
            }
            $value = $binding[0];
            if ($value !== null && !is_int($value) && !is_float($value) && !is_string($value)) {
                return null;
            }
            $bindings[$name] = [$value, $binding[1]];
        }

        return new BuiltQuery($sql, $bindings);
    }

    /**
     * The totals of {@see totals()} once the query's hash is known and the read is written down.
     *
     * @param \Closure(bool): BuiltQuery $membership
     * @return array{total_files: int, total_dirs: int}|null
     */
    private function keptTotals(string $key, string $hash, BuiltQuery $full, \Closure $membership, bool $build): ?array
    {
        if (isset($this->refused[$hash])) {
            return null;
        }
        $view = $this->find($key);
        if ($view !== null && $view['query_hash'] === $hash && !$view['stale']) {
            $applied = $this->apply($view, $membership(true));
            if (is_array($applied)) {
                return $applied;
            }
            if ($applied === null) {
                return null;
            }
            if ($applied === self::FIXED_MOVED && !$build) {
                $this->markStale($view['id']);

                return null;
            }
        } elseif ($view !== null && $view['stale'] && !$build) {
            return null;
        }
        if (!$build && !$this->writers->anyRunning()) {
            return null;
        }
        $fixed = $this->fixedTables($full);
        if ($fixed === null) {
            $this->refused[$hash] = true;
            $this->logger->debug(NameMark::fromStars('This *Folder* view reads what the journal of changed files does not cover, so its count is not kept across writes.'), LogCategory::forClass(self::class));

            return null;
        }

        return $this->build($key, $hash, $full, $fixed);
    }

    /**
     * The change counts of the tables the view reads that the journal does not cover, read now, or
     * null when the view reads a journaled table more than once or reads a column of one the journal
     * does not watch, or reads a table no change count covers. A TEMP table or view adds the counts
     * it was filled at, such as a filter set or a rollup {@see SharedQuerySets} stores, so a write to
     * what the set read moves them, and one no count covers is null. A kept Flat view order asks the
     * same of its query, see {@see KeptFlatOrders}.
     *
     * @return array<string, int>|null
     */
    public function fixedTables(BuiltQuery $full): ?array
    {
        // The clause that leaves out the hidden work folders' files reads media_files again, but
        // only the row of the file it tests, see MediaTableWhereBuilder::libraryScopeCondition(),
        // the cover image test reads only the video tracks of the file it tests, and the tests of a
        // value that waits read only the general row of the file they test, see WaitingMediaInfo.
        $ownRows = preg_replace([self::HIDDEN_LIBRARIES_CLAUSE, self::SAME_FILE_TRACKS_CLAUSE, ...WaitingMediaInfo::JOURNAL_COVERED_TESTS], '', $full->sql) ?? $full->sql;
        foreach (array_keys(MediaChangeJournal::TABLES) as $table) {
            if (preg_match_all('/\b' . $table . '\b/', $ownRows) > 1) {
                return null;
            }
        }
        $reads = $this->probe->readsOf([$full->sql]);
        if ($reads === null) {
            return null;
        }
        $fixed = [];
        foreach ($reads as $table => $columns) {
            $dot = strpos($table, '.');
            $schema = $dot === false ? '' : substr($table, 0, $dot);
            $name = $dot === false ? $table : substr($table, $dot + 1);
            if (($schema === 'main' || $schema === '') && isset(MediaChangeJournal::TABLES[$name])) {
                foreach (array_keys($columns) as $column) {
                    if (!self::journaled($name, $column)) {
                        return null;
                    }
                }

                continue;
            }
            // Each reader of such a table reads the row of the file it tests.
            if (($schema === 'main' || $schema === '') && in_array($name, MediaChangeJournal::FOLLOWS_A_FILES_MEDIAINFO, true)) {
                continue;
            }
            $fixed[$table] = $columns;
        }
        if ($fixed === []) {
            return [];
        }

        return $this->probe->countsOfReads($fixed);
    }

    /** Whether a change of `$column` of the journaled `$table` writes a row of the journal. */
    private static function journaled(string $table, string $column): bool
    {
        $spec = MediaChangeJournal::TABLES[$table];
        if ($column === '' || in_array(strtolower($column), ['rowid', 'oid', '_rowid_'], true) || in_array($column, $spec['columns'], true) || $column === $spec['key']) {
            return true;
        }
        $from = TableChangeCounts::GENERATED[$table][$column] ?? null;

        return $from !== null && array_diff($from, $spec['columns']) === [];
    }

    /**
     * Brings the kept view up to date from the journal, in one write of runtime.db that reads the
     * main database at one moment, and gives its totals, {@see FIXED_MOVED} when a table the journal
     * does not cover changed, {@see REBUILD} when the journal no longer holds every change since the
     * view was read or holds more than a build costs, or null when a read or a write failed.
     *
     * @param array{id: int, journal_token: string, journal_seq: int, file_seq: int, fixed: array<string, int>, total_files: int, total_dirs: int, read_at: int} $view
     * @return array{total_files: int, total_dirs: int}|string|null
     */
    private function apply(array $view, BuiltQuery $changed): array|string|null
    {
        if ($view['fixed'] !== []) {
            $counts = $this->probe->countsBefore();
            if ($counts === null || !ConnectionChangeProbe::unchanged($view['fixed'], $counts)) {
                return self::FIXED_MOVED;
            }
        }
        $totals = ['total_files' => $view['total_files'], 'total_dirs' => $view['total_dirs']];
        // A view no write reached since is read without a write, and its read time is written
        // once a day, which is all the pruning needs.
        $marks = $this->journalMarks();
        if ($marks === null) {
            return null;
        }
        if ($marks['token'] === $view['journal_token'] && $marks['journal'] === $view['journal_seq'] && $marks['files'] === $view['file_seq'] && $marks['pruned'] <= $view['journal_seq']) {
            $readAt = time();
            if ($view['read_at'] < $readAt - 86400) {
                $this->unlessBusy(fn(): bool => $this->ok($this->runner->execute(
                    'UPDATE "runtime"."cache_folder_views" SET read_at = :now WHERE id = :id',
                    [':now' => [$readAt, SQLITE3_INTEGER], ':id' => [$view['id'], SQLITE3_INTEGER]],
                    'kept folder view read',
                    LogCategory::forClass(self::class),
                )) !== null, 'note kept folder view read time');
            }

            return $totals;
        }
        if (!$this->ensureTempTables()) {
            return null;
        }
        $startedAt = $this->clock->now();
        $moved = 0;
        $outcome = $this->unlessBusy(function () use ($view, $changed, $totals, &$moved): array|string|false {
            $marks = $this->journalMarks();
            if ($marks === null) {
                return false;
            }
            // A new token means a restore brought back other files, none of which the journal names.
            if ($marks['token'] !== $view['journal_token'] || $view['journal_seq'] < $marks['pruned'] || $view['journal_seq'] > $marks['journal'] || $view['file_seq'] > $marks['files']) {
                return self::REBUILD;
            }
            if ($view['journal_seq'] !== $marks['journal'] || $view['file_seq'] !== $marks['files']) {
                // A row of a title or a media item stands for every file of it, so the cap counts
                // the files the rows name rather than the rows.
                $files = $this->fillChanged($view['journal_seq'], $marks['journal'], $view['file_seq'], $marks['files']);
                if ($files === null) {
                    return false;
                }
                if ($files > SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES) {
                    return self::REBUILD;
                }
                $moves = $this->move($view['id'], $changed, $totals);
                if ($moves === null) {
                    return false;
                }
                ['totals' => $totals, 'moved' => $moved] = $moves;
            }
            $written = $this->ok($this->runner->execute(
                'UPDATE "runtime"."cache_folder_views" SET journal_seq = :journal, file_seq = :files, total_files = :total_files, total_dirs = :total_dirs, read_at = :now WHERE id = :id',
                [
                    ':journal' => [$marks['journal'], SQLITE3_INTEGER],
                    ':files' => [$marks['files'], SQLITE3_INTEGER],
                    ':total_files' => [$totals['total_files'], SQLITE3_INTEGER],
                    ':total_dirs' => [$totals['total_dirs'], SQLITE3_INTEGER],
                    ':now' => [time(), SQLITE3_INTEGER],
                    ':id' => [$view['id'], SQLITE3_INTEGER],
                ],
                'kept folder view applied',
                LogCategory::forClass(self::class),
            ));

            return $written === null ? false : $totals;
        }, 'apply kept folder view');
        if (!is_array($outcome)) {
            return is_string($outcome) ? $outcome : null;
        }
        $outcome = self::totalsOf($outcome);
        $this->logger->debug(sprintf(
            NameMark::fromStars('Kept *Folder* view brought up to date in %.2fms (moved=%s files=%s dirs=%s).'),
            ($this->clock->now() - $startedAt) * 1000,
            CountFormatter::format($moved),
            CountFormatter::format($outcome['total_files']),
            CountFormatter::format($outcome['total_dirs']),
        ), LogCategory::forClass(self::class));

        return $outcome;
    }

    /**
     * Fills the TEMP table {@see CHANGED_TABLE} with the ids of the files the journal names after
     * `$journalFrom` up to `$journalTo`, the files of the media items and titles it names, and the
     * files above `$fileAbove` up to `$fileHighest`, and gives how many it holds, or null when a
     * statement failed. A kept Flat view order reads the same files, see {@see KeptFlatOrders}.
     *
     * It stops once it holds one more file than {@see SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES},
     * because the caller then builds the view again rather than read the changed files, so a
     * journal whose rows stand for the files of a whole library costs no more than that cap. A row
     * of a title stands for every file of the title, and the initial scan after a purge fills in
     * thousands of new titles that stand for hundreds of thousands of files, so the rows alone say
     * nothing about the work. Each statement adds only files the table does not hold yet, each once,
     * so the number it adds is the number of new files, and a statement that adds as many as it was
     * left room for has found more than the cap.
     */
    public function fillChanged(int $journalFrom, int $journalTo, int $fileAbove, int $fileHighest): ?int
    {
        if (!$this->ensureTempTables()) {
            return null;
        }
        $category = LogCategory::forClass(self::class);
        $changedTable = 'temp.' . self::CHANGED_TABLE;
        /* sql-identifier: the TEMP table is a class constant */
        if ($this->ok($this->runner->execute("DELETE FROM {$changedTable}", [], 'kept folder view changed files cleared', $category)) === null) {
            return null;
        }
        $range = [':from' => [$journalFrom, SQLITE3_INTEGER], ':to' => [$journalTo, SQLITE3_INTEGER]];
        $sources = [
            ['SELECT ref_id AS id FROM media_changes WHERE seq > :from AND seq <= :to AND kind = ' . MediaChangeJournal::FILE, $range],
            ['SELECT mf.id AS id FROM media_changes j JOIN media_files mf ON mf.media_item_id = j.ref_id WHERE j.seq > :from AND j.seq <= :to AND j.kind = ' . MediaChangeJournal::ITEM, $range],
            ['SELECT mf.id AS id FROM media_changes j JOIN media_items mi ON mi.media_title_id = j.ref_id JOIN media_files mf ON mf.media_item_id = mi.id WHERE j.seq > :from AND j.seq <= :to AND j.kind = ' . MediaChangeJournal::TITLE, $range],
            ['SELECT id FROM media_files WHERE id > :above AND id <= :highest', [':above' => [$fileAbove, SQLITE3_INTEGER], ':highest' => [$fileHighest, SQLITE3_INTEGER]]],
        ];
        $files = 0;
        foreach ($sources as [$source, $bindings]) {
            $room = SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES + 1 - $files;
            /* sql-identifier: the TEMP table is a class constant and each source a literal */
            $added = $this->ok($this->runner->execute(
                "INSERT INTO {$changedTable} (id) SELECT DISTINCT s.id FROM ({$source}) s WHERE s.id NOT IN (SELECT id FROM {$changedTable}) LIMIT :room",
                $bindings + [':room' => [$room, SQLITE3_INTEGER]],
                'kept folder view changed files',
                $category,
            ));
            if ($added === null) {
                return null;
            }
            $files += $added;
            if ($added >= $room) {
                break;
            }
        }

        return $files;
    }

    /**
     * Moves the files of {@see CHANGED_TABLE} in the kept view: each file that left the view or
     * moved to another folder comes off the folder it was counted in, the folders left empty go,
     * and each file that joined the view or moved is counted in its folder now. It gives the view's
     * totals after and how many files it moved, or null when a statement failed.
     *
     * Every step is one statement over TEMP tables, so the files never pass through PHP, and the
     * memory a catch-up takes does not grow with the number of files that changed. A catch-up that
     * read them into PHP arrays ran a web worker out of its 256 MB on a large library.
     *
     * @param array{total_files: int, total_dirs: int} $totals
     * @return array{totals: array{total_files: int, total_dirs: int}, moved: int}|null
     */
    private function move(int $viewId, BuiltQuery $changed, array $totals): ?array
    {
        $category = LogCategory::forClass(self::class);
        $view = [':view' => [$viewId, SQLITE3_INTEGER]];
        $now = 'temp.' . self::CHANGED_NOW;
        $left = 'temp.' . self::CHANGED_LEFT;
        $members = '"runtime"."cache_folder_view_members"';
        $dirs = '"runtime"."cache_folder_view_dirs"';
        $steps = [
            'cleared' => ["DELETE FROM {$now}", []],
            'cleared left' => ["DELETE FROM {$left}", []],
            // Each changed file the view shows now, with its folder.
            'now' => ["INSERT INTO {$now} (file_id, directory) SELECT file_id, directory FROM ({$changed->sql})", $changed->bindings],
            // Each changed file the view counted in a folder it is no longer in, with that folder.
            'left' => ["INSERT INTO {$left} (file_id, dir_id)
                SELECT m.file_id, m.dir_id FROM temp." . self::CHANGED_TABLE . " c CROSS JOIN {$members} m CROSS JOIN {$dirs} d
                 WHERE m.view_id = :view AND m.file_id = c.id AND d.id = m.dir_id
                   AND NOT EXISTS (SELECT 1 FROM {$now} n WHERE n.file_id = m.file_id AND n.directory = d.directory)", $view],
            'members left' => ["DELETE FROM {$members} WHERE view_id = :view AND file_id IN (SELECT file_id FROM {$left})", $view],
            'folders lost files' => ["UPDATE {$dirs} SET files = {$dirs}.files - l.lost
                FROM (SELECT dir_id, COUNT(*) AS lost FROM {$left} GROUP BY dir_id) l WHERE {$dirs}.id = l.dir_id", []],
            'empty folders' => ["DELETE FROM {$dirs} WHERE view_id = :view AND files <= 0", $view],
            // What stays is the files that joined the view or moved, because a file still counted
            // is in the folder it was counted in.
            'unmoved' => ["DELETE FROM {$now} WHERE EXISTS (SELECT 1 FROM {$members} m WHERE m.view_id = :view AND m.file_id = {$now}.file_id)", $view],
        ];
        $counts = [];
        foreach ($steps as $step => [$sql, $bindings]) {
            /* sql-identifier: the TEMP and runtime tables are class constants and the query is the builder's */
            $counts[$step] = $this->ok($this->runner->execute($sql, $bindings, 'kept folder view ' . $step, $category));
            if ($counts[$step] === null) {
                return null;
            }
        }
        /* sql-identifier: the TEMP and runtime tables are class constants */
        $newDirs = $this->ok($this->runner->fetchScalarInt(
            "SELECT COUNT(DISTINCT n.directory) FROM {$now} n WHERE NOT EXISTS (SELECT 1 FROM {$dirs} d WHERE d.view_id = :view AND d.directory = n.directory)",
            $view,
            'kept folder view new folders',
            $category,
        ));
        if ($newDirs === null) {
            return null;
        }
        $joins = [
            'folders gained files' => ["INSERT INTO {$dirs} (view_id, directory, files) SELECT :view, directory, COUNT(*) FROM {$now} WHERE true GROUP BY directory
                ON CONFLICT (view_id, directory) DO UPDATE SET files = files + excluded.files", $view],
            'files joined' => ["INSERT INTO {$members} (view_id, file_id, dir_id) SELECT :view, n.file_id, d.id FROM {$now} n JOIN {$dirs} d ON d.view_id = :view AND d.directory = n.directory WHERE true
                ON CONFLICT (view_id, file_id) DO UPDATE SET dir_id = excluded.dir_id", $view],
            'cleared after' => ["DELETE FROM {$now}", []],
            'cleared left after' => ["DELETE FROM {$left}", []],
        ];
        foreach ($joins as $step => [$sql, $bindings]) {
            /* sql-identifier: the TEMP and runtime tables are class constants */
            $counts[$step] = $this->ok($this->runner->execute($sql, $bindings, 'kept folder view ' . $step, $category));
            if ($counts[$step] === null) {
                return null;
            }
        }
        // Every step ran and gave its count, or the method returned above.
        $leftFiles = $counts['left'] ?? 0;
        $joined = $counts['files joined'] ?? 0;
        $totals['total_files'] += $joined - $leftFiles;
        $totals['total_dirs'] += $newDirs - ($counts['empty folders'] ?? 0);

        return ['totals' => $totals, 'moved' => $leftFiles + $joined];
    }

    /**
     * Builds the view from every file its filter keeps: TEMP tables are filled in one read of the
     * database with the journal's marks, and then copied to runtime.db in place of what the view
     * held, and the view read longest ago makes room when more than
     * {@see SettingsRegistry::KEPT_FOLDER_VIEWS_MAX} are kept.
     *
     * @param array<string, int> $fixed
     * @return array{total_files: int, total_dirs: int}|null
     */
    private function build(string $key, string $hash, BuiltQuery $full, array $fixed): ?array
    {
        if (!$this->ensureTempTables()) {
            return null;
        }
        $startedAt = $this->clock->now();
        $category = LogCategory::forClass(self::class);
        $marks = $this->transactions->runImmediateOn('temp', self::BUILD_FILES, function () use ($full, $category): array|false {
            $marks = $this->journalMarks();
            if ($marks === null) {
                return false;
            }
            $statements = [
                ['DELETE FROM temp.' . self::BUILD_MEMBERS, []],
                ['DELETE FROM temp.' . self::BUILD_DIRS, []],
                ['DELETE FROM temp.' . self::BUILD_FILES, []],
                ['INSERT INTO temp.' . self::BUILD_FILES . ' (file_id, directory) SELECT file_id, directory FROM (' . $full->sql . ')', $full->bindings],
                ['INSERT INTO temp.' . self::BUILD_DIRS . ' (directory, files) SELECT directory, COUNT(*) FROM temp.' . self::BUILD_FILES . ' GROUP BY directory', []],
                ['INSERT INTO temp.' . self::BUILD_MEMBERS . ' (file_id, dir_id) SELECT f.file_id, d.id FROM temp.' . self::BUILD_FILES . ' f JOIN temp.' . self::BUILD_DIRS . ' d ON d.directory = f.directory', []],
            ];
            foreach ($statements as [$sql, $bindings]) {
                /* sql-identifier: the TEMP tables are class constants and the query is the builder's */
                if ($this->ok($this->runner->execute($sql, $bindings, 'kept folder view build', $category)) === null) {
                    return false;
                }
            }

            return $marks;
        }, 'build kept folder view');
        if (!is_array($marks)) {
            return null;
        }
        $filledMs = ($this->clock->now() - $startedAt) * 1000;
        $fixedJson = Json::encodeValue((object) $fixed) ?? '{}';
        $totals = $this->unlessBusy(function () use ($key, $hash, $fixedJson, $marks, $category): array|false {
            $now = time();
            $rows = $this->ok($this->runner->executeReturning(
                'INSERT INTO "runtime"."cache_folder_views" (view_key, query_hash, fixed_json, journal_token, journal_seq, file_seq, total_files, total_dirs, stale, built_at, read_at)
                 VALUES (:key, :hash, :fixed, :token, :journal, :files, 0, 0, 0, :now, :now)
                 ON CONFLICT (view_key) DO UPDATE SET query_hash = excluded.query_hash, fixed_json = excluded.fixed_json, journal_token = excluded.journal_token, journal_seq = excluded.journal_seq,
                     file_seq = excluded.file_seq, stale = 0, built_at = excluded.built_at, read_at = excluded.read_at
                 RETURNING id',
                [
                    ':key' => [$key, SQLITE3_TEXT],
                    ':hash' => [$hash, SQLITE3_TEXT],
                    ':fixed' => [$fixedJson, SQLITE3_TEXT],
                    ':token' => [$marks['token'], SQLITE3_TEXT],
                    ':journal' => [$marks['journal'], SQLITE3_INTEGER],
                    ':files' => [$marks['files'], SQLITE3_INTEGER],
                    ':now' => [$now, SQLITE3_INTEGER],
                ],
                'kept folder view row',
                $category,
            ));
            $viewId = RowCast::int(($rows[0] ?? [])['id'] ?? null);
            if ($rows === null || $viewId === 0 || !$this->forgetRows([$viewId])) {
                return false;
            }
            $offset = $this->ok($this->runner->fetchScalarInt('SELECT COALESCE(MAX(id), 0) FROM "runtime"."cache_folder_view_dirs"', [], 'kept folder view folder IDs', $category));
            $totals = $this->ok($this->runner->fetchOne('SELECT COALESCE(SUM(files), 0) AS total_files, COUNT(*) AS total_dirs FROM temp.' . self::BUILD_DIRS, [], 'kept folder view totals', $category));
            if ($offset === null || $totals === null) {
                return false;
            }
            $bindings = [':view' => [$viewId, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]];
            $totals = ['total_files' => RowCast::int($totals['total_files'] ?? null), 'total_dirs' => RowCast::int($totals['total_dirs'] ?? null)];
            $statements = [
                ['INSERT INTO "runtime"."cache_folder_view_dirs" (id, view_id, directory, files) SELECT :offset + id, :view, directory, files FROM temp.' . self::BUILD_DIRS, $bindings],
                ['INSERT INTO "runtime"."cache_folder_view_members" (view_id, file_id, dir_id) SELECT :view, file_id, :offset + dir_id FROM temp.' . self::BUILD_MEMBERS . ' ORDER BY file_id', $bindings],
                ['UPDATE "runtime"."cache_folder_views" SET total_files = :total_files, total_dirs = :total_dirs WHERE id = :view', [
                    ':view' => [$viewId, SQLITE3_INTEGER],
                    ':total_files' => [$totals['total_files'], SQLITE3_INTEGER],
                    ':total_dirs' => [$totals['total_dirs'], SQLITE3_INTEGER],
                ]],
            ];
            foreach ($statements as [$sql, $bindings]) {
                /* sql-identifier: the TEMP tables are class constants */
                if ($this->ok($this->runner->execute($sql, $bindings, 'kept folder view copy', $category)) === null) {
                    return false;
                }
            }
            $oldest = $this->ok($this->runner->fetchColumnList(
                'SELECT id FROM "runtime"."cache_folder_views" ORDER BY read_at DESC, id DESC LIMIT -1 OFFSET :max',
                [':max' => [SettingsRegistry::KEPT_FOLDER_VIEWS_MAX, SQLITE3_INTEGER]],
                'kept folder views past the most',
                $category,
            ));
            if ($oldest === null || !$this->forgetRows(array_map(RowCast::int(...), $oldest), true)) {
                return false;
            }

            return $totals;
        }, 'store kept folder view');
        foreach ([self::BUILD_MEMBERS, self::BUILD_DIRS, self::BUILD_FILES] as $table) {
            $this->runner->execute('DELETE FROM temp.' . $table, [], 'kept folder view build cleared', $category)->log($this->resultHandler, __METHOD__);
        }
        $totals = is_array($totals) ? self::totalsOf($totals) : null;
        if ($totals === null) {
            return null;
        }
        $this->logger->debug(sprintf(
            NameMark::fromStars('Kept *Folder* view built in %.2fms (read=%.2fms files=%s dirs=%s).'),
            ($this->clock->now() - $startedAt) * 1000,
            $filledMs,
            CountFormatter::format($totals['total_files']),
            CountFormatter::format($totals['total_dirs']),
        ), $category);

        return $totals;
    }

    /**
     * Deletes the folders and files of the views `$viewIds`, and the views' rows too with `$views`.
     *
     * @param list<int> $viewIds
     */
    private function forgetRows(array $viewIds, bool $views = false): bool
    {
        $category = LogCategory::forClass(self::class);
        foreach ($viewIds as $viewId) {
            $bindings = [':view' => [$viewId, SQLITE3_INTEGER]];
            foreach (['cache_folder_view_members', 'cache_folder_view_dirs'] as $table) {
                /* sql-identifier: the two table names are literals */
                if ($this->ok($this->runner->execute('DELETE FROM "runtime"."' . $table . '" WHERE view_id = :view', $bindings, 'kept folder view forgotten', $category)) === null) {
                    return false;
                }
            }
            if ($views && $this->ok($this->runner->execute('DELETE FROM "runtime"."cache_folder_views" WHERE id = :view', $bindings, 'kept folder view dropped', $category)) === null) {
                return false;
            }
        }

        return true;
    }

    /** Marks the view stale, so no page reads it until a run end builds it again. */
    private function markStale(int $viewId): void
    {
        $this->unlessBusy(fn(): bool => $this->ok($this->runner->execute(
            'UPDATE "runtime"."cache_folder_views" SET stale = 1 WHERE id = :id',
            [':id' => [$viewId, SQLITE3_INTEGER]],
            'kept folder view stale',
            LogCategory::forClass(self::class),
        )) !== null, 'mark kept folder view stale');
        $this->logger->debug(NameMark::fromStars('A table the journal of changed files does not cover changed, so the kept *Folder* view is counted the usual way until a run end builds it again.'), LogCategory::forClass(self::class));
    }

    /**
     * The folders of the kept view `$key` that the rows from `$offset` to `$end` reach, in the order
     * a Folder view lists them, each with the position of its first row, the spelling of its name
     * that sorts first, its files, and the folders its name holds in other capital letters, or null
     * when the view is not kept, is stale, or holds another number of files than `$files`, the count
     * the same page read from it a moment before. A write that landed since is left to the next
     * page, as the count is, so the page's folders and its count agree. Only a page whose count
     * {@see totals()} answered reads them, because a view that could not be brought up to date,
     * such as while another connection held runtime.db, still holds the folders from before the
     * writes it missed, and a file moved from one folder to another keeps the number of files. A page reads them in place
     * of grouping every file of the view again, which took about 400 ms for a view of more than 500,000 files
     * after each commit of a scan, and up to 1.2 s while the commits went on.
     *
     * @return list<array{pos: int, label: string, count: int, spellings: int}>|null
     */
    public function window(string $key, int $files, int $offset, int $end): ?array
    {
        $view = $this->find($key);
        if ($view === null || $view['stale'] || $view['total_files'] !== $files) {
            return null;
        }
        $pos = 0;
        $groups = [];
        $read = $this->runner->fetchUntil(
            'SELECT MIN(directory) AS label, SUM(files) AS cnt, COUNT(*) AS spellings
             FROM "runtime"."cache_folder_view_dirs" INDEXED BY cache_folder_view_dirs_group
             WHERE view_id = :view GROUP BY directory COLLATE NOCASE ORDER BY directory COLLATE NOCASE',
            [':view' => [$view['id'], SQLITE3_INTEGER]],
            'kept folder view window',
            function (array $row) use (&$pos, &$groups, $offset, $end): bool {
                $count = RowCast::int($row['cnt'] ?? null);
                $spellings = max(1, RowCast::int($row['spellings'] ?? null));
                $groupEnd = $pos + $spellings + $count;
                if ($groupEnd > $offset) {
                    $groups[] = ['pos' => $pos, 'label' => RowCast::string($row['label'] ?? null), 'count' => $count, 'spellings' => $spellings];
                }
                $pos = $groupEnd;

                return $groupEnd < $end;
            },
            LogCategory::forClass(self::class),
        );

        return $this->ok($read) === null ? null : $groups;
    }

    /**
     * Writes each folder of the kept view `$key` with its number of files into the columns
     * `$folderColumn` and `$countColumn` of `$quotedTable`, a folder of no name as NULL, and says
     * whether it did, which it does not when the view is not kept, is stale, or holds another
     * number of files than `$files`, the count the caller read from it a moment before. A Posters
     * view fills its set's matches so, each title a folder, see
     * {@see TitleSetMaterializer}, in place of matching every file of the library again.
     *
     * The three names are the caller's constants, quoted.
     */
    public function copyFolders(string $key, int $files, string $quotedTable, string $folderColumn, string $countColumn): bool
    {
        $view = $this->find($key);
        if ($view === null || $view['stale'] || $view['total_files'] !== $files) {
            return false;
        }
        /* sql-identifier: the table and its columns are the caller's quoted constants */
        $copied = $this->runner->execute(
            'INSERT INTO ' . $quotedTable . ' (' . $folderColumn . ', ' . $countColumn . ")
             SELECT NULLIF(directory, ''), files FROM \"runtime\".\"cache_folder_view_dirs\" WHERE view_id = :view",
            [':view' => [$view['id'], SQLITE3_INTEGER]],
            'kept folder view folders copied',
            LogCategory::forClass(self::class),
        );

        return $this->ok($copied) !== null;
    }

    /**
     * The journal's token, its highest number, the highest file id, and the highest number
     * pruned, read in the caller's transaction.
     *
     * @return array{token: string, journal: int, files: int, pruned: int}|null
     */
    public function journalMarks(): ?array
    {
        $row = $this->ok($this->runner->fetchOne(
            "SELECT COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_changes'), 0) AS journal,
                    COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_files'), 0) AS files,
                    COALESCE((SELECT through FROM media_change_marks WHERE id = 1), 0) AS pruned,
                    COALESCE((SELECT token FROM media_change_marks WHERE id = 1), '') AS token",
            [],
            'kept folder view journal marks',
            LogCategory::forClass(self::class),
        ));

        return $row === null ? null : [
            'token' => RowCast::string($row['token'] ?? null),
            'journal' => RowCast::int($row['journal'] ?? null),
            'files' => RowCast::int($row['files'] ?? null),
            'pruned' => RowCast::int($row['pruned'] ?? null),
        ];
    }

    /**
     * The kept view `$key`, or null when none is kept or its row cannot be read.
     *
     * @return array{id: int, query_hash: string, journal_token: string, journal_seq: int, file_seq: int, fixed: array<string, int>, total_files: int, total_dirs: int, stale: bool, read_at: int}|null
     */
    private function find(string $key): ?array
    {
        $row = $this->ok($this->runner->fetchOne(
            'SELECT id, query_hash, fixed_json, journal_token, journal_seq, file_seq, total_files, total_dirs, stale, read_at FROM "runtime"."cache_folder_views" WHERE view_key = :key',
            [':key' => [$key, SQLITE3_TEXT]],
            'kept folder view',
            LogCategory::forClass(self::class),
        ));
        if ($row === null) {
            return null;
        }
        $error = null;
        $decoded = Json::decodeValue(RowCast::string($row['fixed_json'] ?? null), $error);
        if (!is_array($decoded)) {
            return null;
        }
        $fixed = [];
        foreach ($decoded as $table => $count) {
            if (!is_string($table) || !is_int($count)) {
                return null;
            }
            $fixed[$table] = $count;
        }

        return [
            'id' => RowCast::int($row['id'] ?? null),
            'query_hash' => RowCast::string($row['query_hash'] ?? null),
            'journal_token' => RowCast::string($row['journal_token'] ?? null),
            'journal_seq' => RowCast::int($row['journal_seq'] ?? null),
            'file_seq' => RowCast::int($row['file_seq'] ?? null),
            'fixed' => $fixed,
            'total_files' => RowCast::int($row['total_files'] ?? null),
            'total_dirs' => RowCast::int($row['total_dirs'] ?? null),
            'stale' => RowCast::int($row['stale'] ?? null) !== 0,
            'read_at' => RowCast::int($row['read_at'] ?? null),
        ];
    }

    /**
     * The totals a transaction of this class gave back.
     *
     * @param array<mixed> $value
     * @return array{total_files: int, total_dirs: int}
     */
    private static function totalsOf(array $value): array
    {
        return ['total_files' => RowCast::int($value['total_files'] ?? null), 'total_dirs' => RowCast::int($value['total_dirs'] ?? null)];
    }

    /**
     * Creates this connection's TEMP tables once. A caller whose transaction may roll back creates
     * them before it begins, because a rollback takes them away again.
     */
    public function ensureTempTables(): bool
    {
        if ($this->tempReady) {
            return true;
        }
        $statements = [
            'CREATE TEMP TABLE IF NOT EXISTS ' . self::CHANGED_TABLE . ' (id INTEGER PRIMARY KEY)',
            'CREATE TEMP TABLE IF NOT EXISTS ' . self::CHANGED_NOW . ' (file_id INTEGER PRIMARY KEY, directory TEXT NOT NULL)',
            'CREATE TEMP TABLE IF NOT EXISTS ' . self::CHANGED_LEFT . ' (file_id INTEGER PRIMARY KEY, dir_id INTEGER NOT NULL)',
            'CREATE TEMP TABLE IF NOT EXISTS ' . self::BUILD_FILES . ' (file_id INTEGER PRIMARY KEY, directory TEXT NOT NULL)',
            'CREATE TEMP TABLE IF NOT EXISTS ' . self::BUILD_DIRS . ' (id INTEGER PRIMARY KEY, directory TEXT NOT NULL UNIQUE, files INTEGER NOT NULL)',
            'CREATE TEMP TABLE IF NOT EXISTS ' . self::BUILD_MEMBERS . ' (file_id INTEGER PRIMARY KEY, dir_id INTEGER NOT NULL)',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: the TEMP tables are class constants */
            if ($this->ok($this->runner->execute($sql, [], 'kept folder view temp tables', LogCategory::forClass(self::class))) === null) {
                return false;
            }
        }
        $this->tempReady = true;

        return true;
    }

    /**
     * Deletes the views no page read for {@see SettingsRegistry::KEPT_FOLDER_VIEW_KEEP_DAYS} days,
     * and the reads a page wrote that long ago, and the views further behind the journal than a
     * build costs, and the journal's rows every kept
     * view has applied, or every row when no view is kept. The number of the last row deleted is
     * kept, so a view that applied fewer is built again rather than read.
     *
     * @return Result<int> How many rows of the journal it deleted.
     */
    public function prune(int $now): Result
    {
        $category = LogCategory::forClass(self::class);
        $deleted = 0;
        $done = $this->transactions->runImmediate(function () use ($now, $category, &$deleted): bool {
            $marks = $this->journalMarks();
            $old = $this->ok($this->runner->fetchColumnList(
                'SELECT id FROM "runtime"."cache_folder_views" WHERE read_at < :before OR journal_seq < :behind',
                [
                    ':before' => [$now - SettingsRegistry::KEPT_FOLDER_VIEW_KEEP_DAYS * 86_400, SQLITE3_INTEGER],
                    ':behind' => [($marks['journal'] ?? 0) - SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES, SQLITE3_INTEGER],
                ],
                'kept folder views to drop',
                $category,
            ));
            if ($marks === null || $old === null || !$this->forgetRows(array_map(RowCast::int(...), $old), true)) {
                return false;
            }
            $unread = $this->ok($this->runner->execute(
                'DELETE FROM "runtime"."cache_folder_view_reads" WHERE read_at < :before',
                [':before' => [$now - SettingsRegistry::KEPT_FOLDER_VIEW_KEEP_DAYS * 86_400, SQLITE3_INTEGER]],
                'kept folder view reads dropped',
                $category,
            ));
            if ($unread === null) {
                return false;
            }
            // A kept Flat view order applies the journal too, see KeptFlatOrders, and one no page
            // read for as long, or as far behind, is dropped with its files.
            $orders = [':before' => [$now - SettingsRegistry::KEPT_FOLDER_VIEW_KEEP_DAYS * 86_400, SQLITE3_INTEGER], ':behind' => [$marks['journal'] - SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES, SQLITE3_INTEGER]];
            $orderFiles = $this->ok($this->runner->execute('DELETE FROM "runtime"."cache_flat_order_files" WHERE order_id IN (SELECT id FROM "runtime"."cache_flat_orders" WHERE read_at < :before OR journal_seq < :behind)', $orders, 'kept flat view orders dropped', $category));
            $orderRows = $this->ok($this->runner->execute('DELETE FROM "runtime"."cache_flat_orders" WHERE read_at < :before OR journal_seq < :behind', $orders, 'kept flat view orders dropped', $category));
            if ($orderFiles === null || $orderRows === null) {
                return false;
            }
            $through = $this->ok($this->runner->fetchScalarInt(
                'SELECT COALESCE((SELECT MIN(seq) FROM (SELECT journal_seq AS seq FROM "runtime"."cache_folder_views" UNION ALL SELECT journal_seq FROM "runtime"."cache_flat_orders")), :journal)',
                [':journal' => [$marks['journal'], SQLITE3_INTEGER]],
                'kept folder views applied through',
                $category,
            ));
            if ($through === null) {
                return false;
            }
            $count = $this->ok($this->runner->execute('DELETE FROM media_changes WHERE seq <= :through', [':through' => [$through, SQLITE3_INTEGER]], 'journal of changed files pruned', $category));
            $mark = $this->ok($this->runner->execute('UPDATE media_change_marks SET through = MAX(through, :through) WHERE id = 1', [':through' => [$through, SQLITE3_INTEGER]], 'journal of changed files pruned mark', $category));
            $deleted = $count ?? 0;

            return $count !== null && $mark !== null;
        }, 'prune journal of changed files');
        if ($done !== true) {
            return Result::databaseFailure('The journal of changed files could not be pruned.')->withCategory($category);
        }

        return Result::successWithInt($deleted, 'Deleted ' . CountFormatter::withNoun($deleted, 'row', 'rows') . ' of the journal of changed files.', LogLevel::Debug)->withCategory($category);
    }

    /** Prunes the journal and the views no page reads any more as a task run ends, see {@see prune()}. */
    public function countAfterRun(): void
    {
        $this->prune(time())->log($this->resultHandler, __METHOD__);
    }

    /**
     * Runs `$write`, which writes runtime.db alone, in a transaction that waits at most
     * {@see SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS} for runtime.db's write lock, and answers
     * false without writing when another connection holds it longer, so a page answers from its own
     * count rather than wait out the whole busy timeout. Every caller treats false as a failed write.
     *
     * @template T
     * @param callable(): (T|false) $write
     * @return T|false
     */
    private function unlessBusy(callable $write, string $context): mixed
    {
        return $this->transactions->runImmediateOnUnlessBusy('runtime', 'cache_folder_views', $write, $context, SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS);
    }

    /**
     * The value of a successful `$result`, after it is logged, or null when it failed.
     *
     * @template T
     * @param Result<T> $result
     * @return T|null
     */
    private function ok(Result $result): mixed
    {
        $result->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : null;
    }
}
