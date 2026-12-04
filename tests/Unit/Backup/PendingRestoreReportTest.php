<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\PendingRestoreReport;
use App\Backup\RestoreOutcome;
use App\Backup\RestoreReportService;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Scheduling\ScheduleRealigner;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The boot half of a restore that had to be split across a restart.
 *
 * The load-bearing property is the handshake: this must do nothing at all unless
 * {@see SqliteFileSwap::applyPending()} has promoted the parked report, because that
 * promotion is the only evidence the swap actually happened. Announcing a restore that is
 * still waiting for a boot. Or realigning the schedules of a database that was not
 * replaced. Is worse than showing nothing.
 */
#[AllowMockObjectsWithoutExpectations]
final class PendingRestoreReportTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $dbPath;

    /** @var MockObject&RestoreReportService */
    private RestoreReportService $reportService;

    /** @var MockObject&ScheduleRealigner */
    private ScheduleRealigner $realigner;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('pending_report');
        $this->dbPath = $this->dir . '/tabularr.db';
        touch($this->dbPath);

        $this->reportService = $this->createMock(RestoreReportService::class);
        $this->realigner = $this->createMock(ScheduleRealigner::class);
    }

    public function testAnOrdinaryBootDoesNothing(): void
    {
        $this->reportService->expects(self::never())->method('store');
        $this->realigner->expects(self::never())->method('realignOverdue');

        $promoted = $this->service()->promoteIfPending();

        self::assertTrue($promoted->isSuccess());
        self::assertFalse($promoted->getValue());
    }

    public function testAReportStillParkedUnderThePendingNameIsIgnored(): void
    {
        // The swap was refused again, so the database is unchanged and there is nothing to
        // announce. Only applyPending() renames this to the applicable name.
        file_put_contents(SqliteFileSwap::pendingReportPath($this->dbPath), json_encode($this->outcome()->toArray()));
        $this->reportService->expects(self::never())->method('store');

        $promoted = $this->service()->promoteIfPending();
        self::assertTrue($promoted->isSuccess());
        self::assertFalse($promoted->getValue());
    }

    public function testAPromotedReportIsStoredAndTheHandshakeFileIsConsumed(): void
    {
        $this->parkApplicableReport();
        $this->realigner->method('realignOverdue')->willReturn(Result::successWithArray([], 'realign')->withCategory('test'));
        $this->reportService->expects(self::once())->method('store')->willReturn(Result::success('stored')->withCategory('test'));

        $promoted = $this->service()->promoteIfPending();

        self::assertTrue($promoted->isSuccess());
        self::assertTrue($promoted->getValue());
        self::assertSame(LogLevel::Notice, $promoted->getLogLevel(), 'A restore that landed is no Events row of its own.');
        self::assertFileDoesNotExist(
            SqliteFileSwap::applicableReportPath($this->dbPath),
            'The report must be consumed, or every boot would announce the same restore.',
        );
    }

    public function testThePromotedReportIsNoLongerMarkedDeferredAndCarriesTheRealignedSchedules(): void
    {
        // `deferred` still true would tell the user to wait for a restart that has already
        // happened; the schedules are work that had no live database to run against until
        // this boot.
        $this->parkApplicableReport();
        $this->realigner->method('realignOverdue')
            ->willReturn(Result::successWithArray(['Back Up Database'], 'realign')->withCategory('test'));

        $stored = null;
        $this->reportService->method('store')->willReturnCallback(
            static function (RestoreOutcome $outcome) use (&$stored): Result {
                $stored = $outcome;
                return Result::success('stored')->withCategory('test');
            },
        );

        self::assertTrue($this->service()->promoteIfPending()->isSuccess());

        self::assertInstanceOf(RestoreOutcome::class, $stored);
        self::assertFalse($stored->deferred);
        self::assertSame(['Back Up Database'], $stored->schedulesRealigned);
        self::assertSame([], $stored->notes);
    }

    public function testTheSchedulesAreRealignedOnThisPathToo(): void
    {
        // Without this the scheduler's first tick after the restart fires every schedule
        // the backup left overdue. The reported bug, one restart later.
        $this->parkApplicableReport();
        $this->realigner->expects(self::once())->method('realignOverdue')
            ->willReturn(Result::successWithArray([], 'realign')->withCategory('test'));
        $this->reportService->method('store')->willReturn(Result::success('stored')->withCategory('test'));

        self::assertTrue($this->service()->promoteIfPending()->isSuccess());
    }

    public function testARealignThatFailsIsReportedAsANoteRatherThanLosingTheReport(): void
    {
        $this->parkApplicableReport();
        $this->realigner->method('realignOverdue')->willReturn(Result::databaseFailure('no schedules table')->withCategory('test'));

        $stored = null;
        $this->reportService->method('store')->willReturnCallback(
            static function (RestoreOutcome $outcome) use (&$stored): Result {
                $stored = $outcome;
                return Result::success('stored')->withCategory('test');
            },
        );

        $promoted = $this->service()->promoteIfPending();

        self::assertTrue($promoted->isSuccess());
        self::assertTrue($promoted->getValue());
        self::assertInstanceOf(RestoreOutcome::class, $stored);
        self::assertCount(1, $stored->notes);
        self::assertStringContainsString('realigned', $stored->notes[0]);
    }

    /** A boot beside the one realigning the schedules waits for it, or its first tick fires all of them. */
    public function testTheReportStaysUntilTheSchedulesAreRealigned(): void
    {
        $this->parkApplicableReport();
        $this->realigner->method('realignOverdue')->willReturnCallback(function (): Result {
            self::assertFileExists(SqliteFileSwap::applicableReportPath($this->dbPath));

            return Result::successWithArray([], 'realigned')->withCategory('test');
        });
        $this->reportService->method('store')->willReturn(Result::success('stored')->withCategory('test'));

        self::assertTrue($this->service()->promoteIfPending()->getValue());

        self::assertFileDoesNotExist(SqliteFileSwap::applicableReportPath($this->dbPath));
    }

    public function testAnUnreadableParkedReportIsConsumedRatherThanRetriedForever(): void
    {
        file_put_contents(SqliteFileSwap::applicableReportPath($this->dbPath), 'not json');
        $this->reportService->expects(self::never())->method('store');

        $promoted = $this->service()->promoteIfPending();

        self::assertTrue($promoted->isSuccess());
        self::assertFalse($promoted->getValue());
        self::assertFileDoesNotExist(SqliteFileSwap::applicableReportPath($this->dbPath));
    }

    private function parkApplicableReport(): void
    {
        file_put_contents(
            SqliteFileSwap::applicableReportPath($this->dbPath),
            json_encode($this->outcome()->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    private function outcome(): RestoreOutcome
    {
        return new RestoreOutcome(
            backupId           : 3,
            backupName         : 'backup_v0.1.0_20260807_080006',
            backupTakenAt      : '2026-08-07 08:00:06',
            restoredAt         : '2026-08-14 12:00:00',
            safetyBackupName   : '',
            schedulesRealigned : [],
            migrating          : false,
            deferred           : true,
            configRecoveredPath: '',
            notes              : [],
        );
    }

    private function service(): PendingRestoreReport
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDatabasePath')->willReturn($this->dbPath);

        return new PendingRestoreReport(
            $libraryDb,
            $this->reportService,
            $this->realigner,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }
}
