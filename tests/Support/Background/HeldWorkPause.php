<?php

declare(strict_types=1);

namespace Tests\Support\Background;

use App\Core\Background\WorkPause;
use App\Config\AppDataRoot;
use App\Core\Database\DatabaseCompaction;
use App\Core\Process\ProgramReplacement;
use PHPUnit\Framework\TestCase;

/** A {@see WorkPause} that stands, for a test of what waits for it, until {@see end()}. */
final class HeldWorkPause
{
    /** @param resource $lock */
    private function __construct(private $lock) {}

    /**
     * A database is compacted. A second handle on the lock file stands for the other process.
     *
     * @param ?int $sinceSeconds How long ago it began, for a test of what a web request does then.
     * @param ?string $database The database the other process says it holds now, `main` or `runtime`, an empty text for
     *                          none, or null when it says nothing.
     * @param int $pid The process that says so.
     * @return array{WorkPause, self}
     */
    public static function compacting(string $folder, ?int $sinceSeconds = null, ?string $database = null, int $pid = 0): array
    {
        $database === null
            ? @unlink($folder . '/' . AppDataRoot::DATABASE_COMPACTION_STATE)
            : file_put_contents($folder . '/' . AppDataRoot::DATABASE_COMPACTION_STATE, json_encode(['database' => $database, 'pid' => $pid]));
        $path = $folder . '/compaction.lock';
        $lock = fopen($path, 'c');
        TestCase::assertIsResource($lock);
        TestCase::assertTrue(flock($lock, LOCK_EX));

        if ($sinceSeconds !== null) {
            TestCase::assertTrue(touch($path, time() - $sinceSeconds));
        }

        return [new WorkPause(new DatabaseCompaction($path), self::noReplacement($folder), $sinceSeconds === null ? PHP_SAPI : 'frankenphp'), new self($lock)];
    }

    /** A package replaces the program. */
    public static function replacing(string $folder): WorkPause
    {
        file_put_contents($folder . '/replacing', time() . " 0\n");

        return new WorkPause(new DatabaseCompaction($folder . '/none.lock'), new ProgramReplacement($folder . '/replacing', onLinux: true));
    }

    /** Nothing holds the work back. */
    public static function none(string $folder): WorkPause
    {
        return new WorkPause(new DatabaseCompaction($folder . '/none.lock'), self::noReplacement($folder));
    }

    public function end(): void
    {
        flock($this->lock, LOCK_UN);
        fclose($this->lock);
    }

    private static function noReplacement(string $folder): ProgramReplacement
    {
        return new ProgramReplacement($folder . '/no-sign', onLinux: true);
    }
}
