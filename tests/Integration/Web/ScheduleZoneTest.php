<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Scheduling\DatabaseOptimizeExpediter;
use App\Scheduling\IdleMemoryReleaser;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleClock;
use App\Scheduling\ScheduleRealigner;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\SchedulingDuty;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskHandler;
use App\Web\Controllers\ScheduleController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Setup\SetupSchedules;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsResults;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * A schedule's time of day is read in the `general.timezone` setting, whatever zone the process
 * runs in, at every place that computes a due time.
 */
final class ScheduleZoneTest extends SettingsControllerFixture
{
    use AssertsResults;

    /** No host runs in this zone, and no listed zone shares its offset of +13:45 or +12:45. */
    private const string ZONE = 'Pacific/Chatham';

    protected function setUp(): void
    {
        parent::setUp();
        $this->saveTimezone(self::ZONE);
        $this->hydrate();
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
    }

    public function testTheSeededSchedulesAreDueAtTheirTimeInTheSetting(): void
    {
        self::assertSame(self::ZONE, $this->service(ScheduleClock::class)->zoneName());
        foreach (['library-scan' => '02:00', 'database-backup' => '01:00', 'update-check' => '06:00', 'database-optimize' => '00:30', 'scan-and-update' => '03:00', 'deep-scan-and-update' => '05:00'] as $key => $time) {
            self::assertSame($time, $this->localDueTime($key), $key);
        }
    }

    public function testEverySaveComputesTheDueTimeInTheSetting(): void
    {
        self::assertSucceeded($this->service(SetupSchedules::class)->save(['library_scan' => SetupSchedules::DAILY, 'library_scan_time' => '03:30', 'update_check' => '1']));
        self::assertSame('03:30', $this->localDueTime('library-scan'), 'Setup');

        $this->service(ScheduleController::class)->saveBackupSchedule($this->post('/settings/schedules/backup-card-save', [
            'interval_value' => '1', 'interval_unit' => 'days', 'anchor_time' => '04:15', 'enabled' => '1',
        ]));
        self::assertSame('04:15', $this->localDueTime('database-backup'), 'Settings → Database');

        self::assertSucceeded($this->service(TitleTagSyncSchedules::class)->keep(7, 'Sonarr', 1440));
        $tags = $this->schedule(TitleTagSyncSchedules::keyFor(7));
        self::assertNotSame('', $tags->nextDueAt);
    }

    public function testARealignmentAndABroughtForwardOptimizeUseTheSetting(): void
    {
        $this->db->exec("UPDATE schedules SET next_due_at = '2026-01-01 00:00:00' WHERE system_key = 'library-scan'");
        self::assertSucceeded($this->service(ScheduleRealigner::class)->realignOverdue());
        self::assertSame('02:00', $this->localDueTime('library-scan'));

        $this->db->exec("UPDATE schedules SET next_due_at = '2099-01-01 00:00:00' WHERE system_key = 'database-optimize'");
        self::assertSucceeded($this->service(DatabaseOptimizeExpediter::class)->expediteAfterUpgrade(PHP_INT_MAX));
        self::assertSame('00:30', $this->localDueTime('database-optimize'));
    }

    /** The runner never re-reads its settings by itself, so the pass that reads the due times does. */
    public function testTheRunnersNextPassReadsAZoneSavedAfterItStarted(): void
    {
        // The idle valve posts to the port in config.json, where another server may listen, and
        // the resume starts workers. Neither is what the pass reads its zone for.
        $releaser = self::createStub(IdleMemoryReleaser::class);
        $releaser->method('releaseIfIdle')->willReturn(Result::success());
        $this->replace(IdleMemoryReleaser::class, $releaser);
        $this->replace(TaskHandler::class, self::createStub(TaskHandler::class));
        $duty = $this->service(SchedulingDuty::class);
        $this->db->exec('UPDATE schedules SET enabled = 0');
        $this->saveTimezone('Asia/Kathmandu');

        self::assertSucceeded($duty->tick());

        self::assertSame('Asia/Kathmandu', $this->service(ScheduleClock::class)->zoneName());
    }

    /** Only a save moves a stored due time. Seeding the schedules again leaves each as it is. */
    public function testSeedingUnderANewSettingLeavesAStoredDueTimeAlone(): void
    {
        $before = $this->schedule('library-scan')->nextDueAt;

        $this->saveTimezone('America/New_York');
        $this->hydrate();
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());

