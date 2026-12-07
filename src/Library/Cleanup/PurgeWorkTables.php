<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The TEMP tables a purge of a library, a library path, or the orphaned files works from, so the
 * files and titles of its scope stay in SQLite and only one batch of their ids reaches PHP.
 *
 * {@see FILES} holds every file the purge deletes, {@see ITEMS} the items of the files whose
 * identity goes with them, each with its title, and {@see TITLES} every title the purge may
 * delete. {@see LibraryDataPurger} fills them through the scope's repositories, which write
 * into them with the same predicates their reads use, takes one batch from them at a time, and
 * removes each batch in the transaction that deletes it, so a batch that rolls back stays.
 *
 * They are TEMP tables, so they belong to the one connection and vanish with it, and nothing
 * another process reads ever sees them.
 */
class PurgeWorkTables
{
    /** The files the purge deletes. */
    public const string FILES = 'purge_files';

    /** The items of the files whose identity the purge deletes, with the title of each. */
    public const string ITEMS = 'purge_items';

    /** The titles the purge may delete. */
    public const string TITLES = 'purge_titles';

    private const array CREATE = [
        'CREATE TEMP TABLE IF NOT EXISTS ' . self::FILES . ' (id INTEGER PRIMARY KEY)',
        'CREATE TEMP TABLE IF NOT EXISTS ' . self::ITEMS . ' (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)',
        'CREATE INDEX IF NOT EXISTS temp.' . self::ITEMS . '_title ON ' . self::ITEMS . ' (media_title_id)',
        'CREATE TEMP TABLE IF NOT EXISTS ' . self::TITLES . ' (id INTEGER PRIMARY KEY)',
        'DELETE FROM temp.' . self::FILES,
        'DELETE FROM temp.' . self::ITEMS,
        'DELETE FROM temp.' . self::TITLES,
    ];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Creates the tables when this connection has none and empties them, so a purge starts from
     * nothing whatever an earlier one on the same connection left.
     *
     * @return Result<null>
     */
    public function reset(): Result
    {
        foreach (self::CREATE as $sql) {
            /* sql-identifier: the TEMP tables are class constants */
            $done = $this->runner->execute($sql, [], 'reset the purge work tables', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The purge work tables are empty.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds the item of every staged file, with its title, and that title to the titles. Every
     * file of a library or a path purge takes its identity with it.
     *
     * @return Result<int> the items added
     */
    public function stageItemsOfStagedFiles(): Result
    {
        /* sql-identifier: the TEMP tables are class constants */
        return $this->stageItems(
            'INSERT OR IGNORE INTO temp.' . self::ITEMS . ' (id, media_title_id)
             SELECT mi.id, mi.media_title_id FROM temp.' . self::FILES . ' pf
               JOIN media_files mf ON mf.id = pf.id
               JOIN media_items mi ON mi.id = mf.media_item_id',
        );
    }

    /**
     * Adds every item of a staged title that a file names, and then every file of the staged
     * titles, live and removed alike. The orphan purge deletes a misfiled title with every file
     * on it, and the identity of an ordinary orphan stays.
     *
     * @return Result<int> the files added
     */
    public function stageFilesOfStagedTitles(): Result
    {
        /* sql-identifier: the TEMP tables are class constants */
        $items = $this->stageItems(
            'INSERT OR IGNORE INTO temp.' . self::ITEMS . ' (id, media_title_id)
             SELECT mi.id, mi.media_title_id FROM temp.' . self::TITLES . ' pt
               JOIN media_items mi ON mi.media_title_id = pt.id
              WHERE EXISTS (SELECT 1 FROM media_files mf WHERE mf.media_item_id = mi.id)',
        );
        if ($items->isFailure()) {
            return $items;
        }

        /* sql-identifier: the TEMP tables are class constants */
        return $this->runner->execute(
            'INSERT OR IGNORE INTO temp.' . self::FILES . ' (id)
             SELECT mf.id FROM temp.' . self::TITLES . ' pt
               JOIN media_items mi ON mi.media_title_id = pt.id
               JOIN media_files mf ON mf.media_item_id = mi.id',
            [],
            'stage the files of the staged titles',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many files and titles are left to purge.
     *
     * @return Result<array{files: int, titles: int}>
     */
    public function remaining(): Result
    {
        /* sql-identifier: the TEMP tables are class constants */
        $row = $this->runner->fetchOne(
            'SELECT (SELECT COUNT(*) FROM temp.' . self::FILES . ') AS files, (SELECT COUNT(*) FROM temp.' . self::TITLES . ') AS titles',
            [],
            'count the purge work tables',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithArray([
            'files'  => RowCast::int($row->getValue()['files'] ?? 0),
            'titles' => RowCast::int($row->getValue()['titles'] ?? 0),
        ], 'Purge work counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The next files to purge, lowest id first, at most `$limit` of them.
     *
     * @return Result<list<int>>
     */
    public function nextFiles(int $limit = SettingsRegistry::PURGE_FILE_BATCH): Result
    {
        /* sql-identifier: the TEMP table is a class constant */
        return $this->runner->fetchColumnList(
            'SELECT id FROM temp.' . self::FILES . ' ORDER BY id LIMIT :limit',
            [':limit' => [max(1, $limit), SQLITE3_INTEGER]],
            'next files to purge',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The next titles to purge, lowest id first, at most `$limit` of them.
     *
     * @return Result<list<int>>
     */
    public function nextTitles(int $limit = SettingsRegistry::PURGE_TITLE_BATCH): Result
    {
        /* sql-identifier: the TEMP table is a class constant */
        return $this->runner->fetchColumnList(
            'SELECT id FROM temp.' . self::TITLES . ' ORDER BY id LIMIT :limit',
            [':limit' => [max(1, $limit), SQLITE3_INTEGER]],
            'next titles to purge',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Takes purged files out of the work, in the transaction that deleted them.
     *
     * @param list<int> $fileIds
     * @return Result<int>
     */
    public function doneFiles(array $fileIds): Result
    {
        return $this->done(self::FILES, $fileIds);
    }

    /**
     * Takes purged titles out of the work, in the transaction that deleted them.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function doneTitles(array $titleIds): Result
    {
        return $this->done(self::TITLES, $titleIds);
    }

    /**
     * The entries linked to the staged items of `$titleIds`, which are the entries the purge's
     * own files reached. It is read before the items go, because their links go with them.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function entriesOfStagedItems(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        /* sql-identifier: the TEMP table is a class constant */
        return $this->runner->fetchColumnList(
            'SELECT DISTINCT mei.media_entry_id FROM temp.' . self::ITEMS . ' pi
               JOIN media_entry_items mei ON mei.media_item_id = pi.id
              WHERE pi.media_title_id IN (SELECT value FROM json_each(:title_ids))',
            [':title_ids' => [Json::encodeValue(array_values($titleIds)) ?? '[]', SQLITE3_TEXT]],
            'entries of the staged items',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Empties the tables, so a finished purge leaves nothing held on the connection.
     *
     * @return Result<null>
     */
    public function clear(): Result
    {
        foreach ([self::FILES, self::ITEMS, self::TITLES] as $table) {
            /* sql-identifier: the TEMP tables are class constants */
            $done = $this->runner->execute('DELETE FROM temp.' . $table, [], 'clear the purge work tables', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The purge work tables are clear.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    private function stageItems(string $sql): Result
    {
        /* sql-identifier: each caller passes a literal over the TEMP tables, which are class constants */
        $items = $this->runner->execute($sql, [], 'stage the items to purge', LogCategory::forClass(self::class));
        if ($items->isFailure()) {
            return $items;
        }
        /* sql-identifier: the TEMP tables are class constants */
        $titles = $this->runner->execute(
            'INSERT OR IGNORE INTO temp.' . self::TITLES . ' (id) SELECT DISTINCT media_title_id FROM temp.' . self::ITEMS,
            [],
            'stage the titles of the staged items',
            LogCategory::forClass(self::class),
        );

        return $titles->isFailure() ? $titles : $items;
    }

    /**
     * @param list<int> $ids
     * @return Result<int>
     */
    private function done(string $table, array $ids): Result
    {
        if ($ids === []) {
            return Result::successWithInt(0);
        }

        /* sql-identifier: the TEMP table is a class constant */
        return $this->runner->execute(
            'DELETE FROM temp.' . $table . ' WHERE id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [Json::encodeValue(array_values($ids)) ?? '[]', SQLITE3_TEXT]],
            'take purged rows out of the work',
            LogCategory::forClass(self::class),
        );
    }
}
