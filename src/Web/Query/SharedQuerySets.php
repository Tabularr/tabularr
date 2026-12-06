<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * Stores what the Media table builds for a request, its filter sets, rollups, folder structures,
 * the matches Additional Files reads, and the matches and sort values of the Posters view, in
 * runtime.db once for every web worker, so a worker that did not build one reads the one another
 * worker built rather than build it again.
 *
 * FrankenPHP runs two web workers or more, each with its own connection, and these were TEMP
 * tables of one connection. A page's first two requests often land one on each worker, so both
 * built the same set and the same rollup at the same moment, and a return to a filter landed on
 * the worker that had not built it about half the time and built it again, as the live log showed.
 *
 * A build is a row of `cache_query_sets` under its kind and key, with its rows in the tables of
 * {@see \App\Core\Database\Schema\RuntimeSchema::sharedQuerySetStatements()}. It holds while the
 * change count of every table its statements read stays where it was, see
 * {@see ConnectionChangeProbe::unchanged()}, which the caller checks, and while the change journal
 * keeps the token it was built under, which {@see find()} checks, because a restore gives the
 * journal a new token and may bring back counts a build was stored under. Only a build whose reads
 * every count covers is stored, because another worker can check no other. A build kept across a
 * restart is checked by the same counts before it is used.
 *
 * A worker reads a build through a TEMP view of its own connection, see {@see view()}, whose name
 * carries the build's id, so the statements the query builders write read it by a name as they
 * read a TEMP table. A newer build of a key is a new row, and an older row, or one past its kind's
 * cap, stays until nobody read it for {@see GRACE_SECONDS}, so a request on another worker that
 * read its id reads its rows to the end.
 *
 * Two workers that need one build at once take {@see FolderCountLock} on its key through
 * {@see alone()}: one builds it, and the other waits and finds it, or reads without it once the
 * wait passes the lock's limit, and never builds it a second time. A build fills TEMP tables in one
 * read of the main database, and copies them to runtime.db in one short write, so a long read
 * never holds runtime.db's write lock, which the background runner and the task workers take.
 *
 * @phpstan-type Shared = array{id: int, watched: array<string, int>, meta: array<string, mixed>, read_at: int}
 */
class SharedQuerySets
{
    /** A filter rule's keys, see {@see FilterSetMaterializer}. */
    public const string FILTER = 'filter';

    /** A filter rule that came back over its key cap, which holds no keys. */
    public const string OVER_CAP = 'filter over cap';

    /** A calculated field's rollup, see {@see CalculatedRollupMaterializer}. */
    public const string ROLLUP = 'rollup';

    /** The folders of a filtered Folder view, see {@see FolderStructureKeeper}. */
    public const string STRUCTURE = 'structure';

    /** The matches of a filter that Additional Files shows the other files of, see {@see AdditionalFilesMaterializer}. */
    public const string MATCHES = 'matches';

    /** The folders of a Folder view in the order of a column, see {@see FolderSetMaterializer}. */
    public const string FOLDER_ORDER = 'folder order';

    /** The titles a Posters view's filter matches, with how many files of each match, see {@see TitleSetMaterializer}. */
    public const string TITLE_MATCHES = 'title matches';

    /** The value of each title in a column the Posters view sorts by, see {@see TitleSetMaterializer}. */
    public const string TITLE_VALUES = 'title values';

    /**
     * What the name of the runtime.db table of a build starts with, for each kind whose build is a
     * table of its own, because its columns are its own, so a removed build drops its table.
     */
    private const array TABLE_PREFIXES = [
        self::ROLLUP => CalculatedRollupMaterializer::SHARED_PREFIX,
        self::TITLE_VALUES => TitleSetMaterializer::SHARED_VALUES_PREFIX,
    ];

    /**
     * How long a build stays after nobody read it, once a newer build of its key or its kind's cap
     * replaced it. A request reads its builds within that time, because {@see touch()} writes that
     * a build was read at most {@see TOUCH_SECONDS} after the read.
     */
    public const int GRACE_SECONDS = 120;

    /** How often, at most, a worker writes that it read a build. */
    private const int TOUCH_SECONDS = 30;

    /** How many TEMP views a connection keeps before it drops the ones made longest ago. */
    private const int VIEWS_KEPT = 64;

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    /** @var array<int, float> When this worker last wrote that it read each build, on the monotonic clock. */
    private array $touched = [];

