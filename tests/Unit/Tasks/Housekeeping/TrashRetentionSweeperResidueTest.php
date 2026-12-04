<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\TrashRetentionSweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The behavioral remainder of {@see TrashRetentionSweeper} that an Infection run left standing:
 * the retention-days floor, the unresolvable-entry counter and the one report it drives,
 * and the two loops that must reach past their first skipped row.
 *
 * Most of this file's 60 escapes are `Concat` on message text, which is not worth
 * chasing. These are not: the floor decides whether the sweeper runs at all, the counter
 * is the only signal a user gets that some backups cannot be resolved, and a loop that
 * stops at its first unusable row leaves every later row's bytes on disk forever while
 * still reporting success.
 *
 * {@see TrashRetentionSweeperTest} owns the fixture shape; this file rebuilds the same
 * in-memory schema so the two can be read independently.
 */
final class TrashRetentionSweeperResidueTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $trashDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->trashDir = $this->createTemporaryDirectory('trashresidue');

        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_path TEXT NOT NULL,
            deleted_at TEXT,
            deleted_reason TEXT
        )');
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::mediaFileTrashEntriesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::stagedOutputRejectionsDdl());
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    // The retention floor

    /**
 * Retention is a whole number of days with a floor of zero, and zero means OFF. A
 * floor of one would turn "disabled" into "expire everything older than a day" on
 * every install that had explicitly turned it off.
 *
 * @return iterable<string, array{string, bool}>
 */
    public static function storedRetentionDays(): iterable
    {
        yield 'explicitly off' => ['0', false];
        yield 'negative, clamped to off' => ['-5', false];
        yield 'not a number' => ['nonsense', false];
        yield 'one day' => ['1', true];
        yield 'thirty days' => ['30', true];
    }

    #[DataProvider('storedRetentionDays')]
    public function testZeroRetentionDaysDisablesTheSweepEntirely(string $stored, bool $sweeps): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 400);

        $result = $this->sweeper(['tasks.trash.retention_days' => $stored])->run();

        self::assertTrue($result->isSuccess());
        if ($sweeps) {
            self::assertFileDoesNotExist($file);

            return;
        }
        self::assertSame(0, $result->getValue());
        self::assertSame('Trash retention is disabled (0 days).', $result->getMessage());
        self::assertFileExists($file);
    }

    /**
 * The cutoff is the retention period in whole days back from now. A file one day
 * inside the window is kept and one day outside it is expired. The boundary is the
 * only thing the setting means.
 *
 * @return iterable<string, array{int, bool}>
 */
    public static function fileAgesAroundTheCutoff(): iterable
    {
        yield 'well inside the window' => [10, true];
        yield 'a day inside the window' => [29, true];
        yield 'a day outside the window' => [31, false];
        yield 'well outside the window' => [400, false];
    }

    #[DataProvider('fileAgesAroundTheCutoff')]
    public function testTheCutoffIsTheRetentionPeriodInWholeDays(int $ageDays, bool $kept): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: $ageDays);

        $result = $this->sweeper(['tasks.trash.retention_days' => '30'])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame($kept ? 0 : 1, $result->getValue());
        $kept ? self::assertFileExists($file) : self::assertFileDoesNotExist($file);
    }

    // An unconfigured or unreachable trash root

    /**
 * Configured-but-empty and configured-but-unreachable are different answers, and the
 * difference is the point: one means nothing was ever set up, the other means a disk
 * is not plugged in and NOTHING may be marked removed on the strength of it.
 *
 * @return iterable<string, array{bool, string}>
 */
    public static function unusableTrashRoots(): iterable
    {
        yield 'unconfigured' => [true, 'Nothing expires because no trash directory is configured.'];
        yield 'unreachable' => [false, 'not reachable'];
    }

    #[DataProvider('unusableTrashRoots')]
    public function testAnUnusableTrashRootSaysWhichKindItIs(bool $empty, string $expected): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 400);
        $trashDir = $empty ? '' : $this->trashDir . '/gone';

        $result = $this->sweeper(['tasks.trash.retention_days' => '30'], $trashDir)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertStringContainsString('Expired 0 trashed file(s)', $result->getMessage());
        self::assertFileExists($file);
        self::assertNull($this->removedReason(1), 'Nothing may be recorded as removed.');
    }

    // The unresolvable-entry counter

    /**
 * Legacy entries recorded as a bare filename cannot be resolved to one file, and the
 * only trace of them is this count. It is reported once, after both passes, and only
 * when there is something to report. A run that resolved everything must not print
 * "Skipped 0 backup(s)".
 *
 * @return iterable<string, array{list<string>, int}>
 */
    public static function unresolvableEntryCounts(): iterable
    {
        yield 'none' => [['Show (2020)/backup-a.srt'], 0];
        yield 'one bare filename' => [['backup-a.srt'], 1];
        yield 'one traversal attempt' => [['../../etc/passwd'], 1];
        yield 'three of each kind' => [['bare-a.srt', '../escape.srt', 'bare-b.srt'], 3];
    }

    /**
 * @param list<string> $recordedNames
 */
    #[DataProvider('unresolvableEntryCounts')]
    public function testEveryUnresolvableEntryIsCountedAndReportedOnce(array $recordedNames, int $expected): void
    {
        $logger = new SpyLogger();
        $entries = array_map(
            static fn(string $name): array => ['role' => 'original_subtitle', 'filename' => $name, 'track' => null],
            $recordedNames,
        );
        $this->insertJobFile(50, $entries, ageDays: 90);

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => '30'], logger: $logger)->run()->isSuccess());

        $reports = array_values(array_filter(
            $logger->messagesAt(LogLevel::Notice),
            static fn(string $message): bool => str_contains($message, 'Skipped '),
        ));

        if ($expected === 0) {
            self::assertSame([], $reports, 'Nothing to skip means nothing to report.');

            return;
        }
        self::assertCount(1, $reports);
        self::assertStringContainsString(sprintf('Skipped %d trash copies', $expected), $reports[0]);
    }

    /**
 * Each copy has its own row. The row of an unresolvable entry is kept, because otherwise
 * the only record of a file still sitting in the trash tree is thrown away and nothing
 * ever comes back for it. The row of a deleted copy is cleared, even beside a kept one.
 */
    public function testALedgerRowIsClearedOnlyWhenEveryFileItNamesIsGone(): void
    {
        $resolved = $this->makeBackupCopy(50, 'Show (2020)/backup-a.srt');
        $this->insertJobFile(51, [
            ['role' => 'original_subtitle', 'filename' => 'Show (2020)/backup-b.srt', 'track' => null],
            ['role' => 'original_subtitle', 'filename' => 'bare-legacy.srt', 'track' => null],
        ], ageDays: 90);
        $partiallyResolved = $this->trashDir . '/Show (2020)/backup-b.srt';
        $this->ensureDirectory(dirname($partiallyResolved));
        file_put_contents($partiallyResolved, 'backup');

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => '30'])->run()->isSuccess());

        self::assertFileDoesNotExist($resolved);
        self::assertFileDoesNotExist($partiallyResolved, 'The resolvable entry is still deleted.');
        self::assertNull($this->jobFileTrashFiles(50), 'The resolved copy is forgotten.');
        self::assertSame('bare-legacy.srt', $this->jobFileTrashFiles(51), 'Only the unresolvable entry is kept.');
    }

    // The loops reach past their first skipped row

    /**
 * The media pass skips a pointer it cannot act on and carries on. A batch is every
 * due row in the library, so stopping at the first unusable one leaves the rest of
 * the trash tree on disk with the job still reporting success.
 */
    public function testAnUnusableMediaPointerDoesNotStopTheRowsBehindIt(): void
    {
        $this->insertRawTrashPointer(1, '   ');
        $second = $this->makeTrashedMediaFile(2, ageDays: 90);
        $third = $this->makeTrashedMediaFile(3, ageDays: 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => '30'])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
        self::assertFileDoesNotExist($second);
        self::assertFileDoesNotExist($third);
    }

    /** A copy already gone does not stop the pass either. It is a different fact, not an end. */
    public function testACopyAlreadyGoneDoesNotStopThePass(): void
    {
        $vanished = $this->makeTrashedMediaFile(1, ageDays: 90);
        unlink($vanished);
        $second = $this->makeTrashedMediaFile(2, ageDays: 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => '30'])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue(), 'Only the one this pass actually deleted.');
        self::assertSame('missing', $this->removedReason(1));
        self::assertSame('expired', $this->removedReason(2));
        self::assertFileDoesNotExist($second);
    }

    /**
 * The backup pass reaches every entry of every row: an unresolvable entry, a
 * traversal attempt and an entry that is simply not on disk each skip to the next
 * rather than ending the row or the pass.
 */
    public function testTheBackupPassReachesEveryEntryOfEveryRow(): void
    {
        $this->insertJobFile(50, [
            ['role' => 'original_subtitle', 'filename' => 'bare-legacy.srt', 'track' => null],
            ['role' => 'original_subtitle', 'filename' => '../escape.srt', 'track' => null],
            ['role' => 'original_subtitle', 'filename' => 'Show (2020)/not-on-disk.srt', 'track' => null],
            ['role' => 'original_subtitle', 'filename' => 'Show (2020)/real.srt', 'track' => null],
        ], ageDays: 90);
        $this->ensureDirectory($this->trashDir . '/Show (2020)');
        $real = $this->trashDir . '/Show (2020)/real.srt';
        file_put_contents($real, 'backup');

        $second = $this->makeBackupCopy(51, 'Show (2020)/second.srt');

        $result = $this->sweeper(['tasks.trash.retention_days' => '30'])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
        self::assertFileDoesNotExist($real);
        self::assertFileDoesNotExist($second);
    }

    /**
 * A recorded name carrying this platform's own separator at the front joins to the
 * root with exactly one. The ltrim strips both spellings, because the ledger is
 * written on whichever host produced it.
 */
    public function testALeadingPlatformSeparatorIsStrippedBeforeTheJoin(): void
    {
        $backup = $this->makeBackupCopy(50, DIRECTORY_SEPARATOR . 'Show (2020)' . DIRECTORY_SEPARATOR . 'backup-a.srt');

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => '30'])->run()->isSuccess());

        self::assertFileExists($backup);
    }

    // Fixtures

    /** @param array<string, string> $settings */
    private function sweeper(array $settings = [], ?string $trashDir = null, ?LoggerInterface $logger = null): TrashRetentionSweeper
    {
        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('getByKey')->willReturnCallback(
            static function (string $key) use ($settings): Result {
                if (array_key_exists($key, $settings)) {
                    return Result::successWithArray(['key' => $key, 'value' => Cast::toString($settings[$key])]);
                }

                return Result::successWithArray([]);
            },
        );

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($trashDir ?? $this->trashDir);

        $logger ??= self::createStub(LoggerInterface::class);

        $locations = \Tests\Support\TrashLocationsFactory::forConfig($config);

        return new TrashRetentionSweeper(
            $libraryDb,
            $locations,
            $settingsRepo,
            new DirectoryTools(self::createStub(LoggerInterface::class)),
            FixedWritePolicy::readAndWrite(),
            $logger,
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            new \App\Library\Files\TrashCopyRepository($libraryDb, new SqliteRunnerFactory(), $locations, self::createStub(LoggerInterface::class)),
            (function () {
                $adopter = self::createStub(\App\Library\Files\TrashCopyAdopter::class);
                $adopter->method('run')->willReturn(\App\Core\Models\Result::successWithArray(['adopted' => 0, 'recorded' => 0, 'unnamed' => 0, 'missing' => 0, 'unreachable' => 0]));

                return $adopter;
            })(),
        );
    }

    private function makeTrashedMediaFile(int $id, int $ageDays): string
    {
        $path = $this->trashDir . '/MoveToTrash/Show (2020)/file-' . $id . '.mkv';
        $this->ensureDirectory(dirname($path));
        file_put_contents($path, 'trashed');

        $stmt = $this->db->prepare('INSERT INTO media_files (id, file_path, deleted_at, deleted_reason) VALUES (:id, :p, :d, :r)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':p', '/library/Show/file-' . $id . '.mkv', SQLITE3_TEXT);
        $stmt->bindValue(':d', $this->daysAgo($ageDays), SQLITE3_TEXT);
        $stmt->bindValue(':r', 'trashed', SQLITE3_TEXT);
        $stmt->execute();

        // The volume is recorded as a real trashing records it, from the copy's folder.
        $this->insertRawTrashPointer($id, $path, (new VolumeIdentity())->of(dirname($path)));

        return $path;
    }

    private function insertRawTrashPointer(int $mediaFileId, string $trashedPath, ?string $volume = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trash_volume) VALUES (:id, :p, :v)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':p', $trashedPath, SQLITE3_TEXT);
        $stmt->bindValue(':v', $volume, $volume === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->execute();
    }

    private function makeBackupCopy(int $rowId, string $recordedName): string
    {
        $path = $this->trashDir . '/' . ltrim($recordedName, '/' . DIRECTORY_SEPARATOR);
        $this->ensureDirectory(dirname($path));
        file_put_contents($path, 'backup');

        $this->insertJobFile($rowId, [['role' => 'original_subtitle', 'filename' => $recordedName, 'track' => null]], 90);

        return $path;
    }

    /**
     * One task_trash_copies row per entry for run `$jobId`, each path written verbatim.
     *
     * @param list<array{role: string, filename: string, track: int|null}> $entries
     */
    private function insertJobFile(int $jobId, array $entries, int $ageDays): void
    {
        foreach ($entries as $entry) {
            $stmt = $this->db->prepare(
                "INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
                 VALUES (1, '/library/source.mkv', :job, 'task', :role, :path, :c)",
            );
            /** @var SqliteStatement $stmt */
            $stmt->bindValue(':job', $jobId, SQLITE3_INTEGER);
            $stmt->bindValue(':role', $entry['role'], SQLITE3_TEXT);
            $stmt->bindValue(':path', $entry['filename'], SQLITE3_TEXT);
            $stmt->bindValue(':c', $this->daysAgo($ageDays), SQLITE3_TEXT);
            $stmt->execute();
        }
    }

    private function removedReason(int $mediaFileId): ?string
    {
        $value = $this->db->querySingle(
            'SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = ' . $mediaFileId,
        );

        return is_string($value) ? $value : null;
    }

    /** The paths run `$jobId` still has rows for, joined, or null when it has none. */
    private function jobFileTrashFiles(int $jobId): ?string
    {
        $value = $this->db->querySingle('SELECT group_concat(trash_path) FROM task_trash_copies WHERE job_id = ' . $jobId);

        return is_string($value) ? $value : null;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }
}
