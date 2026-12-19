<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\StepWatch;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The watch hands a step that PHP stopped to what it was armed with, and once the walk disarmed
 * it, nothing holds the watch or what it was handed. Its shutdown function reaches the watch
 * through a slot, because PHP 8.6 frees the objects of the frames a fatal error ended before the
 * shutdown functions run, so the walk empties the slot itself, which lets go of the watch, its
 * logger and its log file, and the migrator with its database.
 * `StepWatchInAChildProcessTest` runs a real fatal error.
 */
final class StepWatchTest extends TestCase
{
    /** A fatal error that is not about memory, so the watch leaves the test's memory_limit alone. */
    private const array FATAL = ['type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => 'step.php', 'line' => 1];

    public function testAnArmedWatchHandsOnTheStepThatStopped(): void
    {
        $watch = new StepWatch(new SpyLogger(), '36M');
        $stopped = [];
        $watch->arm(static function (MigrationStep $step, string $reason) use (&$stopped): void {
            $stopped[] = [$step->targetVersion(), $reason];
        });

        $ran = $watch->run(self::step(), static function () use ($watch): Result {
            $watch->afterShutdown(self::FATAL);

            return Result::success('Ran.', LogLevel::Debug);
        });

        self::assertTrue($ran->isSuccess());
        self::assertSame([[355, 'The update ran longer than PHP lets it run, so PHP stopped it and the step changed nothing.']], $stopped);
    }

    public function testADisarmedWatchHoldsNothingOfTheWalk(): void
    {
        $watch = new StepWatch(new SpyLogger(), '36M');
        $walk = new \stdClass();
        $held = \WeakReference::create($walk);
        $stopped = 0;
        $watch->arm(static function () use ($walk, &$stopped): void {
            $stopped++;
            unset($walk);
        });

        $watch->disarm();
        unset($walk);

        self::assertNull($held->get(), 'The walk the watch was handed is gone once the walk let go of it.');
        $ran = $watch->run(self::step(), static function () use ($watch): Result {
            $watch->afterShutdown(self::FATAL);

            return Result::success('Ran.', LogLevel::Debug);
        });
        self::assertTrue($ran->isSuccess());
        self::assertSame(0, $stopped);
    }

    public function testADisarmedWatchIsHeldByNothing(): void
    {
        $watch = new StepWatch(new SpyLogger(), '36M');
        $watch->arm(static function (): void {});
        $held = \WeakReference::create($watch);

        $watch->disarm();
        unset($watch);

        self::assertNull($held->get(), 'The shutdown function no longer holds the watch and its logger.');
    }

    private static function step(): MigrationStep
    {
        return new class implements MigrationStep {
            public function targetVersion(): int
            {
                return 355;
            }

            public function describe(): string
            {
                return 'Giving each file its own line of versions';
            }

            /** @return Result<null> */
            public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
            {
                return Result::success('Nothing to do.', LogLevel::Debug);
            }
        };
    }
}
