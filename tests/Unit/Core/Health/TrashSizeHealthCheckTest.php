<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Health\HealthSeverity;
use App\Core\Health\TrashSizeHealthCheck;
use App\Core\Utils\ByteFormatter;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The trash-size warning.
 *
 * The interesting case is the one that is easy to get backwards: a trash directory that
 * has never been measured. Reading that as "0 bytes, comfortably under the threshold"
 * would silence the warning on precisely the installs that have never run the cleanup
 * task, which are the installs most likely to have a full disk.
 */
final class TrashSizeHealthCheckTest extends TestCase
{
    use AssertsNotChecked;
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const int GB = 1073741824;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('trashhealth') . '/trashhealth';
        mkdir($this->root . '/runtime', 0777, true);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** Off by default: a threshold nobody set is not a fault. */
    public function testNoWarningWhenTheThresholdIsUnset(): void
    {
        $this->writeReport(bytes: 900 * self::GB);

        self::assertSame([], $this->check(thresholdGb: 0)->issues());
    }

    public function testWarnsWhenTheMeasuredSizeExceedsTheThreshold(): void
    {
        $this->writeReport(bytes: 120 * self::GB, files: 4213);

        $issues = $this->check(thresholdGb: 100)->issues();

        self::assertCount(1, $issues);
        self::assertSame('trash.oversized', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringContainsString('120.00 GB', $issues[0]->message);
        self::assertStringContainsString('across 4,213 files at its last measurement', $issues[0]->message);
        self::assertSame('/settings/trash', $issues[0]->actionUrl);
    }

    public function testNoWarningWhenTheMeasuredSizeIsUnderTheThreshold(): void
    {
        $this->writeReport(bytes: 20 * self::GB);

        self::assertSame([], $this->check(thresholdGb: 100)->issues());
    }

    /**
     * Exactly at the threshold is not over it.
     *
     * The setting reads "warn above this size", and a row that fires the moment the trash
     * reaches the number the user chose is a row they cannot clear by setting the number
     * to what their trash actually is. The boundary belongs on the quiet side.
     */
    public function testATrashDirectoryExactlyAtTheThresholdDoesNotWarn(): void
    {
        $this->writeReport(2 * 1024 * 1024 * 1024);

        self::assertSame([], $this->check(2)->issues());
    }

    /** One byte over it does warn, so the comparison is a boundary and not an off switch. */
    public function testOneByteOverTheThresholdWarns(): void
    {
        $this->writeReport(2 * 1024 * 1024 * 1024 + 1);

        self::assertCount(1, $this->check(2)->issues());
    }

    /** A negative threshold is unset, the same as zero. Never a warning on every install. */
    public function testANegativeThresholdIsTreatedAsUnset(): void
    {
        $this->writeReport(500 * 1024 * 1024 * 1024);

        self::assertSame([], $this->check(-1)->issues());
    }

    /**
     * Never measured is not zero, and it is not fine either: once a person set a warning size, a
     * Trash folder nobody measured yet is a check that did not run, so Settings, Status says so
     * rather than that no problem was detected, and points at Measure Now.
     */
    public function testAnUnmeasuredTrashDirectoryIsNotCheckedRatherThanAZeroReading(): void
    {
        self::assertNotMeasuredYet($this->check(thresholdGb: 1)->issues());

        // ...and specifically not because it read a zero.
        $this->writeReport(bytes: 0);
        self::assertSame([], $this->check(thresholdGb: 1)->issues());
    }

    /** A report written before the Trash folder was measured holds no Trash row, which is no measurement of it either. */
    public function testAReportWithoutTheTrashFolderIsNotChecked(): void
    {
        self::assertSucceeded((new DirectorySizeReport())->write([
            ['key' => 'logs', 'label' => 'Logs', 'path' => '/data/logs', 'bytes' => 1, 'files' => 1, 'complete' => true],
        ], time()));

        self::assertNotMeasuredYet($this->check(thresholdGb: 1)->issues());
    }

    /** An empty report file is a write that did not finish, so it does not read, as a file cut short does not. */
    public function testAnEmptyReportFileIsNotChecked(): void
    {
        file_put_contents(DirectorySizeReport::path(), '');

        $issues = $this->check(thresholdGb: 1)->issues();
        self::assertNotChecked($issues, 'trash.oversized');
        self::assertSame('Could not check the size of the Trash folder', $issues[0]->title);
    }

    /**
     * A measurement that stopped short, because the walk hit its entry budget or a Trash folder was
     * not there, is a lower bound, so a figure under the warning size does not show that the Trash
     * folder is under it.
     */
    public function testAnIncompleteMeasurementUnderTheThresholdIsNotChecked(): void
    {
        $this->writeReport(bytes: 20 * self::GB, complete: false);

        $issues = $this->check(thresholdGb: 100)->issues();
        self::assertNotChecked($issues, 'trash.oversized');
        self::assertStringStartsWith('Tabularr could not read all of the Trash folder at its last measurement, so', $issues[0]->message);
    }

    /**
     * A report that is there but does not read is no measurement, so the size is not known, and
     * Settings, Status says it could not check it rather than that no problem was detected.
     */
    public function testAReportThatDoesNotReadIsNotChecked(): void
    {
        $this->writeReport(bytes: 0);
        file_put_contents(DirectorySizeReport::path(), '{"directories": [');

        self::assertNotChecked($this->check(thresholdGb: 1)->issues(), 'trash.oversized');
    }

    /**
     * A measurement that hit the walk's entry budget is a LOWER BOUND. Saying so is the
     * difference between a number a user can act on and one they will later find was
     * wrong.
     */
    public function testAnIncompleteMeasurementIsReportedAsALowerBound(): void
    {
        $this->writeReport(bytes: 500 * self::GB, complete: false);

        $issues = $this->check(thresholdGb: 100)->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString('at least', $issues[0]->message);
    }

    /** @param list<\App\Core\Health\HealthIssue> $issues */
    private static function assertNotMeasuredYet(array $issues): void
    {
        self::assertCount(1, $issues);
        self::assertSame(['trash.oversized.not_checked', HealthSeverity::NotChecked, 'Could not check the size of the Trash folder', '/settings/status#storage', 'Open Storage', false], [
            $issues[0]->key, $issues[0]->severity, $issues[0]->title, $issues[0]->actionUrl, $issues[0]->actionLabel, $issues[0]->dismissable,
        ]);
        self::assertStringStartsWith('Tabularr has not measured the Trash folder yet, so it does not know whether', $issues[0]->message);
    }

    private function check(int $thresholdGb): TrashSizeHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(
            static fn(string $key): int => $key === 'tasks.trash.size_warning_gb' ? $thresholdGb : 0,
        );

        return new TrashSizeHealthCheck($config, new DirectorySizeReport(), new ByteFormatter(), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );
    }

    private function writeReport(int $bytes, int $files = 10, bool $complete = true): void
    {
        self::assertSucceeded((new DirectorySizeReport())->write([
            [
                'key'      => 'trash',
                'label'    => 'Trash',
                'path'     => '/media/Trash',
                'bytes'    => $bytes,
                'files'    => $files,
                'complete' => $complete,
            ],
        ], time()));
    }
}
