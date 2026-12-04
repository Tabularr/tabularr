<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\Worker\MediaInfoReadCommand;
use App\MediaInfo\Worker\MediaInfoReadPool;
use Override;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** Builds a {@see MediaInfoReadPool} for a service test, reading with a stand-in program. */
final class MediaInfoReadPoolFactory
{
    /**
     * A pool that runs `$program` in place of mediainfo, such as PHP and a script. Without one
     * it runs PHP's own CLI, which a test that never reads a file does not start.
     */
    public static function reading(
        Config $config,
        LoggerInterface $logger,
        ?CommandLine $program = null,
        ?MonotonicClock $clock = null,
    ): MediaInfoReadPool {
        return self::over($logger, new MediaInfoReadCommand(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured([]),
            $config,
            $program ?? self::php(),
        ), $clock);
    }

    /** PHP's own CLI with `$code` to run and `--` before the arguments a read appends. */
    public static function php(string $code = 'exit(0);'): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code, '--');
    }

    /** A pool on a machine without mediainfo, whose every run fails before a read starts. */
    public static function withoutMediaInfo(Config $config, LoggerInterface $logger): MediaInfoReadPool
    {
        return self::over($logger, new MediaInfoReadCommand(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured(['mediainfo' => __DIR__ . '/no-such-directory/mediainfo']),
            $config,
        ));
    }

    private static function over(LoggerInterface $logger, MediaInfoReadCommand $commands, ?MonotonicClock $clock = null): MediaInfoReadPool
    {
        return new MediaInfoReadPool($clock ?? new SystemMonotonicClock(), $logger, $commands, self::tempPaths());
    }

    /**
     * Every output file goes to a folder of this pool's own under the system temp directory, and
     * the pool removes each one. On Windows a read writes `mediainfo-read-<n>.json`, numbered from
     * 1 by each pool, and the pools of every test used the system temp directory itself, so two
     * test processes of the gate, or a read an earlier test left running, wrote and removed the
     * same file as a read of this pool. Under load each run of this test class then lost 4 to 7
     * of its 12 tests to reads stored with another read's output or with none. The folder is
     * removed once it is empty, at the latest when the process ends.
     */
    private static function tempPaths(): TempPathProvider
    {
        $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tabularr-test-mediainfo-reads-' . getmypid() . '-' . bin2hex(random_bytes(6));
        register_shutdown_function(static function () use ($folder): void {
            if (is_dir($folder)) {
                @rmdir($folder);
            }
        });

        return new class ($folder) extends TempPathProvider {
            public function __construct(private readonly string $folder) {}

            #[Override]
            public function getProcessTempDir(): string
            {
                if (!is_dir($this->folder)) {
                    @mkdir($this->folder, 0o777, true);
                }

                return $this->folder;
            }
        };
    }
}