    /** @var array<string, true> The TEMP views this worker made, made longest ago first. */
    private array $views = [];

    /** @param (\Closure(): int)|null $clock the Unix time, which a test sets */
    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MonotonicClock $monotonicClock,
        private readonly FolderCountLock $lock,
        private readonly ?\Closure $clock = null,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * The newest build of each of `$keys` stored under `$kind` with the journal's token now, by
     * key. A key with none is absent, and a failed read finds none.
     *
     * @param list<string> $keys
     * @return array<string, Shared>
     */
    public function find(string $kind, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $bindings = [':kind' => [$kind, SQLITE3_TEXT]];
        $names = [];
        foreach (array_values(array_unique($keys)) as $i => $key) {
            $bindings[':k' . $i] = [$key, SQLITE3_TEXT];
            $names[] = ':k' . $i;
        }
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the placeholders :k0, :k1 and on are named in the loop above */
            'SELECT id, set_key, watched_json, meta_json, read_at FROM "runtime"."cache_query_sets"'
                . ' WHERE kind = :kind AND set_key IN (' . implode(', ', $names) . ')'
                . ' AND journal_token = ' . self::TOKEN . ' ORDER BY id',
            $bindings,
            'find shared query sets',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        $found = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            $watched = self::decodedCounts(RowCast::string($row['watched_json'] ?? null));
            $error = null;
            $meta = Json::decodeValue(RowCast::string($row['meta_json'] ?? null), $error);
            if ($watched === null || !is_array($meta)) {
                continue;
            }
            /** @var array<string, mixed> $meta */
            $found[RowCast::string($row['set_key'] ?? null)] = [
                'id' => RowCast::int($row['id'] ?? null),
                'watched' => $watched,
                'meta' => $meta,
                'read_at' => RowCast::int($row['read_at'] ?? null),
            ];
        }

