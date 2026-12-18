<?php

declare(strict_types=1);

namespace App\Tasks\Naming;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\TaskRegistry;

/**
 * Gives every name Tabularr made from a task's label the task's label now, so a renamed task
 * needs no schema step. A preset, a schedule, or a trigger whose `name_kind` is set holds such a
 * name, and {@see GeneratedName::draw()} makes it from the text around the label and the label.
 * A name a person gave has no kind and is never read here.
 *
 * The stored name is written rather than drawn each time it is shown, because every list, sort,
 * search, unique index, settings file, and notification reads it. A drawn name that another
 * preset of the same task, or another trigger, already holds would break the unique index, so
 * that row keeps the name it has and follows once the other name is gone, as the schema steps
 * that renamed such names before left it. A row of a task this version does not know keeps its
 * name too.
 *
 * The web server and the background runner call {@see sync()} when they start, beside
 * {@see \App\Tasks\Execution\TaskPresetBuiltInSync}. It writes only the rows whose name differs,
 * so a start with no renamed task costs three reads.
 */
class GeneratedNameSync
{
    /** Each table that holds a generated name, with its name column and the column a name is unique within. */
    private const array TABLES = [
        'task_presets' => ['name' => 'preset_name', 'unique_within' => 'task_key'],
        'triggers'     => ['name' => 'name', 'unique_within' => null],
        'schedules'    => ['name' => 'schedule_name', 'unique_within' => false],
    ];

    private readonly SqliteStatementRunner $statementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {
        $db = $mainDatabase->getDb();
        $this->statementRunner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<int> The number of names written, 0 when every one already holds its task's label. */
    public function sync(): Result
    {
        $category = LogCategory::forClass(self::class);
        $owed = $this->owed();
        if ($owed->isFailure()) {
            return $owed;
        }
        if ($owed->getValue() === 0) {
            return Result::successWithInt(0, 'Every name Tabularr made holds its task\'s name.', LogLevel::Debug)->withCategory($category);
        }

        // Another process may have written them since the read, so the rows are read again
        // under the write lock.
        $written = $this->transactionRunner->runSavepoint(function (): Result {
            $total = 0;
            foreach (array_keys(self::TABLES) as $table) {
                $done = $this->writeTable($table);
                if ($done->isFailure()) {
                    return $done;
                }
                $total += $done->getValue();
            }

            return Result::successWithInt($total, 'Names written.', LogLevel::Debug);
        }, 'syncGeneratedNames')->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $written;
        }
        $count = $written->getValue();
        $count = is_int($count) ? $count : 0;

        return Result::successWithInt($count, $count . ' names Tabularr made took their task\'s name now.', LogLevel::Info)->withCategory($category);
    }

    /**
     * How many rows hold a name that differs from the one their task's label draws now.
     *
     * @return Result<int>
     */
    private function owed(): Result
    {
        $owed = 0;
        foreach (array_keys(self::TABLES) as $table) {
            $rows = $this->rows($table);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $drawn = $this->drawn($row);
                if ($drawn !== null && $drawn !== RowCast::string($row['stored'] ?? null)) {
                    $owed++;
                }
            }
        }

        return Result::successWithInt($owed, 'Generated names compared with their tasks.', LogLevel::Debug);
    }

    /** @return Result<int> */
    private function writeTable(string $table): Result
    {
        $rows = $this->rows($table);
        if ($rows->isFailure()) {
            return $rows;
        }
        $nameColumn = self::TABLES[$table]['name'];
        $within = self::TABLES[$table]['unique_within'];
        $taken = $within === false ? null : $this->takenNames($table, $nameColumn, $within);
        if ($taken !== null && $taken->isFailure()) {
            return $taken;
        }
        /** @var array<string, int> $names lowercased name, with the task key in front when names are unique per task */
        $names = $taken?->getValue() ?? [];

        $written = 0;
        foreach ($rows->getValue() as $row) {
            $stored = RowCast::string($row['stored'] ?? null);
            $drawn = $this->drawn($row);
            if ($drawn === null || $drawn === $stored) {
                continue;
            }
            $scope = is_string($within) ? RowCast::string($row['task_key'] ?? null) . "\n" : '';
            if ($within !== false && isset($names[$scope . mb_strtolower($drawn)]) && mb_strtolower($drawn) !== mb_strtolower($stored)) {
                $this->logger->debug(sprintf('The name "%s" stays, because another row holds "%s".', LogText::name($stored), LogText::name($drawn)), LogCategory::forClass(self::class));
                continue;
            }
            /* sql-identifier: $table and $nameColumn come from self::TABLES */
            $done = $this->statementRunner->execute(
                'UPDATE ' . $table . ' SET ' . $nameColumn . ' = :name WHERE id = :id',
                [':name' => [$drawn, SQLITE3_TEXT], ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER]],
                'writeGeneratedName',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            unset($names[$scope . mb_strtolower($stored)]);
            $names[$scope . mb_strtolower($drawn)] = RowCast::int($row['id'] ?? null);
            $written++;
        }

        return Result::successWithInt($written, 'Names written in ' . $table . '.', LogLevel::Debug);
    }

    /**
     * The rows of a table that hold a name Tabularr made.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function rows(string $table): Result
    {
        $nameColumn = self::TABLES[$table]['name'];

        /* sql-identifier: $table and $nameColumn come from self::TABLES */
        return $this->statementRunner->fetchAll(
            'SELECT id, task_key, ' . $nameColumn . ' AS stored, name_kind, name_prefix, name_suffix FROM ' . $table . ' WHERE name_kind IS NOT NULL ORDER BY id',
            [],
            'generatedNames',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every name of a table, lowercased, with the task key in front where names are unique per task.
     *
     * @return Result<array<string, int>>
     */
    private function takenNames(string $table, string $nameColumn, ?string $within): Result
    {
        /* sql-identifier: $table, $nameColumn, and $within come from self::TABLES */
        $rows = $this->statementRunner->fetchAll(
            'SELECT id, ' . ($within ?? "''") . ' AS scope, ' . $nameColumn . ' AS name FROM ' . $table,
            [],
            'takenNames',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $names = [];
        foreach ($rows->getValue() as $row) {
            $scope = $within === null ? '' : RowCast::string($row['scope'] ?? null) . "\n";
            $names[$scope . mb_strtolower(RowCast::string($row['name'] ?? null))] = RowCast::int($row['id'] ?? null);
        }

        return Result::successWithArray($names, 'Names read.', LogLevel::Debug);
    }

    /**
     * The name a row's task's label draws now, or null for a task this version does not know.
     *
     * @param array<string, mixed> $row
     */
    private function drawn(array $row): ?string
    {
        $generated = GeneratedName::fromStored($row['name_kind'] ?? null, $row['name_prefix'] ?? null, $row['name_suffix'] ?? null);
        $label = $this->taskRegistry->get(RowCast::string($row['task_key'] ?? null))?->getLabel() ?? '';

        return $generated === null || $label === '' ? null : $generated->draw($label);
    }
}
