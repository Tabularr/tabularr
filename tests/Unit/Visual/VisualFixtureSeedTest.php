<?php

declare(strict_types=1);

namespace Tests\Unit\Visual;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\Statistics\LibraryStatisticsService;
use App\MediaInfo\MediaInfoDerivation;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Visual\VisualFixtureSeed;

/**
 * Proves the visual-regression fixture's INSERTs apply to a freshly migrated schema.
 *
 * The seeder runs only when a visual run starts its servers, so a migration that renames a column it
 * writes cannot fail anything a normal `composer test` would catch.
 * `media_titles.runtime` became `duration` in V35DurationSeconds and the breakage
 * surfaced only when someone next tried to regenerate a snapshot, with the four
 * baseline sets stale by then. This test is in the unit suite, so the migration that
 * breaks the fixture is the thing that goes red.
 */
final class VisualFixtureSeedTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ProvidesDefaultExtensionGroups;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('visual-fixture-seed') . '/visual-fixture-seed';
        if (!mkdir($this->tempDir, 0777, true) && !is_dir($this->tempDir)) {
            self::fail("Could not create temp dir: {$this->tempDir}");
        }
    }

    public function testSeedSqlAppliesToAFreshlyMigratedSchema(): void
    {
        $database = $this->migrateFreshSchema();

        // enableExceptions so a drifted column list fails here with SQLite's own message
        // ("table media_titles has no column named runtime") rather than as a false row count.
        $database->enableExceptions(true);
        $database->exec('PRAGMA foreign_keys = ON');

        $database->exec(VisualFixtureSeed::insertSql());

        foreach (VisualFixtureSeed::expectedRowCounts() as $table => [$predicate, $expected]) {
            self::assertSame(
                $expected,
                (int) $database->querySingle("SELECT COUNT(1) FROM {$table} WHERE {$predicate}"),
                "Unexpected row count in {$table} after seeding the visual fixture.",
            );
        }
    }

    /** A new install is read only, which turns off the buttons that open the steps the suite measures. */
    public function testTheFixtureLetsTabularrChangeFiles(): void
    {
        $config = VisualFixtureSeed::configDocument('C:/visual-fixture-root', 'C:/visual-fixture-root/media', 8841);

        self::assertIsArray($config['global_config']);
        self::assertFalse($config['global_config']['library_read_only'] ?? null);
    }

    /**
     * The Media Table's base condition is `mf.deleted_at IS NULL`, and a config→DB sync that
     * finds no matching library soft-deletes the fixture's files with reason 'library_deleted',
     * which renders as an empty table rather than as an error. Pinning the seeded state means
     * a future edit that seeds files as deleted fails here instead of in a screenshot diff.
     */
    public function testSeededFilesAreLiveAndAttachedToTheFixtureLibrary(): void
    {
        $database = $this->migrateFreshSchema();
        $database->enableExceptions(true);
        $database->exec(VisualFixtureSeed::insertSql());

        $liveFiles = (int) $database->querySingle(
            'SELECT COUNT(1) FROM media_files WHERE deleted_at IS NULL AND library_id = ' . VisualFixtureSeed::LIBRARY_ID,
        );
        self::assertSame(count(VisualFixtureSeed::MEDIA_FILE_IDS), $liveFiles);

        self::assertSame(
            0,
            (int) $database->querySingle('SELECT COUNT(1) FROM libraries WHERE deleted_at IS NOT NULL'),
            'The fixture library must be seeded live, or every Media Table snapshot is of an empty table.',
        );
    }

    /**
     * A row whose values were worked out by an older version of the rules waits to be worked out
     * again, and the Media Table draws a waiting value faded, so an unstamped seed photographs
     * durations and counts as a person sees them only in the moments after an update.
     */
    public function testSeededMediaInfoWaitsForNoRead(): void
    {
        $database = $this->migrateFreshSchema();
        $database->enableExceptions(true);
        $database->exec(VisualFixtureSeed::insertSql());

        self::assertSame(
            0,
            (int) $database->querySingle(
                'SELECT COUNT(1) FROM mediainfo_general_tracks WHERE derivation_version <> ' . MediaInfoDerivation::VERSION,
            ),
        );
    }

    /**
     * Every file the fixture writes to disk sits under the one directory it aliases.
     *
     * The bulk-rename dialog drops any file `is_file()` cannot find, so these rows carry a real
     * absolute path under the fixture data root, which is inside the checkout, and therefore
     * different in every worktree. What keeps that out of the baselines is the single client
     * mount prepare-fixture.php declares over {@see VisualFixtureSeed::MEDIA_MOUNT_DIR}; a file
     * added outside it would be photographed at its real path by the Media Table, and the
     * baseline would silently go back to matching in one checkout only. That is a slow failure
     *. It looks like an unrelated snapshot diff months later. So it fails here instead.
     */
    public function testEveryOnDiskFixtureFileSitsUnderTheAliasedMediaDirectory(): void
    {
        $prefix = VisualFixtureSeed::MEDIA_MOUNT_DIR . '/';

        foreach (VisualFixtureSeed::RENAME_FIXTURE_FILES as $fileId => $relativePath) {
            self::assertStringStartsWith(
                $prefix,
                $relativePath,
                "media_files row {$fileId} is written outside the directory the fixture aliases to "
                . VisualFixtureSeed::MEDIA_CLIENT_ROOT . ', so the Media Table would print the temp folder it was generated in.',
            );
        }
    }

    /**
     * The same, for the rows that live in runtime.db. Job_files, job_logs and events.
     *
     * Runs against a REAL {@see RuntimeDatabase} rather than the mock the cases above use,
     * because the point is the same one: the seeder writes `runtime.job_files (…)` through an
     * ATTACHed schema, and a migration that renames a column there is exactly as invisible to
     * `composer test` as V35DurationSeconds was. A mocked ensureAttached() would leave no
     * `runtime` schema to write into at all.
     */
    public function testRuntimeSeedSqlAppliesToAFreshlyMigratedSchema(): void
    {
        $database = $this->migrateFreshSchema(attachRuntime: true);
        $database->enableExceptions(true);

        // Main database first: the runtime.job_files rows belong to job 9100, which insertSql()
        // creates, and the other order would be seeding history for a job that does not exist.
        $database->exec(VisualFixtureSeed::insertSql());
        $database->exec(VisualFixtureSeed::runtimeInsertSql());

        foreach (VisualFixtureSeed::expectedRuntimeRowCounts() as $table => [$predicate, $expected]) {
            self::assertSame(
                $expected,
                (int) $database->querySingle("SELECT COUNT(1) FROM {$table} WHERE {$predicate}"),
                "Unexpected row count in {$table} after seeding the visual fixture.",
            );
        }
    }

    /**
     * The library panel reads the seeded statistics as fresh, so /media renders its stat chips.
     *
     * The panel calls {@see LibraryStatisticsService::getStats()} with `allowStale: true`, and a
     * payload the cache rejects comes back marked `_is_stale`, which renders the stale state.
     */
    public function testSeededLibraryStatisticsAreServedFreshToTheLibraryPanel(): void
    {
        $mainDatabase = $this->createMainDatabase();
        $database = $this->migrateFreshSchema(attachRuntime: true, mainDatabase: $mainDatabase);
        $database->enableExceptions(true);
        $database->exec(VisualFixtureSeed::insertSql());

        $logger = self::createStub(LoggerInterface::class);
        $calculator = new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
        $cache = new LibraryStatisticsCache($mainDatabase, $logger, new SqliteRunnerFactory());

        VisualFixtureSeed::seedLibraryStatistics($calculator, $cache);

        $ttlSeconds = SettingsRegistry::defaultInt('ui.library_stats_ttl_minutes') * 60;
        $stats = (new LibraryStatisticsService($logger, $calculator, $cache, new \App\Core\Utils\ResultHandler($logger)))
            ->getStats(VisualFixtureSeed::LIBRARY_ID, allowStale: true, ttlSeconds: $ttlSeconds)
            ->getValue();

        self::assertIsArray($stats);
        self::assertArrayNotHasKey('_is_stale', $stats, 'The cache rejected the seeded statistics payload.');
        self::assertSame(VisualFixtureSeed::STATISTICS_COMPUTED_AT, $stats['computed_at'] ?? null);
        self::assertSame(2, $stats['title_count'] ?? null);
        self::assertSame(count(VisualFixtureSeed::MEDIA_FILE_IDS), $stats['file_count'] ?? null);
    }

    private function migrateFreshSchema(bool $attachRuntime = false, ?MainDatabase $mainDatabase = null): SqliteConnection
    {
        $database = ($mainDatabase ?? $this->createMainDatabase())->getDb();

        if ($attachRuntime) {
            $runtimeDatabase = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
            $runtimeDatabase->ensureAttached($database)->log(
                new ResultHandler(self::createStub(LoggerInterface::class)),
                __METHOD__,
            );
            $taskDatabase = $runtimeDatabase;
        } else {
            $taskDatabase = self::createStub(RuntimeDatabase::class);
            $taskDatabase->method('ensureAttached')
                ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        }

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDatabase,
            new CacheSchema(self::createStub(LoggerInterface::class)),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        return $database;
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
