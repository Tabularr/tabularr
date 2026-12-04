<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\MemoRecounts;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Assert;

/**
 * Builds a real {@see SharedCounts} on a test's main database, which stands for one process: two
 * built on one database are two workers that share the store. A database without runtime.db
 * attached gets an empty one in memory with the store's table.
 */
trait SharedCountsOnTheDatabase
{
    /**
     * @param \Closure(): bool|bool $running whether a task run is running, read each time it is asked
     */
    protected function sharedCounts(MainDatabase $main, LoggerInterface $logger, \Closure|bool $running = false, ?MemoRecounts $recounts = null): SharedCounts
    {
        $db = $main->getDb();
        $attached = $db->query("SELECT 1 FROM pragma_database_list WHERE name = 'runtime'");
        Assert::assertNotFalse($attached);
        if ($attached->fetchArray() === false) {
            Assert::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"), $db->lastErrorMsg());
        }
        $attached->finalize();
        foreach (RuntimeSchema::sharedCountStatements() as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
        $results = new ResultHandler($logger);
        $writers = new class ($running) implements RunningWriters {
            /** @param \Closure(): bool|bool $running */
            public function __construct(private readonly \Closure|bool $running) {}

            public function anyRunning(): bool
            {
                return is_bool($this->running) ? $this->running : ($this->running)();
            }
        };

        return new SharedCounts($main, new SqliteRunnerFactory(), $logger, $results, new ConnectionChangeProbe($main, new SqliteRunnerFactory(), $logger, $results), $writers, $recounts ?? new MemoRecounts());
    }
}