        self::assertSame($before, $this->schedule('library-scan')->nextDueAt);
    }

    /** @return iterable<string, array{\Closure(self, string): void}> */
    public static function timezoneSaves(): iterable
    {
        yield 'the General page' => [static function (self $test, string $zone): void {
            $test->service(SettingsSaveController::class)->saveGeneralPage($test->post('/settings/general/save', ['general.timezone' => $zone]));
        }];
        yield 'one key' => [static function (self $test, string $zone): void {
            $test->service(SettingsSaveController::class)->save($test->post('/settings/save', ['key' => 'general.timezone', 'value' => $zone]));
        }];
    }

    /** @param \Closure(self, string): void $save */
    #[DataProvider('timezoneSaves')]
    public function testSavingANewTimezoneMovesEveryDueTimeAsSavingTheScheduleDoes(\Closure $save): void
    {
        $this->db->exec("UPDATE schedules SET enabled = 0 WHERE system_key = 'update-check'");
        $this->db->exec("UPDATE schedules SET interval_value = 3, interval_unit = 'days', anchor_time = '05:30' WHERE system_key = 'maintenance'");

        $save($this, 'America/New_York');

        self::assertSame('America/New_York', $this->service(ScheduleClock::class)->zoneName());
        $now = $this->service(ScheduleClock::class)->now();
        $schedules = $this->service(ScheduleRepository::class)->listAll()->getValue();
        self::assertNotSame([], $schedules);
        foreach ($schedules as $schedule) {
            $saved = DbClock::parse($schedule->cadence()->nextDueUtcAfter($now)) ?? 0;
            self::assertEqualsWithDelta($saved, DbClock::parse($schedule->nextDueAt) ?? 0, 60, $schedule->scheduleName);
        }
        foreach (['library-scan' => '02:00', 'update-check' => '06:00', 'maintenance' => '05:30'] as $key => $time) {
            self::assertSame($time, $this->localDueTime($key, 'America/New_York'), $key);
        }
    }

    /** @param \Closure(self, string): void $save */
    #[DataProvider('timezoneSaves')]
    public function testASaveThatLeavesTheZoneAsItWasMovesNothing(\Closure $save): void
    {
        $this->db->exec("UPDATE schedules SET next_due_at = '2099-01-01 00:00:00'");

        $save($this, self::ZONE);
        foreach ($this->service(ScheduleRepository::class)->listAll()->getValue() as $schedule) {
            self::assertSame('2099-01-01 00:00:00', $schedule->nextDueAt, $schedule->scheduleName);
        }

        // The zone Automatic resolves to, named. Every time of day is read as it was.
        $save($this, 'auto');
        $automatic = $this->service(ScheduleClock::class)->zoneName();
        $this->db->exec("UPDATE schedules SET next_due_at = '2099-01-01 00:00:00'");
        $save($this, $automatic);
        self::assertSame('2099-01-01 00:00:00', $this->schedule('library-scan')->nextDueAt);
    }

    /** A row that cannot be written leaves the rest to move. */
    public function testAScheduleThatCannotBeWrittenDoesNotStopTheRest(): void
    {
        $this->db->exec("UPDATE schedules SET next_due_at = '2099-01-01 00:00:00'");
        $this->db->exec("CREATE TEMP TRIGGER no_backup_write BEFORE UPDATE ON schedules WHEN NEW.system_key = 'database-backup' BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $response = $this->service(SettingsSaveController::class)->saveGeneralPage($this->post('/settings/general/save', ['general.timezone' => 'America/New_York']));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('The <span class="option-name">Timezone</span> was saved', $response->getBody());
        self::assertStringContainsString('The Timezone was saved, and not every schedule moved to it. Not moved to it: ' . $this->schedule('database-backup')->scheduleName . '.', html_entity_decode(strip_tags($response->getBody()), ENT_QUOTES));
        self::assertSame('2099-01-01 00:00:00', $this->schedule('database-backup')->nextDueAt);
        self::assertSame('02:00', $this->localDueTime('library-scan', 'America/New_York'));
    }

    /** @return iterable<string, array{string}> */
    public static function dueTimeReaders(): iterable
    {
        $root = dirname(__DIR__, 3) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME)) as $path) {
            $path = is_string($path) ? $path : '';
            if (str_ends_with($path, '.php') && !str_ends_with($path, 'ScheduleCadence.php') && preg_match('/nextDue(Utc)?After\(/', (string) file_get_contents($path)) === 1) {
                yield basename($path) => [$path];
            }
        }
    }

    #[DataProvider('dueTimeReaders')]
    public function testNoDueTimeIsComputedFromTheProcessClock(string $path): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/new \\?DateTimeImmutable\(\s*(\'now\')?\s*\)/',
            (string) file_get_contents($path),
            'A schedule time of day follows general.timezone, so the instant comes from ScheduleClock::now().',
        );
    }

    private function saveTimezone(string $zone): void
    {
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('general.timezone', $zone));
    }

    private function hydrate(): void
    {
        $this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class))
            ->log($this->service(ResultHandler::class), __METHOD__);
    }

    private function schedule(string $systemKey): Schedule
    {
        return $this->service(ScheduleRepository::class)->getBySystemKey($systemKey)->getValue();
    }

    /** The time of day a schedule is due, as a clock in `$zone` shows it. */
    private function localDueTime(string $systemKey, string $zone = self::ZONE): string
    {
        $due = DbClock::parse($this->schedule($systemKey)->nextDueAt) ?? 0;

        return (new DateTimeImmutable('@' . $due))->setTimezone(new DateTimeZone($zone))->format('H:i');
    }
}
