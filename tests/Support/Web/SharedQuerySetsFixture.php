<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Query\FolderCountLock;
use App\Web\Query\SharedQuerySets;
use PHPUnit\Framework\Assert;

/**
 * Attaches a runtime.db with the tables of {@see SharedQuerySets} to a test's connection, and
 * builds the store a worker reads it through. Two connections that attach one file are two web
 * workers that share their sets.
 */
final class SharedQuerySetsFixture
{
    /** Attaches `$path`, or a database in memory, as `runtime`, with the shared sets' tables. */
    public static function attach(SqliteConnection $db, string $path = ':memory:'): void
    {
        $attach = $db->prepare('ATTACH DATABASE :path AS runtime');
        Assert::assertNotFalse($attach);
        $attach->bindValue(':path', $path, SQLITE3_TEXT);
        Assert::assertNotFalse($attach->execute());
        $attach->close();
        self::tables($db);
    }

    /** Makes the shared sets' tables in the runtime.db `$db` attached, where they are missing. */
    public static function tables(SqliteConnection $db): void
    {
        foreach (RuntimeSchema::sharedQuerySetStatements() as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }

    /**
     * The store of a worker whose connection `$main` gives, with its locks in `$lockFolder`. A
     * connection with no runtime.db gets one in memory, and an attached one gets the shared sets'
     * tables, so a test of one worker needs no more.
     *
     * @param (\Closure(): int)|null $clock
     */
    public static function store(
        MainDatabase $main,
        LoggerInterface $logger,
        ?string $lockFolder = null,
        ?MonotonicClock $monotonicClock = null,
        ?\Closure $clock = null,
        float $waitSeconds = FolderCountLock::WAIT_SECONDS,
    ): SharedQuerySets {
        $db = $main->getDb();
        if ($db->querySingle("SELECT COUNT(*) FROM pragma_database_list WHERE name = 'runtime'") === 0) {
            self::attach($db);
        }
        self::tables($db);

        return new SharedQuerySets(
            $main,
            new SqliteRunnerFactory(),
            $logger,
            new ResultHandler($logger),
            $monotonicClock ?? new SystemMonotonicClock(),
            new FolderCountLock($lockFolder ?? sys_get_temp_dir() . '/tabularr-shared-sets-test', $waitSeconds),
            $clock,
        );
    }
}
