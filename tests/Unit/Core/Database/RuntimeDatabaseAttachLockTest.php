<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The lock that {@see \App\Core\Database\RuntimeDatabase::ensureAttached()} takes on
 * runtime.db.lock is free while its ATTACH waits for a connection that holds runtime.db,
 * because the workers that start together would otherwise wait for each other's busy
 * timeouts one after another.
 */
final class RuntimeDatabaseAttachLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int CHILD_TIMEOUT_SECONDS = 60;

    public function testTheLockIsFreeWhileTheAttachWaitsForAHeldRuntimeDatabase(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-attach-lock');
        $runtimePath = $dir . '/runtime.db';

        $seed = new SqliteConnection($runtimePath);
        $seed->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::SCHEMA_VERSION);
        $seed->close();

        // A connection that holds the whole file, as the review's rig did, so an ATTACH from
        // another process waits out its busy timeout.
        $holder = new SqliteConnection($runtimePath);
        $holder->exec('PRAGMA locking_mode = EXCLUSIVE');
        $holder->exec('BEGIN EXCLUSIVE');
        $holder->exec('CREATE TABLE held (x)');

        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        $code = 'require $argv[1];'
            . '$main = new App\Core\Database\SqliteConnection(":memory:"); $main->busyTimeout(4000);'
            . '$runtime = new App\Core\Database\RuntimeDatabase(new Tests\Support\Logging\SpyLogger(), $argv[2]);'
            . 'fwrite(STDOUT, "attaching\n"); fflush(STDOUT);'
            . '$result = $runtime->ensureAttached($main); fwrite(STDOUT, $result->isSuccess() ? "attached" : "refused");';
        $child = new Process([PHP_BINARY, '-r', $code, $autoload, $dir]);
        $child->setTimeout(self::CHILD_TIMEOUT_SECONDS);
        $child->start();
        try {
            $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS;
            while (!str_contains($child->getOutput(), 'attaching') && $child->isRunning() && microtime(true) < $deadline) {
                usleep(20000);
            }
            self::assertStringContainsString('attaching', $child->getOutput(), $child->getErrorOutput());
            // Well inside the child's 4 second busy timeout, so its ATTACH is waiting now.
            usleep(800000);
            self::assertTrue($child->isRunning(), 'The ATTACH waits for the held file.');

            self::assertFalse(
                (new MigrationLock($runtimePath . '.lock'))->isHeldByAnother(),
                'The ATTACH waits without holding the lock, so another worker can make the file or walk the schema meanwhile.',
            );
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $child->wait();
        }
    }
}
