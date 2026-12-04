<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\LibraryScanRunner;
use App\Library\Scanner\MediaManagerQuickSyncRunner;
use App\Library\ValueObjects\ScanGates;
use PHPUnit\Framework\TestCase;

final class LibraryScanRunnerTest extends TestCase
{
    public function testRunDelegatesToScannerAndLogs(): void
    {
        $stats = self::createStub(ScanStats::class);
        $stats->method('getTotalScanned')->willReturn(100);
        $stats->method('getFastPathHits')->willReturn(80);
        $stats->method('getSlowPathChecks')->willReturn(20);
        $stats->method('getNewFiles')->willReturn(5);
        $stats->method('getRenamed')->willReturn(2);
        $stats->method('getMoved')->willReturn(1);
        $stats->method('getMissing')->willReturn(0);

        $scanner = $this->createMock(LibraryScanner::class);
        $scanner->expects($this->once())
            ->method('scan')
            ->willReturn(Result::successWithObject($stats));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')->with('Library scan complete. Scanned 100 files, reused 80 unchanged files, checked 20 files in detail, added 5, renamed 2, moved 1, changed 0, found 0 missing, 0 outside the libraries, 0 unreadable and 0 with paths that are too long.');

        $quickSync = $this->createMock(MediaManagerQuickSyncRunner::class);
        // No directory prefix to quick sync should NOT be called
        $quickSync->expects($this->never())->method('run');

        $task = new LibraryScanRunner($scanner, $quickSync, $logger);
        self::assertTrue($task->run(ScanGates::scanAndUpdate())->isSuccess());
    }

    /**
 * The stats have to ride out on the Result, not just into the log.
 *
 * This runner logged them and returned `Result<null>`, so its one caller.
 * {@see \App\Tasks\Cli\LibraryScanCliRunner}, the owned-job path for
 * `bin/library-scan.php`. Had nothing to finalize the job with and passed a
 * hardcoded null message. A direct CLI run that refused every file it walked
 * therefore closed as an unremarkable success, which is the exact silence the
 * unowned counting was added to break.
 */
    public function testTheStatsTravelOnTheResultSoTheCallerCanReportThem(): void
    {
        $stats = new ScanStats();
        $stats->incrementUnownedFiles();

        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));

        $logger = self::createStub(LoggerInterface::class);
        $quickSync = self::createStub(MediaManagerQuickSyncRunner::class);

        $task = new LibraryScanRunner($scanner, $quickSync, $logger);
        $result = $task->run(ScanGates::scanAndUpdate());

        self::assertTrue($result->isSuccess());
        $returned = $result->getValue();
        self::assertInstanceOf(ScanStats::class, $returned);
        self::assertSame(1, $returned->getUnownedFiles());
    }

    /**
 * The quick Servarr sync is for explicit single-prefix callers only - the
 * scanner already ran a scoped force sync, and an unscoped quick sync here
 * is a second full-library pass. A blank prefix is not a prefix.
 */
    public function testTheQuickSyncRunsOnlyForANonBlankPrefix(): void
    {
        foreach ([null, '', '   '] as $noPrefix) {
            $quickSync = $this->createMock(MediaManagerQuickSyncRunner::class);
            $quickSync->expects($this->never())->method('run');

            $runner = new LibraryScanRunner(
                $this->scannerReturningStats(),
                $quickSync,
                self::createStub(LoggerInterface::class),
            );

            self::assertTrue($runner->run(new ScanGates(), $noPrefix)->isSuccess());
        }
    }

    private function scannerReturningStats(): LibraryScanner
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject(self::createStub(ScanStats::class)));
        return $scanner;
    }

    public function testRunTriggersQuickSyncWithDirectoryPrefix(): void
    {
        $stats = self::createStub(ScanStats::class);
        $stats->method('getTotalScanned')->willReturn(50);
        $stats->method('getFastPathHits')->willReturn(40);
        $stats->method('getSlowPathChecks')->willReturn(10);
        $stats->method('getNewFiles')->willReturn(0);
        $stats->method('getRenamed')->willReturn(0);
        $stats->method('getMoved')->willReturn(0);
        $stats->method('getMissing')->willReturn(0);

        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));

        $quickSync = $this->createMock(MediaManagerQuickSyncRunner::class);
        $quickSync->expects($this->once())
            ->method('run')
            ->with('/media/shows');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('Library scan complete. Scanned 50 files, reused 40 unchanged files, checked 10 files in detail, added 0, renamed 0, moved 0, changed 0, found 0 missing, 0 outside the libraries, 0 unreadable and 0 with paths that are too long.');

        $task = new LibraryScanRunner($scanner, $quickSync, $logger);
        self::assertTrue($task->run(ScanGates::scanAndUpdate(), '/media/shows')->isSuccess());
    }

    /**
 * A failed scan has to come back as a failure, not just as a log line.
 *
 * This returned void until a scan of a nonexistent path made the gap visible: the
 * runner logged the error, {@see \App\Tasks\Cli\LibraryScanCliRunner} saw
 * nothing to react to, and the CLI finalized its job as `completed` and exited 0.
 * A clean run over a library it never opened.
 */
    public function testRunHandsBackTheScanFailureInsteadOfOnlyLoggingIt(): void
    {
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')
            ->willReturn(Result::runtimeFailure('Scan failed.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())
            ->method('info');

        $quickSync = self::createStub(MediaManagerQuickSyncRunner::class);

        $task = new LibraryScanRunner($scanner, $quickSync, $logger);
        $result = $task->run(ScanGates::scanAndUpdate());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Scan failed.', $result->getMessage());
    }

    /**
     * The scan's own failure comes back, so the CLI can tell a scope with nothing to open
     * from a fault. A copy as a runtime failure lost that, and a hand-run scan of a folder
     * that had just gone logged "Scan failed" at error.
     */
    public function testTheScansOwnFailureComesBackUnloggedSoTheCallerCanTellItsKind(): void
    {
        $failure = Result::fileNotFoundFailure('Nothing to scan. None of these paths could be opened: /media/tv.');
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn($failure);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $task = new LibraryScanRunner($scanner, self::createStub(MediaManagerQuickSyncRunner::class), $logger);

        self::assertSame($failure, $task->run(ScanGates::scanAndUpdate()));
    }

    public function testASuccessfulRunReportsSuccess(): void
    {
        $stats = self::createStub(ScanStats::class);
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('scan')->willReturn(Result::successWithObject($stats));

        $logger = self::createStub(LoggerInterface::class);
        $task = new LibraryScanRunner(
            $scanner,
            self::createStub(MediaManagerQuickSyncRunner::class),
            $logger,
        );

        self::assertTrue($task->run(ScanGates::scanAndUpdate())->isSuccess());
    }
}
