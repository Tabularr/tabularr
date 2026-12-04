<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\AppSettingsRepository;
use App\Config\Migration\RestoreMonitoringMigration;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Restore preference retirement preserves stored values and retries incomplete migrations. */
final class RestoreMonitoringMigrationTest extends TestCase
{
    /** @return iterable<string, array{string|null}> */
    public static function formerValues(): iterable
    {
        yield 'off' => ['0'];
        yield 'on' => ['1'];
        yield 'absent' => [null];
    }

    #[DataProvider('formerValues')]
    public function testSoftDeletesThePreferenceWithAnIndependentMarkerAndRunsOnce(?string $value): void
    {
        $db = new SqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $handler = new ResultHandler($logger);
        $settings = new AppSettingsRepository($database, $logger, new SqliteRunnerFactory(), $cache, $handler);
        foreach (['connections.migration.scan_requests_v1', 'connections.migration.media_manager_scan_requests_v1'] as $key) {
            self::assertTrue($settings->upsertRaw($key, '1')->isSuccess());
        }
        if ($value !== null) {
            self::assertTrue($settings->upsertRaw('ui.media_manager_monitor_on_restore', $value)->isSuccess());
        }
        self::assertTrue($settings->upsertRaw('ui.check_file', '1')->isSuccess());
        $migration = new RestoreMonitoringMigration($settings, $handler);

        self::assertTrue($migration->run()->isSuccess());
        $row = $db->querySingle("SELECT setting_value, deleted_at FROM app_settings WHERE setting_key = 'ui.media_manager_monitor_on_restore'", true);
        if ($value === null) {
            self::assertSame([], $row);
        } else {
            self::assertIsArray($row);
            self::assertSame($value, $row['setting_value']);
            self::assertNotNull($row['deleted_at']);
        }
        $retired = $settings->getByKey('ui.media_manager_monitor_on_restore');
        self::assertTrue($retired->isSuccess());
        self::assertSame([], $retired->getValue());
        $marker = $settings->getByKey('ui.migration.retire_monitor_on_restore_v1');
        self::assertTrue($marker->isSuccess());
        self::assertTrue($marker->getValue()['value']);
        $neighbor = $settings->getByKey('ui.check_file');
        self::assertTrue($neighbor->isSuccess());
        self::assertTrue($neighbor->getValue()['value']);

        self::assertTrue($db->exec("CREATE TRIGGER refuse_settings_update BEFORE UPDATE ON app_settings BEGIN SELECT RAISE(ABORT, 'migration repeated'); END"));
        self::assertTrue($migration->run()->isSuccess());
        $db->close();
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'marker read' => ['read'];
        yield 'soft delete' => ['delete'];
        yield 'marker write' => ['write'];
    }

    #[DataProvider('failures')]
    public function testFailuresPropagateWithoutClaimingCompletion(string $stage): void
    {
        $failure = Result::databaseFailure('Migration refused.');
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::once())->method('getByKey')->with('ui.migration.retire_monitor_on_restore_v1')
            ->willReturn($stage === 'read' ? $failure : Result::successWithArray([]));
        $settings->expects($stage === 'read' ? self::never() : self::once())->method('softDeleteKeys')
            ->with(['ui.media_manager_monitor_on_restore'])->willReturn($stage === 'delete' ? $failure : Result::successWithInt(1));
        $settings->expects($stage === 'write' ? self::once() : self::never())->method('upsertRaw')
            ->with('ui.migration.retire_monitor_on_restore_v1', '1')->willReturn($failure);

        self::assertSame($failure, (new RestoreMonitoringMigration($settings, self::createStub(ResultHandler::class)))->run());
    }

    public function testBootstrapRunsTheRetirementBeforeSettingsHydration(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/src/Kernel/Bootstrap.php');
        self::assertIsString($source);
        $retire = strpos($source, '$this->resolve($container, RestoreMonitoringMigration::class)->run()');
        $hydrate = strpos($source, '$this->resolve($container, ConfigSettingsHydrator::class)->hydrate($config)');
        self::assertIsInt($retire);
        self::assertIsInt($hydrate);
        self::assertLessThan($hydrate, $retire);
    }
}
