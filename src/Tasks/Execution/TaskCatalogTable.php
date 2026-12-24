<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * Keeps `runtime.tasks` equal to the registry and every script the tasks folder has held, so
 * a query over `jobs` can join a label to a key. The table is derived data in `runtime.db`,
 * and nothing in the app reads it.
 *
 * The web kernel and the background runner, which start every run, call {@see sync()} when they
 * boot, and a probe run calls it after recording its answers. A task worker does not, because it
 * reads only the class of the run it runs, from {@see TaskDefinitionCache}, which the same call
 * keeps current. It writes only when the stored rows differ, so a call on an unchanged install
 * costs one read.
 */
class TaskCatalogTable
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $statementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly ?TaskDefinitionCache $definitionCache = null,
        private readonly ?ResultHandler $resultHandler = null,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->statementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Brings the table, and the task definitions file that a task worker and the background runner
     * read, up to the registry.
     *
     * @return Result<int> The number of rows written, 0 when the table already matched.
     */
    public function sync(): Result
    {
        // Only a reading of the classes is written. The background runner takes the definitions from
        // the file while it is current, and one that finds none reads the classes and writes them,
        // so the runner after it finds them.
        if ($this->definitionCache !== null && $this->resultHandler !== null) {
            $definitions = $this->taskRegistry->userTaskDefinitions();
            if (!$this->taskRegistry->readUserTasksFromFile()) {
                $this->definitionCache->write($definitions)->log($this->resultHandler, __METHOD__);
            }
        }

        $wanted = [];
        foreach ($this->taskRegistry->declaredScripts() as $definition) {
            $wanted[$definition->getKey()] = [$definition->handle(), $definition->getLabel(), $definition->getCategory()];
        }
        foreach ($this->taskRegistry->all() as $key => $definition) {
            $wanted[$key] = [$definition->handle(), $definition->getLabel(), $definition->getCategory()];
        }
        ksort($wanted);

        $stored = $this->statementRunner->fetchAll(
            'SELECT task_key, handle, label, category FROM "runtime"."tasks" ORDER BY task_key',
            [],
            'readTasks',
            LogCategory::forClass(self::class),
        );
        if ($stored->isFailure()) {
            return $stored;
        }
        $current = [];
        foreach ($stored->getValue() as $row) {
            $current[RowCast::string($row['task_key'] ?? null)] = [
                RowCast::string($row['handle'] ?? null),
                RowCast::string($row['label'] ?? null),
                RowCast::string($row['category'] ?? null),
            ];
        }
        if ($current === $wanted) {
            return Result::successWithInt(0, 'runtime.tasks matches the registry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->transactionRunner->runImmediateOnKey(RuntimeDatabase::SCHEMA_ALIAS, 'tasks', 'task_key', function () use ($wanted): bool {
            if ($this->db->exec('DELETE FROM "runtime"."tasks"') === false) {
                return false;
            }
            $insert = $this->db->prepare('INSERT INTO "runtime"."tasks" (task_key, handle, label, category) VALUES (:key, :handle, :label, :category)');
            if ($insert === false) {
                $this->logger->error('Could not prepare the runtime.tasks insert: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                return false;
            }
            foreach ($wanted as $key => [$handle, $label, $category]) {
                $insert->reset();
                $insert->bindValue(':key', $key, SQLITE3_TEXT);
                $insert->bindValue(':handle', $handle, SQLITE3_TEXT);
                $insert->bindValue(':label', $label, SQLITE3_TEXT);
                $insert->bindValue(':category', $category, SQLITE3_TEXT);
                if ($insert->execute() === false) {
                    $insert->close();
                    return false;
                }
            }
            $insert->close();
            return true;
        }, 'syncTasks');
        if ($written === false) {
            return Result::databaseFailure('Could not rewrite runtime.tasks: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('runtime.tasks rewritten with ' . CountFormatter::withNoun(count($wanted), 'task', 'tasks') . '.', LogCategory::forClass(self::class));
        return Result::successWithInt(count($wanted), 'runtime.tasks rewritten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
