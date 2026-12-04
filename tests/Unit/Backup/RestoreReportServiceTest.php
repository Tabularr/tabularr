<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\RestoreOutcome;
use App\Backup\RestoreReportService;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\HeldRemoval;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The post-restore report's storage and its counting.
 *
 * The two properties worth pinning are the ones the design turns on: the report is NOT
 * consumed by being read (a reload that raced the dialog would otherwise take it away
 * unread), and the counts come from the database as it is at render time rather than from
 * anything the restore captured. Which is what lets one report shape serve the in-place
 * path and the deferred one.
 */
final class RestoreReportServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $dir;
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('restore_report');
        $this->dbPath = $this->dir . '/tabularr.db';

        $this->db = new SqliteConnection($this->dbPath);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE app_settings (key TEXT PRIMARY KEY)');
        $this->db->exec('CREATE TABLE libraries (id TEXT PRIMARY KEY)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAStoredReportIsReadBackAndIsNotConsumedByReadingIt(): void
    {
        $service = $this->service();
        self::assertTrue($service->store($this->outcome())->isSuccess());

        self::assertNotNull($service->pendingReport(), 'The report must be there the first time.');
        self::assertNotNull(
            $service->pendingReport(),
            'Reading must not consume it: the page can reload before the dialog is ever seen.',
        );
    }

    public function testDismissingIsWhatConsumesIt(): void
    {
        $service = $this->service();
        self::assertTrue($service->store($this->outcome())->isSuccess());

        $service->dismiss();

        self::assertNull($service->pendingReport());
    }

    public function testDismissingNothingIsNotAnError(): void
    {
        $service = $this->service();

        $service->dismiss();

        self::assertNull($service->pendingReport());
    }

    public function testThereIsNoReportWhenNoRestoreHasHappened(): void
    {
        self::assertNull($this->service()->pendingReport());
    }

    public function testTheOutcomeRoundTripsThroughTheStoredFile(): void
    {
        $service = $this->service();
        self::assertTrue($service->store($this->outcome())->isSuccess());

        $report = $service->pendingReport();
        self::assertNotNull($report);
        $outcome = $report['outcome'];
        self::assertSame('backup_v0.1.0_20260810_010000', $outcome->backupName);
        self::assertSame('pre_restore_v0.1.0_20260814_120000', $outcome->safetyBackupName);
        self::assertSame(['Back Up Database'], $outcome->schedulesRealigned);
        self::assertSame(['A library path is missing.'], $outcome->notes);
    }

    public function testCountsAreReadFromTheLiveDatabaseAtRenderTime(): void
    {
        $service = $this->service();
        self::assertTrue($service->store($this->outcome())->isSuccess());
        $this->db->exec('INSERT INTO media_files (id) VALUES (1), (2), (3)');

        $report = $service->pendingReport();
        self::assertNotNull($report);
        self::assertSame(3, $this->countFor($report['counts'], 'Media files'));
    }

    /** Restore Complete says what the guard holds, with the two answers and what each is about. */
    public function testRestoreCompleteOffersTheTwoAnswersToAHeldRemoval(): void
    {
        $library = static fn(string $id, string $name): Library => new Library($id, $name, '', [new LibraryPath('/media/' . $id, 'movie', 1, null, false)]);
        $removal = new HeldRemoval([$library('films', 'Films')], [$library('kids', 'Kids')], 1200, ['mtime' => 1, 'hash' => 'x']);
        $views = new CheckedViewRenderer(dirname(__DIR__, 3) . '/src/Web/Views');
        $with = $views->render('partials/restore-report-modal.php', ['outcome' => $this->outcome(), 'heldPanel' => new HeldLibrariesPanel($removal)]);
        $without = $views->render('partials/restore-report-modal.php', ['outcome' => $this->outcome(), 'heldPanel' => null]);
        $unread = $views->render('partials/restore-report-modal.php', ['outcome' => $this->outcome(), 'heldPanel' => new HeldLibrariesPanel(null, 'It could not be read.')]);

        self::assertStringContainsString('Libraries on Hold', $with);
        self::assertStringContainsString('On hold: Films, with 1,200 files. config.json names Kids in their place.', str_replace("\u{A0}", ' ', html_entity_decode(strip_tags($with))));
        self::assertSame(2, substr_count($with, 'hx-post="/partials/settings/restore-report/held-libraries"'));
        self::assertSame(2, substr_count($with, $removal->fingerprint));
        self::assertStringContainsString('data-confirm-check="', $with);
        self::assertSame(2, substr_count($with, 'data-confirm-focus="cancel"'));
        self::assertStringContainsString('href="/settings/status?setting=status.health#health"', $with);
        self::assertStringNotContainsString('bulk_delete_guard_percent', $with);
        self::assertStringNotContainsString('href="/settings/libraries"', $with);
        self::assertStringNotContainsString('Libraries on Hold', $without);
        self::assertStringContainsString('It could not be read.', $unread);
        self::assertStringNotContainsString('hx-post="/partials/settings/restore-report/held-libraries"', $unread);
    }

    public function testATableThisSchemaDoesNotHaveIsOmittedRatherThanCountedAsZero(): void
    {
        // A restored backup can be a schema behind until the migration runner catches it
        // up. "0 title tags" for a table that does not exist yet is a false alarm on the
        // one screen whose whole job is reassurance.
        $report = $this->reportFor($this->outcome());

        self::assertNull($this->countFor($report['counts'], 'Title tags'));
        self::assertSame(0, $this->countFor($report['counts'], 'Media files'));
    }

    public function testTheDatabaseFileItselfIsReported(): void
    {
        $report = $this->reportFor($this->outcome());

        self::assertSame($this->dbPath, $report['databasePath']);
        self::assertGreaterThan(0, $report['databaseBytes']);
    }

    public function testAnUnreadableReportFileIsDiscardedRatherThanRenderedAsAnEmptyDialog(): void
    {
        $service = $this->service();
        self::assertTrue($service->store($this->outcome())->isSuccess());
        file_put_contents($this->reportPath(), 'not json');

        self::assertNull($service->pendingReport());
        self::assertFileDoesNotExist($this->reportPath(), 'A report that cannot be read must not be retried forever.');
    }

    /** @return array{outcome: RestoreOutcome, counts: list<array{label: string, count: int}>, databasePath: string, databaseBytes: int, schemaVersion: int} */
    private function reportFor(RestoreOutcome $outcome): array
    {
        $service = $this->service();
        self::assertTrue($service->store($outcome)->isSuccess());
        $report = $service->pendingReport();
        self::assertNotNull($report);

        return $report;
    }

    /** @param list<array{label: string, count: int}> $counts */
    private function countFor(array $counts, string $label): ?int
    {
        foreach ($counts as $row) {
            if ($row['label'] === $label) {
                return $row['count'];
            }
        }

        return null;
    }

    private function outcome(): RestoreOutcome
    {
        return new RestoreOutcome(
            backupId           : 7,
            backupName         : 'backup_v0.1.0_20260810_010000',
            backupTakenAt      : '2026-08-10 01:00:00',
            restoredAt         : '2026-08-14 12:00:05',
            safetyBackupName   : 'pre_restore_v0.1.0_20260814_120000',
            schedulesRealigned : ['Back Up Database'],
            migrating          : false,
            deferred           : false,
            configRecoveredPath: '',
            notes              : ['A library path is missing.'],
        );
    }

    private function reportPath(): string
    {
        return $this->dir . '/restore-report.json';
    }

    private function service(): RestoreReportService
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($this->dbPath);

        return new RestoreReportService(
            $this->reportPath(),
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }
}
