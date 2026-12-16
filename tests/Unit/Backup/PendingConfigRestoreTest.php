<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\ConfigRestoreSection;
use App\Backup\PendingConfigRestore;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Lifecycle\LaunchId;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Libraries\ServedConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Backup\RecordingConnectionServingSave;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The boot half of a restore that had to be split across a restart.
 *
 * Every assertion here is about one question: is the restored database the live one? This class
 * cannot see the swap. It runs later, at boot, from a container the swap never had, so it
 * answers entirely by which name the parked snapshot is under.
 */
final class PendingConfigRestoreTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;

    private string $dir;
    private string $dbPath;

    /** @var list<string> the apply and the first-fill bracket around it, in order */
    private array $events = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('pending_cfg');
        $this->dbPath = $this->dir . '/tabularr.db';
    }

    protected function tearDown(): void
    {
        LaunchId::overrideForTests(null);
    }

    public function testTheOrdinaryBootDoesNothing(): void
    {
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        $result = $this->restorer($section)->applyIfPending();

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
    }

    public function testAWaitingSnapshotIsAppliedAndConsumed(): void
    {
        $path = SqliteFileSwap::applicableConfigPath($this->dbPath);
        file_put_contents($path, '{"libraries":[{"id":"series"}]}');

        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::once())
            ->method('apply')
            ->willReturnCallback(
                /** @param list<string> $notes */
                function (string $snapshot, array &$notes): Result {
                    self::assertSame('{"libraries":[{"id":"series"}]}', $snapshot);
                    self::assertFileExists(SqliteFileSwap::applicableConfigPath($this->dbPath), 'a boot beside this one sees it and waits');
                    $this->events[] = 'apply';

                    return Result::successWithArray(
                        ['libraries' => 1, 'connections' => 0, 'global' => 0, 'keys' => 0],
                        'applied',
                    )->withCategory('test');
                },
            );

        $result = $this->restorer($section)->applyIfPending();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue());
        $this->assertNormalResult($result, 'Restored 1 library and 0 connections from the backup.');
        self::assertFileDoesNotExist($path, 'A consumed snapshot must not be applied again on the next boot.');
        self::assertSame(['before', 'apply', 'after'], $this->events, 'the settings are applied inside the first-fill bracket');
    }

    /** A start that waited for the restart has no request to answer, so the report that waits beside it says it. */
    public function testWhatTheSettingsLeftOutIsInTheReportOnce(): void
    {
        $report = SqliteFileSwap::applicableReportPath($this->dbPath);
        file_put_contents($report, '{"backup_name":"b","notes":["before"]}');
        foreach ([1, 2] as $start) {
            file_put_contents(SqliteFileSwap::applicableConfigPath($this->dbPath), '{"libraries":[]}');
            $section = self::createStub(ConfigRestoreSection::class);
            $section->method('apply')->willReturnCallback(
                /** @param list<string> $notes */
                static function (string $snapshot, array &$notes): Result {
                    $notes[] = 'Not checked again: Plex.';

                    return Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'applied')->withCategory('test');
                },
            );
            self::assertTrue($this->restorer($section)->applyIfPending()->getValue(), 'start ' . $start);
        }

        self::assertSame('{"backup_name":"b","notes":["before","Not checked again: Plex."]}', file_get_contents($report));
    }

    /**
     * A boot beside the one applying the settings waits for it, because it goes on to sync the
     * restored tables to config.json. The config.json the restore replaces lists none of the
     * libraries only the backup has, so a sync of it soft-deletes their files.
     */
    public function testABootBesideTheOneApplyingTheSettingsWaitsForIt(): void
    {
        $path = SqliteFileSwap::applicableConfigPath($this->dbPath);
        file_put_contents($path, '{"libraries":[]}');
        $applied = $this->dir . '/applied';
        $code = sprintf(
            '$l = fopen(%s, "c+"); flock($l, LOCK_EX); echo "held\n"; usleep(500000);'
            . ' file_put_contents(%s, "1"); unlink(%s); flock($l, LOCK_UN); fclose($l);',
            var_export($this->dbPath . '.restored.lock', true),
            var_export($applied, true),
            var_export($path, true),
        );
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]), 'the other boot took the lock');
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        $result = $this->restorer($section)->applyIfPending();

        clearstatcache();
        self::assertTrue($result->isSuccess() && is_file($applied), 'the boot went on while the settings were being applied');
        self::assertFalse($result->getValue());
        proc_close($process);
    }

    /**
     * A start that died while applying the settings leaves them for the next one, which compares
     * them with the same reading of what each connection served. Two such starts are enough, and
     * every thread of one launch that meets the same exception is one start.
     */
    public function testSettingsAStartDiedApplyingAreAppliedOnceMore(): void
    {
        $path = SqliteFileSwap::applicableConfigPath($this->dbPath);
        $serving = SqliteFileSwap::applicableServingPath($this->dbPath);
        file_put_contents($path, '{"libraries":[]}');
        file_put_contents($serving, '[]');
        $dies = self::createStub(ConfigRestoreSection::class);
        $dies->method('apply')->willThrowException(new \Error('the process ended'));

        foreach ([1, 1, 1, 2, 2] as $start) {
            LaunchId::overrideForTests('launch-' . $start);
            $died = $this->start($dies);
            self::assertTrue($died->isFailure(), 'start ' . $start . ' went on');
            self::assertSame('the process ended', $died->getMessage());
            self::assertFileExists($path);
            self::assertFileExists($serving);
        }

        LaunchId::overrideForTests('launch-3');
        $third = $this->restorer($dies)->applyIfPending();
        self::assertTrue($third->isSuccess());
        self::assertFalse($third->getValue());
        self::assertSame('Removed ' . PathNormalizer::forDisplay($path) . ', because 2 starts stopped while applying it.', $third->getMessage());
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($serving);

        // Another restore's settings are counted from the start.
        file_put_contents($path, '{"libraries":["another"]}');
        $works = self::createStub(ConfigRestoreSection::class);
        $works->method('apply')->willReturn(Result::successWithArray(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], 'applied')->withCategory('test'));
        self::assertTrue($this->restorer($works)->applyIfPending()->getValue());
        self::assertSame('', file_get_contents($this->dbPath . '.restored.lock'));
    }

    /** A process that ends while applying leaves no note, so a restart of the same launch is another start. */
    public function testAProcessThatEndedWhileApplyingCountsInEveryLaunch(): void
    {
        $path = SqliteFileSwap::applicableConfigPath($this->dbPath);
        file_put_contents($path, '{"libraries":[]}');
        $code = sprintf(
            'require %s; \App\Core\Database\LandedRestoreFile::apply(%s, %s, static function (): never { exit(9); });',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($this->dbPath, true),
            var_export($path, true),
        );
        foreach ([1, 2] as $start) {
            $process = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
            self::assertIsResource($process);
            self::assertSame(9, proc_close($process), 'start ' . $start);
            self::assertFileExists($path);
        }
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        self::assertFalse($this->restorer($section)->applyIfPending()->getValue());
        self::assertFileDoesNotExist($path);
    }

    /**
     * Settings that cannot be applied change no connection, so none is compared, even where the
     * restored tables still list what config.json does not. The resync of those tables turns on or
     * off each connection they hold otherwise, so the files it left waiting are dated and the titles merged.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('snapshotsWithNothingToApply')]
    public function testSettingsThatCannotBeAppliedCompareNoConnection(string $snapshot): void
    {
        file_put_contents(SqliteFileSwap::applicableConfigPath($this->dbPath), $snapshot);
        file_put_contents(SqliteFileSwap::applicableServingPath($this->dbPath), '[]');
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::once())->method('apply')->willReturn(Result::invalidArgumentFailure('no')->withCategory('test'));

        self::assertFalse($this->restorer($section)->applyIfPending()->getValue());

        self::assertSame(['waiting runs'], $this->events);
        self::assertFileDoesNotExist(SqliteFileSwap::applicableServingPath($this->dbPath));
    }

    /** @return array<string, array{string}> */
    public static function snapshotsWithNothingToApply(): array
    {
        return [
            'damaged' => ['{"libraries":['],
            'not an object' => ['7'],
            'a newer version' => ['{"schema_version":99999,"libraries":[]}'],
        ];
    }

    /**
     * A snapshot that cannot be applied is consumed, or it would be retried on every boot for
     * the life of the installation.
     */
    public function testASnapshotThatFailsToApplyIsStillConsumed(): void
    {
        $path = SqliteFileSwap::applicableConfigPath($this->dbPath);
        file_put_contents($path, '{"libraries":[]}');

        $section = self::createStub(ConfigRestoreSection::class);
        $section->method('apply')->willReturn(Result::databaseFailure('no')->withCategory('test'));

        $result = $this->restorer($section)->applyIfPending();

        self::assertTrue($result->isSuccess(), 'A boot is never refused over settings.');
        self::assertFalse($result->getValue());
        self::assertFileDoesNotExist($path);
    }

    /**
     * The pending name is the one a swap that has NOT happened leaves behind. Applying
     * from it would repoint config.json at libraries the live database does not hold.
     */
    public function testASnapshotStillWaitingOnItsDatabaseIsNotApplied(): void
    {
        file_put_contents(SqliteFileSwap::pendingConfigPath($this->dbPath), '{"libraries":[]}');

        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        $result = $this->restorer($section)->applyIfPending();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue());
        self::assertFileExists(
            SqliteFileSwap::pendingConfigPath($this->dbPath),
            'It stays parked for the boot that does land the database.',
        );
    }

    public function testWhitespaceSnapshotIsConsumedWithoutApplyingSettings(): void
    {
        $path = SqliteFileSwap::applicableConfigPath($this->dbPath);
        file_put_contents($path, " \t\r\n");
        $section = $this->createMock(ConfigRestoreSection::class);
        $section->expects(self::never())->method('apply');

        $result = $this->restorer($section)->applyIfPending();

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertFileDoesNotExist($path);
        self::assertFalse($this->restorer($section)->applyIfPending()->getValue());
    }

    /** @return iterable<string, array{string, list<string>, list<ServedConnection>|null}> */
    public static function parkedServing(): iterable
    {
        $parked = [
            new ServedConnection('1', 3, 'sonarr', ['key:series' => 1, 'id:2' => 2], false),
            new ServedConnection('plex', 9, 'plex', [], true),
        ];
        $json = (string) json_encode(array_map(static fn(ServedConnection $served): array => $served->toArray(), $parked));
        yield 'what each connection served before the restore' => [$json, ['apply', 'after'], $parked];
        yield 'nothing served before the restore' => ['[]', ['apply', 'after'], []];
        yield 'a restore that could not read it' => ['null', ['apply', 'after'], null];
        yield 'a damaged file' => ['[{"key":', ['before', 'apply', 'after'], RecordingConnectionServingSave::snapshot()];
        yield 'a file of the wrong shape' => ['[{"key":"plex","id":1,"type":"plex","libraries":{"key:a":"one"},"server":true}]', ['before', 'apply', 'after'], RecordingConnectionServingSave::snapshot()];
        yield 'a file keyed by row id' => ['{"3":{"type":"plex","libraries":[1],"server":true}}', ['before', 'apply', 'after'], RecordingConnectionServingSave::snapshot()];
    }

    /**
     * The settings are compared with what each connection served before the restore, parked
     * with the database, rather than with the restored tables, which already agree with them.
     * The file is consumed with the snapshot, and a file that cannot be read falls back to the
     * restored tables.
     *
     * @param list<string> $events
     * @param list<ServedConnection>|null $handed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parkedServing')]
    public function testTheSettingsAreComparedWithWhatEachConnectionServedBeforeTheRestore(string $json, array $events, ?array $handed): void
    {
        file_put_contents(SqliteFileSwap::applicableConfigPath($this->dbPath), '{"libraries":[]}');
        $servingPath = SqliteFileSwap::applicableServingPath($this->dbPath);
        file_put_contents($servingPath, $json);
        $section = self::createStub(ConfigRestoreSection::class);
        $section->method('apply')->willReturnCallback(function (): Result {
            $this->events[] = 'apply';

            return Result::successWithArray(['libraries' => 0, 'connections' => 1, 'global' => 0, 'keys' => 0], 'applied')->withCategory('test');
        });

        $result = $this->restorer($section)->applyIfPending();

        self::assertTrue($result->isSuccess() && $result->getValue(), $result->getMessage());

        self::assertSame($events, $this->events);
        self::assertEquals([$handed], $this->serving?->handedAfter);
        self::assertFileDoesNotExist($servingPath);
    }

    /**
     * A start whose process may end while applying the settings, as a failure naming why.
     *
     * @return Result<bool>
     */
    private function start(ConfigRestoreSection $section): Result
    {
        try {
            return $this->restorer($section)->applyIfPending();
        } catch (\Error $death) {
            return Result::runtimeFailure($death->getMessage())->withCategory('test');
        }
    }

    private ?RecordingConnectionServingSave $serving = null;

    private function restorer(ConfigRestoreSection $section): PendingConfigRestore
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDatabasePath')->willReturn($this->dbPath);
        $this->serving = new RecordingConnectionServingSave($this->events);

        return new PendingConfigRestore($mainDatabase, $section, self::createStub(LoggerInterface::class), $this->serving);
    }
}
