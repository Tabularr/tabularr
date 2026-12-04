<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The values of a column {@see TitleColumnValues::isSlow()} names, read some titles at a time and
 * held by {@see PreparedSortFiles} until the sort that asked has read them, with the change
 * counts of what the steps read, so a set filled from them is kept while those counts hold.
 */
class TitleSortValues
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly PreparedSortFiles $files,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** Whether a sort by the column has to be prepared first, see {@see PreparedSortFiles::holds()}. */
    public function hasToBePrepared(string $columnKey, bool $ofOpenView): bool
    {
        return TitleColumnValues::isSlow($columnKey) && !$this->files->holds($columnKey, $ofOpenView);
    }

    /**
     * Reads the column's values for every title, see {@see PreparedSortFiles::prepare()}.
     *
     * @return Result<string>
     */
    public function prepare(string $columnKey, string $ticket): Result
    {
        return TitleColumnValues::isSlow($columnKey)
            ? $this->files->prepare($columnKey, $ticket, function () use ($columnKey): \Generator {
                return $this->steps($columnKey);
            })
            : Result::successWithString('ready', '', LogLevel::Debug);
    }

    /**
     * Writes the column's held values to a table of `id` and `v`, and answers the change counts
     * they were read at, or an empty list when no count covers what they read. The copy itself
     * reads no table of the database.
     *
     * @param string $table a quoted table name
     * @return Result<array<string, int>>
     */
    public function copyTo(string $table, string $columnKey): Result
    {
        $held = $this->files->held($columnKey);
        if ($held === null) {
            return Result::fileNotFoundFailure('The values of ' . $columnKey . ' are not held.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($held['lines'] as $line) {
            $copied = $this->sqliteStatementRunner->execute(
                /* sql-identifier: a quoted constant */
                'INSERT INTO ' . $table . ' (id, v) SELECT CAST(key AS INTEGER), value FROM json_each(:line)',
                [':line' => [$line, SQLITE3_TEXT]],
                'title sort values copy',
                LogCategory::forClass(self::class),
            );
            if ($copied->isFailure()) {
                return $copied;
            }
        }

        return Result::successWithArray($held['watched'] ?? [], 'Title sort values copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The steps, each reading one range of titles, which answer when they end the change counts
     * of what they read, read before the first step.
     *
     * @return \Generator<int, \Closure(): Result<string>, mixed, array<string, int>|null>
     */
    private function steps(string $columnKey): \Generator
    {
        $before = $this->connectionChangeProbe->countsBefore();
        $bounds = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT id FROM (SELECT id, ROW_NUMBER() OVER (ORDER BY id) AS n FROM media_titles) WHERE n % :step = 0 ORDER BY id',
            [':step' => [SettingsRegistry::TITLE_VALUES_STEP, SQLITE3_INTEGER]],
            'title sort steps',
            LogCategory::forClass(self::class),
        );
        if ($bounds->isFailure()) {
            yield static fn(): Result => $bounds;

            return null;
        }
        $after = 0;
        $texts = [];
        foreach ([...array_map(RowCast::int(...), $bounds->getValue()), PHP_INT_MAX] as $upTo) {
            $titles = [$after, $upTo];
            $sql = self::stepSql($columnKey, $titles);
            if ($sql === null) {
                yield static fn(): Result => Result::invalidArgumentFailure('Titles cannot be sorted by ' . $columnKey . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));

                return null;
            }
            $texts[] = $sql;
            yield fn(): Result => $this->read($sql);
            $after = $upTo;
        }

        return $this->connectionChangeProbe->watchedSince($before, $texts);
    }

    /**
     * The statement of one step, which answers its values as a JSON object by title id, or null
     * for a column titles cannot be sorted by.
     *
     * @param array{int, int} $titles
     */
    private static function stepSql(string $columnKey, array $titles): ?string
    {
        $sql = TitleColumnValues::sql($columnKey, '(' . TitleColumnValues::countedFilesSql($titles) . ')', $titles);

        return $sql === null ? null : 'SELECT json_group_object(id, v) AS line FROM (' . $sql . ') WHERE v IS NOT NULL';
    }

    /**
     * One step's values as a JSON object by title id.
     *
     * @return Result<string>
     */
    private function read(string $sql): Result
    {
        $read = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: the statement is built from the column catalog and two integers */
            $sql,
            [],
            'title sort values',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithString(RowCast::string($read->getValue()['line'] ?? null), '', LogLevel::Debug);
    }
}
