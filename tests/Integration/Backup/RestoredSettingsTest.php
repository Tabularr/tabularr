<?php

declare(strict_types=1);

namespace Tests\Integration\Backup;

use App\Backup\ConfigRestoreSection;
use App\Backup\RestoredSettings;
use App\Config\AppSettingsRepository;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\Connection;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\RecordingConnectionServingSave;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The settings of a restored backup wait in the restored database and are applied once, when it is
 * the live one, with each connection's permissions as they were before the restore.
 */
final class RestoredSettingsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('restored-settings');
        $this->migrate();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->getDb()->close();
    }

    public function testAStartWithNothingWaitingAppliesNothing(): void
    {
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        $applied = $this->restored($section)->applyIfWaiting();

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([], $applied->getValue());
        self::assertSame([], $this->events);
    }

    /** The settings are applied once, with the connections as they were before the restore, inside the first-fill bracket. */
    public function testWaitingSettingsAreAppliedOnceWithTheConnectionsOfBefore(): void
    {
        $this->leaveWaiting('{"schema_version":4,"libraries":[]}', ['sonarr' => ['name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'fixture.invalid', 'port' => 8989, 'api_key' => 'key', 'allowed_changes' => ['rename']]]);
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::once())->method('apply')->willReturnCallback(
            /**
             * @param array<string, Connection> $before
             * @param list<string> $notes
             */
            function (string $snapshot, array $before, array &$notes): Result {
                self::assertSame('{"schema_version":4,"libraries":[]}', $snapshot);
                self::assertSame(['sonarr'], array_keys($before));
                $sonarr = $before['sonarr'] ?? null;
                self::assertInstanceOf(\App\Connections\Registry\Connection::class, $sonarr);
                self::assertSame('Sonarr', $sonarr->name);
                $this->events[] = 'apply';

                return Result::successWithArray(['libraries' => 2, 'connections' => 1, 'global' => 0, 'keys' => 0], 'applied', LogLevel::Debug);
            },
        );
        $serving = new RecordingConnectionServingSave($this->events);

        $first = $this->restored($section, $serving)->applyIfWaiting();
        $second = $this->restored($section, $serving)->applyIfWaiting();

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(['libraries' => 2, 'connections' => 1, 'global' => 0, 'keys' => 0], $first->getValue()['summary'] ?? null);
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame([], $second->getValue(), 'They are applied once.');
        self::assertSame(['apply', 'after'], $this->events);
        self::assertEquals([RecordingConnectionServingSave::snapshot()], $serving->handedAfter, 'The connections are compared with what they served before the restore.');
    }

    /**
     * A restore of a backup whose config.json holds no libraries changes them in the database alone,
     * and the copy beside config.json then describes the restored database rather than the one
     * before, because the Windows installer and a new database read it.
     */
    public function testTheCopyDescribesTheRestoredDatabase(): void
    {
        $copy = $this->tempDir . '/' . LibrariesAndConnectionsCopy::FILE_NAME;
        file_put_contents($copy, '{"format":1,"connections":{"before_restore":{"name":"Before","type":"sonarr"}},"libraries":[]}');
        self::assertTrue($this->mainDatabase()->getDb()->exec("INSERT INTO connections (config_key, name, type, address, port) VALUES ('restored', 'Restored', 'radarr', 'fixture.invalid', 7878)"));
        $this->leaveWaiting('{"schema_version":5,"global_config":{}}', []);
        $section = self::createStub(ConfigRestoreSection::class);
        $section->method('apply')->willReturn(Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'applied', LogLevel::Debug));

        $applied = $this->restored($section)->applyIfWaiting();

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        $written = json_decode((string) file_get_contents($copy), true);
        self::assertIsArray($written);
        self::assertSame(['restored'], array_keys(is_array($written['connections'] ?? null) ? $written['connections'] : []));
    }

    /** What the settings left out is in the report that waits beside the database, once. */
    public function testWhatTheSettingsLeftOutIsInTheReport(): void
    {
        $report = SqliteFileSwap::applicableReportPath($this->mainDatabase()->getDatabasePath());
        file_put_contents($report, '{"backup_name":"b","notes":["before"]}');
        foreach ([1, 2] as $restore) {
            $this->leaveWaiting('{}', []);
            $section = self::createStub(ConfigRestoreSection::class);
            $section->method('apply')->willReturnCallback(
                /** @param list<string> $notes */
                static function (string $snapshot, array $before, array &$notes): Result {
                    $notes[] = 'Not checked again: Plex.';

                    return Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'applied', LogLevel::Debug);
                },
            );
            self::assertNotSame([], $this->restored($section)->applyIfWaiting()->getValue(), 'restore ' . $restore);
        }

        self::assertSame('{"backup_name":"b","notes":["before","Not checked again: Plex."]}', file_get_contents($report));
    }

    /**
     * A start beside the one applying them waits until they are applied and their notes are in the
     * report, because it goes on to read the settings and to close that report.
     */
    public function testAStartBesideTheOneApplyingThemWaitsUntilTheyAreApplied(): void
    {
        $report = SqliteFileSwap::applicableReportPath($this->mainDatabase()->getDatabasePath());
        file_put_contents($report, '{"notes":[]}');
        $this->leaveWaiting('{}', []);
        $other = $this->otherStart('$db = new SQLite3($argv[1]); $db->busyTimeout(5000); $db->exec("DELETE FROM app_settings"); $db->close(); file_put_contents($argv[2], \'{"notes":["The other start."]}\');', $report);
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        $applied = $this->restored($section)->applyIfWaiting();

        self::assertSame('{"notes":["The other start."]}', file_get_contents($report), 'It went on before the other start was done.');
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([], $applied->getValue());
        proc_close($other);
    }

    /** A start that ends while it applies them keeps nobody waiting, and the next in line applies them. */
    public function testAStartThatEndsWhileApplyingThemLeavesThemToTheOneThatWaits(): void
    {
        $this->leaveWaiting('{}', []);
        $other = $this->otherStart('exit(1);', '');
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::once())->method('apply')->willReturn(self::nothingApplied());

        self::assertNotSame([], $this->restored($section)->applyIfWaiting()->getValue());
        proc_close($other);
    }

    /** Settings that stopped two starts are given up, so they cannot stop every one, and the report says so. */
    public function testSettingsThatStoppedTwoStartsAreGivenUpAndTheReportSaysSo(): void
    {
        $path = $this->mainDatabase()->getDatabasePath();
        $report = SqliteFileSwap::applicableReportPath($path);
        file_put_contents($report, '{"notes":[]}');
        $this->leaveWaiting('{}', []);
        $raw = $this->settings()->getByKey(RestoredSettings::KEY)->getValue()['value'] ?? '';
        file_put_contents(SqliteFileSwap::landedLockPath($path), json_encode([RestoredSettings::KEY => ['sha1' => sha1(\App\Core\Utils\Cast::toString($raw)), 'count' => 2]]));
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        self::assertSame([], $this->restored($section)->applyIfWaiting()->getValue());
        self::assertSame('{"notes":["The settings of the backup were not applied, because Tabularr stopped each time it began to apply them."]}', file_get_contents($report));
        self::assertSame([], $this->settings()->getByKey(RestoredSettings::KEY)->getValue(), 'No later start tries them again.');
    }

    /** A start that cannot read them says so in the report, which then does not look complete. */
    public function testSettingsThatCannotBeReadAreNamedInTheReport(): void
    {
        $report = SqliteFileSwap::applicableReportPath($this->mainDatabase()->getDatabasePath());
        file_put_contents($report, '{"notes":[]}');
        self::assertTrue($this->mainDatabase()->getDb()->exec('ALTER TABLE app_settings RENAME TO app_settings_away'));

        self::assertTrue($this->restored(self::createStub(ConfigRestoreSection::class))->applyIfWaiting()->isFailure());
        self::assertSame('{"notes":["Tabularr could not read the settings of the backup, so they are not applied yet. Restart Tabularr to apply them."]}', file_get_contents($report));
    }

    /**
     * Another start, as a process of its own, that takes its turn, works for half a second, and
     * ends with `$last`. It returns once that process has its turn.
     *
     * @return resource
     */
    private function otherStart(string $last, string $report)
    {
        $path = $this->mainDatabase()->getDatabasePath();
        $code = '$lock = fopen($argv[3], "c+"); flock($lock, LOCK_EX); echo "ready\n"; usleep(500000); ' . $last;
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $path, $report, SqliteFileSwap::landedLockPath($path)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("ready\n", fgets($pipes[1]));

        return $process;
    }

    /** @return Result<array{libraries: int, connections: int, global: int, keys: int}> */
    private static function nothingApplied(): Result
    {
        return Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'applied', LogLevel::Debug);
    }

    /**
     * Settings that cannot be applied are taken away all the same, so a start does not try them at
     * every start and the restore's other parts stand.
     */
    public function testSettingsThatFailToApplyAreNotTriedAgain(): void
    {
        $this->leaveWaiting('not json', []);
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::once())->method('apply')->willReturn(Result::invalidArgumentFailure('The snapshot is not JSON.'));

        $first = $this->restored($section)->applyIfWaiting();
        $second = $this->restored($section)->applyIfWaiting();

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], $first->getValue()['summary'] ?? null);
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame([], $second->getValue());
    }

    /** A later restore's settings replace those an earlier one left. */
    public function testALaterRestoreReplacesTheSettingsAnEarlierOneLeft(): void
    {
        $this->leaveWaiting('{"from":"the earlier restore"}', []);
        $this->leaveWaiting('{"from":"the later restore"}', []);
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::once())->method('apply')->willReturnCallback(
            static function (string $snapshot): Result {
                self::assertSame('{"from":"the later restore"}', $snapshot);

                return Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'applied', LogLevel::Debug);
            },
        );

        self::assertNotSame([], $this->restored($section)->applyIfWaiting()->getValue());
    }

    /** @param array<string, array<string, mixed>> $connectionsBefore */
    private function leaveWaiting(string $snapshot, array $connectionsBefore): void
    {
        $db = new SqliteConnection($this->mainDatabase()->getDatabasePath());
        try {
            self::assertTrue(RestoredSettings::leaveWaiting($db, $snapshot, $connectionsBefore, RecordingConnectionServingSave::snapshot()));
        } finally {
            $db->close();
        }
    }

    private function restored(ConfigRestoreSection $section, ?RecordingConnectionServingSave $serving = null): RestoredSettings
    {
        return new RestoredSettings(
            $this->settings(),
            $section,
            $serving ?? new RecordingConnectionServingSave($this->events),
            new ConfigNormalizer(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new LibrariesAndConnectionsCopy(
                $this->config(),
                new StoredLibrariesAndConnections($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
                self::createStub(LoggerInterface::class),
            ),
        );
    }

    private function settings(): AppSettingsRepository
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1, 'bumped', LogLevel::Debug));

        return new AppSettingsRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $cache, self::createStub(ResultHandler::class));
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $this->config(), self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('getDbDir')->willReturn($this->tempDir);
        $config->method('getConfigJsonPath')->willReturn($this->tempDir . '/config.json');

        return $config;
    }

    private function migrate(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug));

        new SchemaMigrator(new SystemMonotonicClock(), $this->mainDatabase(), self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock())->migrate();
    }
}
