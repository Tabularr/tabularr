<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Process\ManagedToolLocations;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolIdentityCheck;
use App\Core\Process\ToolLocator;
use App\Core\Process\ToolPathSettings;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds a real {@see ToolAvailability} for tests.
 *
 * It is real rather than mocked, and not only because {@see ToolAvailability} is final. A test
 * double here would answer whether ffmpeg is available from whatever the test told it, and that
 * is the one thing that cannot drift. The pre-flight's value is that its answer matches what the
 * OS would do with the command the app builds. Wiring the genuine {@see ToolLocator} over a
 * genuine {@see \App\Core\Process\ToolPathResolver}, which {@see ToolPaths} explains, keeps
 * these tests honest about the config lookup, the platform's executable-extension rule and the
 * quoting.
 *
 * The cache is real as well, on an in-memory database. {@see ToolAvailability} probes through
 * {@see VersionedCache}, and stubbing that away would leave the caching untested everywhere,
 * which is what makes a per-command pre-flight affordable at all.
 */
final class ToolAvailabilityFactory
{
    /**
     * @param array<string, string> $paths Absolute path per tool, keyed by the
     *        {@see \App\Core\Process\ExternalTool} case value. Anything omitted resolves
     *        off `PATH`, as an unconfigured install does.
     */
    public static function configured(array $paths = [], ?ToolIdentityCheck $identity = null): ToolAvailability
    {
        return self::over(ToolPaths::settings($paths), ManagedTools::none(), $identity);
    }

    /**
     * The same probe over settings a caller already built.
     *
     * {@see ToolPaths} needs this. A resolver and the availability behind it must read one
     * config.json, or a test could configure a path the probe never sees.
     *
     * The identity check trusts every program unless a test passes one, because most tests
     * stand a script in for a tool and assert what the app does with it. A test that changes a
     * program's file after asking about it passes a clock it moves past
     * {@see \App\Config\SettingsRegistry::TOOL_FILES_CHECK_SECONDS}, because what the locator
     * read of the files stands that long.
     */
    public static function over(
        ToolPathSettings $settings,
        ?ManagedToolLocations $managedTools = null,
        ?ToolIdentityCheck $identity = null,
        MonotonicClock $clock = new SystemMonotonicClock(),
    ): ToolAvailability {
        return new ToolAvailability(
            new ToolLocator($settings, $managedTools ?? ManagedTools::none(), [], $clock),
            $settings,
            self::cache(),
            $identity ?? new TrustingToolIdentityCheck(),
        );
    }

    private static function cache(): VersionedCache
    {
        $db = new SqliteConnection(':memory:');
        // Mirrors CacheSchema::ensure()'s cache_versions DDL. Without the table the repository
        // degrades to version 0 for every namespace, which still works but stops exercising
        // invalidation.
        $db->exec('CREATE TABLE IF NOT EXISTS cache_versions (
            namespace  TEXT PRIMARY KEY,
            version    INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        $logger = new SpyLogger();
        $mainDatabase = new class ($db) extends MainDatabase {
            public function __construct(private readonly SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };

        return new VersionedCache(
            new CacheVersionRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            $logger,
            new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'),
        );
    }
}