        return $found;
    }

    /**
     * Stores a build of `$key` under `$kind`, read at the change counts `$watched`, with `$meta`,
     * and runs `$copy` with its new id in the same write, which copies the build's rows from TEMP
     * tables, and then removes the builds no request reads any more past `$cap` builds of the kind.
     * Returns the new id, or null when the write failed, and then nothing was stored.
     *
     * @param array<string, int> $watched
     * @param array<string, mixed> $meta
     * @param (\Closure(int): bool)|null $copy
     */
    public function store(string $kind, string $key, array $watched, array $meta, ?\Closure $copy, int $cap): ?int
    {
        $category = LogCategory::forClass(self::class);
        $now = $this->now();
        $stored = $this->unlessBusy(function () use ($kind, $key, $watched, $meta, $copy, $cap, $now, $category): int|false {
            $inserted = $this->runner->executeReturning(
                'INSERT INTO "runtime"."cache_query_sets" (kind, set_key, journal_token, watched_json, meta_json, built_at, read_at)'
                    . ' VALUES (:kind, :key, ' . self::TOKEN . ', :watched, :meta, :now, :now) RETURNING id',
                [
                    ':kind' => [$kind, SQLITE3_TEXT],
                    ':key' => [$key, SQLITE3_TEXT],
                    ':watched' => [Json::encodeValue($watched) ?? '{}', SQLITE3_TEXT],
                    ':meta' => [Json::encodeValue($meta) ?? '{}', SQLITE3_TEXT],
                    ':now' => [$now, SQLITE3_INTEGER],
                ],
                'store shared query set',
                $category,
            )->log($this->resultHandler, __METHOD__);
            $id = $inserted->isSuccess() ? RowCast::int($inserted->getValue()[0]['id'] ?? null) : 0;
            // A false answer rolls the write back, so a build is stored whole or not at all.
            if ($id <= 0 || ($copy !== null && !$copy($id)) || $this->prune($kind, $cap, $now)->log($this->resultHandler, __METHOD__)->isFailure()) {
                return false;
            }

            return $id;
        }, 'store shared query set');
        if (!is_int($stored)) {
            $this->logger->debug('A shared query set could not be stored, so the next request builds it again.', $category);

            return null;
        }
        $this->touched[$stored] = $this->monotonicClock->now();

        return $stored;
    }

    /**
     * Writes `$meta` over what the build `$id` keeps beside its rows, with `$write` run in the same
     * write, which adds rows to it. Returns false when the write failed.
     *
     * @param array<string, mixed> $meta
     * @param (\Closure(): bool)|null $write
     */
    public function update(int $id, array $meta, ?\Closure $write = null): bool
    {
        $updated = $this->unlessBusy(function () use ($id, $meta, $write): bool {
            if ($write !== null && !$write()) {
                return false;
            }

            return $this->runner->execute(
                'UPDATE "runtime"."cache_query_sets" SET meta_json = :meta, read_at = :now WHERE id = :id',
                [':meta' => [Json::encodeValue($meta) ?? '{}', SQLITE3_TEXT], ':now' => [$this->now(), SQLITE3_INTEGER], ':id' => [$id, SQLITE3_INTEGER]],
                'update shared query set',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__)->isSuccess();
        }, 'update shared query set');

        return $updated === true;
    }

    /**
     * Writes that a request read the build `$id`, at most once in {@see TOUCH_SECONDS} for each
     * worker, so no other worker removes it while the request may still read it, and a cap removes
     * the build read longest ago.
     */
    public function touch(int $id): void
    {
        $now = $this->monotonicClock->now();
        if (isset($this->touched[$id]) && $now - $this->touched[$id] < self::TOUCH_SECONDS) {
            return;
        }
        $this->touched[$id] = $now;
        if (count($this->touched) > 4 * self::VIEWS_KEPT) {
            $this->touched = array_slice($this->touched, -self::VIEWS_KEPT, null, true);
        }
        $written = $this->unlessBusy(fn(): bool => $this->runner->execute(
            'UPDATE "runtime"."cache_query_sets" SET read_at = :now WHERE id = :id',
            [':now' => [$this->now(), SQLITE3_INTEGER], ':id' => [$id, SQLITE3_INTEGER]],
            'shared query set read',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__)->isSuccess(), 'note shared query set read');
        // A read time left out, because another connection held runtime.db or the write failed,
        // is written at the next read rather than half a minute later.
        if ($written !== true) {
            unset($this->touched[$id]);
        }
    }

    /**
     * Makes the TEMP view `$name` of `$select` on this connection when it is not there, so a
     * statement reads a build by a name. A view's name carries its build's id, so one name always
     * reads the same rows. Past {@see VIEWS_KEPT} views the ones made longest ago are dropped, but
     * never one of `$inUse`, which the open request reads, and never one made with `$evictable`
     * false, as a rollup's view, whose name stays while its build changes and whose owner drops it.
     * Returns false when the view could not be made.
     *
     * @param list<string> $inUse
     */
    public function view(string $name, string $select, array $inUse = [], bool $evictable = true): bool
    {
        $quoted = SqlIdentifier::quote($name)->quoted;
        $made = $this->runner->execute(
            /* sql-identifier: the view's name is quoted through SqlIdentifier and its SELECT is the caller's own text over runtime.db */
            'CREATE TEMP VIEW IF NOT EXISTS ' . $quoted . ' AS ' . $select,
            [],
            'shared query set view',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($made->isFailure()) {
            return false;
        }
        if (!$evictable) {
            return true;
        }
        unset($this->views[$name]);
        $this->views[$name] = true;
        foreach (array_keys($this->views) as $old) {
            if (count($this->views) <= self::VIEWS_KEPT) {
                break;
            }
            if (!in_array($old, $inUse, true) && $old !== $name) {
                $this->dropView($old);
            }
        }

        return true;
    }

    /** Drops the TEMP view `$name` of this connection. */
    public function dropView(string $name): void
    {
        unset($this->views[$name]);
        /* sql-identifier: the view's name is quoted through SqlIdentifier */
        $this->runner->execute('DROP VIEW IF EXISTS ' . SqlIdentifier::quote('temp.' . $name)->quoted, [], 'drop shared query set view', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Runs `$build` while no other worker builds `$key` of `$kind`, after waiting for one that
     * does, or `$otherwise` when the wait passes {@see FolderCountLock::WAIT_SECONDS}. `$build`
     * looks for the build again first, which the other worker stored if it finished meanwhile.
     *
     * @template T
     * @param \Closure(): T $build
     * @param \Closure(): T $otherwise
     * @return T
     */
    public function alone(string $kind, string $key, \Closure $build, \Closure $otherwise): mixed
    {
        return $this->lock->runAlone('shared ' . $kind . ' ' . $key, $build, $otherwise);
    }

    /**
     * Whether a build read at `$watched` still holds at the change counts `$now`.
     *
     * @param array<string, int> $watched
     * @param array<string, array{count: int, columns: list<string>|null}>|null $now
     */
    public static function holds(array $watched, ?array $now): bool
    {
        return $now !== null && ConnectionChangeProbe::unchanged($watched, $now);
    }

    /**
     * Removes the builds of `$kind` that nobody read for {@see GRACE_SECONDS}, when a newer build of
     * their key replaced them or they are past the newest `$cap` builds the kind's requests read,
     * with their rows and their tables, and every build of another journal token.
     *
     * @return Result<int>
     */
    private function prune(string $kind, int $cap, int $now): Result
    {
        $category = LogCategory::forClass(self::class);
        $gone = $this->runner->fetchAll(
            'SELECT id, kind, meta_json FROM "runtime"."cache_query_sets" s WHERE read_at < :old AND (journal_token <> ' . self::TOKEN
                . ' OR (kind = :kind AND (EXISTS (SELECT 1 FROM "runtime"."cache_query_sets" n WHERE n.kind = s.kind AND n.set_key = s.set_key AND n.id > s.id)'
                . ' OR id NOT IN (SELECT id FROM "runtime"."cache_query_sets" WHERE kind = :kind ORDER BY read_at DESC, id DESC LIMIT ' . max(1, $cap) . '))))',
            [':kind' => [$kind, SQLITE3_TEXT], ':old' => [$now - self::GRACE_SECONDS, SQLITE3_INTEGER]],
            'shared query sets to remove',
            $category,
        );
        if ($gone->isFailure() || $gone->getValue() === []) {
            return $gone->isFailure() ? $gone : Result::successWithInt(0, '', LogLevel::Debug);
        }
        $ids = [];
        foreach ($gone->getValue() as $row) {
            $ids[] = RowCast::int($row['id'] ?? null);
            $error = null;
            $meta = Json::decodeValue(RowCast::string($row['meta_json'] ?? null), $error);
            $table = is_array($meta) ? ($meta['table'] ?? null) : null;
            $prefix = self::TABLE_PREFIXES[RowCast::string($row['kind'] ?? null)] ?? null;
            if ($prefix !== null && is_string($table) && str_starts_with($table, $prefix)) {
                $dropped = $this->runner->execute(
                    /* sql-identifier: the build's table name is quoted through SqlIdentifier and starts with this app's own prefix */
                    'DROP TABLE IF EXISTS "runtime".' . SqlIdentifier::quote($table)->quoted,
                    [],
                    'remove shared table',
                    $category,
                );
                if ($dropped->isFailure()) {
                    return $dropped;
                }
            }
        }
        $list = implode(',', $ids);
        foreach (['cache_query_set_keys' => 'set_id', 'cache_query_set_groups' => 'set_id', 'cache_query_set_folders' => 'set_id', 'cache_query_sets' => 'id'] as $table => $column) {
            $removed = $this->runner->execute(
                /* sql-identifier: the table and column are this method's literals and the ids are integers */
                'DELETE FROM "runtime".' . SqlIdentifier::quote($table)->quoted . ' WHERE ' . $column . ' IN (' . $list . ')',
                [],
                'remove shared query sets',
                $category,
            );
            if ($removed->isFailure()) {
                return $removed;
            }
        }

        return Result::successWithInt(count($ids), '', LogLevel::Debug);
    }

    /**
     * Runs `$write`, which writes runtime.db alone, in a transaction that waits at most
     * {@see SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS} for runtime.db's write lock, and answers
     * false without writing when another connection holds it longer, so a request builds its set
     * again or reads it unstored rather than wait out the whole busy timeout.
     *
     * @template T
     * @param callable(): (T|false) $write
     * @return T|false
     */
    private function unlessBusy(callable $write, string $context): mixed
    {
        return $this->transactions->runImmediateOnUnlessBusy('runtime', 'cache_query_sets', $write, $context, SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS);
    }

    /** The Unix time a build is stored and read at, the same in every worker and after a restart. */
    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /** The change journal's token now, which a restore renews. */
    private const string TOKEN = "(SELECT COALESCE((SELECT token FROM main.media_change_marks WHERE id = 1), ''))";

    /** @return array<string, int>|null */
    private static function decodedCounts(string $json): ?array
    {
        $error = null;
        $decoded = Json::decodeValue($json, $error);
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }
        $counts = [];
        foreach ($decoded as $table => $count) {
            if (!is_string($table) || !is_int($count)) {
                return null;
            }
            $counts[$table] = $count;
        }

        return $counts;
    }
}
