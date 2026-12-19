<?php

declare(strict_types=1);

namespace Tests\Support\Migration;

use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\StepWatch;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use Tests\Support\Logging\SpyLogger;

/**
 * Runs one step under the real {@see StepWatch} in a child process, as the update runs a schema
 * step: `half` holds a little more than half of the memory_limit and lets it go, `out` holds
 * memory until PHP stops the process, `half-then-small` runs a step that holds next to nothing
 * after a step that held more than half in small rows and kept a few of them, `far` asks for four times the limit at once, and `time`
 * runs until PHP's time limit stops it. The watch's failure goes to a {@see MigrationState} file,
 * and the log lines are printed as JSON lines, the last one from PHP's shutdown.
 */
final class StepWatchRuns
{
    public static function run(string $mode, string $statePath): void
    {
        $logger = new SpyLogger();
        $state = new MigrationState($statePath);
        $watch = new StepWatch($logger, (string) ini_get('memory_limit'));
        $watch->arm(static function (MigrationStep $step, string $reason) use ($logger, $state): void {
            // The update's process resolves its event flusher here, which takes a few megabytes.
            $room = str_repeat('x', 8 * 1024 * 1024);
            unset($room);
            $logger->error('Migration step to v' . $step->targetVersion() . ' (' . $step->describe() . ') failed: ' . $reason);
            $state->markFailed(354, 354, 356, $step->describe(), $reason)->log(new ResultHandler($logger), __METHOD__);
            self::print($logger);
        });
        $step = new class ($mode) implements MigrationStep {
            /** @var list<string> What a step keeps after it ends. */
            public static array $kept = [];

            public function __construct(private readonly string $mode) {}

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
                if ($this->mode === 'far') {
                    // One allocation four times the limit, which PHP refuses at once.
                    $held = str_repeat('x', 4 * (int) ini_get('memory_limit') * 1024 * 1024);
                    unset($held);
                }
                if ($this->mode === 'time') {
                    // A fatal error that is not memory: PHP's time limit ends the step.
                    set_time_limit(1);
                    $until = microtime(true) + 30;
                    while (microtime(true) < $until) {
                        $spin = hash('sha256', (string) microtime(true));
                    }
                }
                $held = [];
                $limit = (int) ini_get('memory_limit') * 1024 * 1024;
                while ($this->mode === 'out' || memory_get_usage() < $limit * 0.6) {
                    if ($this->mode === 'half-then-small') {
                        // Rows of a few hundred bytes, one of each 512 kept after the step, as a
                        // step's statements and caches outlive it, which keeps PHP holding the
                        // pages the rest stood on.
                        for ($row = 0; $row < 1024; $row++) {
                            $held[] = str_repeat('x', 400);
                        }
                        self::$kept[] = $held[array_key_last($held) - 511];
                        self::$kept[] = $held[array_key_last($held)];
                    } else {
                        // Pieces of 256 KB, which PHP packs seven to its 2 MB chunk, where a piece
                        // of 1 MB took a chunk of its own.
                        $held[] = str_repeat('x', 256 * 1024);
                    }
                }
                unset($held);

                return Result::success('Held and let go.', LogLevel::Debug);
            }
        };
        $watch->run($step, static fn(): Result => $step->apply(new SqliteConnection(':memory:'), self::noDdl(), $logger))->log(new ResultHandler($logger), __METHOD__);
        if ($mode === 'half-then-small') {
            // A step that holds next to nothing, after the step that held more than half.
            $small = new class implements MigrationStep {
                public function targetVersion(): int
                {
                    return 356;
                }

                public function describe(): string
                {
                    return 'A step that holds next to nothing';
                }

                /** @return Result<null> */
                public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
                {
                    return Result::success('Held nothing.', LogLevel::Debug);
                }
            };
            $watch->run($small, static fn(): Result => $small->apply(new SqliteConnection(':memory:'), self::noDdl(), $logger))->log(new ResultHandler($logger), __METHOD__);
        }
        self::print($logger);
    }

    private static function print(SpyLogger $logger): void
    {
        foreach ($logger->entries as $entry) {
            echo json_encode(['level' => $entry['level']->name, 'message' => $entry['message']]), "\n";
        }
        $logger->entries = [];
    }

    private static function noDdl(): SchemaDdlOperations
    {
        return (new \ReflectionClass(SchemaDdlOperations::class))->newInstanceWithoutConstructor();
    }
}
