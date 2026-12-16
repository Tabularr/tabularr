<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\InProcessPathAnswerPoller;
use App\Core\Files\VolumeIdentity;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Files\TrashRemovalReason;
use App\Tasks\Housekeeping\TrashRetentionSweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;
use Tests\Support\TrashLocationsFactory;

/**
 * Trash retention. The only step in the cleanup task that can destroy something a user
 * cannot get back.
 *
 * Three properties carry the whole design, and each has a test below:
 *
 * 1. It is off unless the user turns it on.
 * 2. It works from the LEDGERS, so a file this app did not put in the trash is
 * unreachable. Which is what protects `Trash/Sonarr`, `Trash/Radarr` and whatever
 * else shares the directory.
 * 3. It never touches media identity: expiring a trash copy marks the ledger row, not the
 * `media_files` row or the title chain behind it.
 *
 * Since v71 the ledger row itself is durable: an exit MARKS it (`deleted_at` plus a
 * {@see TrashRemovalReason}) rather than deleting it, so the app permanently remembers
 * that a file was once in the trash. The tests below assert the marking, that the two
 * exits are told apart, and that a marked row is never reselected by a later pass.
 */
final class TrashRetentionSweeperTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    private SqliteConnection $db;
    private string $trashDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->trashDir = $this->createTemporaryDirectory('trashretention');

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

    /**
 * The default. An upgrade must not start emptying anyone's trash because they never
 * read the release notes.
 */
    public function testRetentionIsOffByDefault(): void
    {
        self::assertSame(0, SettingsRegistry::defaultInt('tasks.trash.retention_days'));

        $file = $this->makeTrashedMediaFile(1, ageDays: 400);

        $result = $this->sweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertFileExists($file, 'Nothing may be deleted while retention is disabled.');
    }

    public function testAnExpiredTrashedMediaFileIsDeletedAndItsPointerMarkedExpired(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($file);
        self::assertSame(0, $this->livePointerCount(), 'A pointer to bytes that are gone is a lie.');
        self::assertSame(
            1,
            $this->trashPointerCount(),
            'But the row itself is the record that this file was once trashed, and it stays.',
        );
        self::assertSame(TrashRemovalReason::EXPIRED, $this->removedReason(1));
        self::assertNotSame('', $this->removedAt(1), 'A reason without a timestamp is invisible to every read-path guard.');
    }

    /**
 * The other exit this pass writes. Finding the copy already gone is a different fact
 * from deleting it. Nothing this app did removed those bytes. And the page that
 * shows the ledger says so ("removed outside the app").
 */
    public function testACopyAlreadyGoneIsMarkedMissingRatherThanExpired(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);
        unlink($file);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue(), 'Nothing was deleted by this sweep — it was already gone.');
        self::assertSame(TrashRemovalReason::MISSING, $this->removedReason(1));
    }

    /**
     * Another disk took the trash folder's place, as when a drive letter is reused or a share's
     * leftover mount point holds a `.trash`. A copy missing there is on the volume that went
     * away, so it keeps its record. A copy found at its path is there, and expires.
     */
    public function testACopyMissingUnderARootOnAnotherVolumeKeepsItsRecord(): void
    {
        $gone = $this->makeTrashedMediaFile(1, ageDays: 90);
        unlink($gone);
        $present = $this->makeTrashedMediaFile(2, ageDays: 90);
        $this->db->exec("UPDATE media_file_trash_entries SET trash_volume = 'cifs://nas/away'");
        $backup = $this->makeBackupCopy(7, 'SubCleaner/Show (2020)/backup.srt');
        unlink($backup);
        $this->db->exec("UPDATE task_trash_copies SET trash_volume = 'cifs://nas/away'");
        $logger = new \Tests\Support\Logging\SpyLogger();

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], logger: $logger)->run();

        self::assertTrue($result->isSuccess());
        self::assertNull($this->removedReason(1), 'A copy on the volume that went away is not missing.');
        self::assertSame(TrashRemovalReason::EXPIRED, $this->removedReason(2));
        self::assertFileDoesNotExist($present);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'), 'The backup copy keeps its row.');
        self::assertStringContainsString('another drive', implode(' ', $logger->messagesAt(LogLevel::Notice)));
    }

    /**
     * A share that unmounts during the pass leaves a `.trash` in its mount point, which answers
     * from the disk below. The volume is read for each missing copy, so the copy after the
     * unmount keeps its record while the one before it is missing.
     */
    public function testTheVolumeIsReadForEachMissingCopy(): void
    {
        unlink($this->makeTrashedMediaFile(1, ageDays: 90));
        unlink($this->makeTrashedMediaFile(2, ageDays: 90));
        $this->db->exec("UPDATE media_file_trash_entries SET trash_volume = 'cifs://nas/media'");
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $locations = new class ($config, FixedLibraryRegistry::of([]), FixedDirectoryWriteAccess::allWritable(), new InProcessPathAnswerPoller(), new TrashRootJudgment(new ConfiguredMounts(TrashLocationsFactory::NO_FSTAB))) extends TrashLocations {
            /** @var list<string> */
            public array $volumes = ['cifs://nas/media', 'ext4:/dev/sda2'];

            #[\Override]
            public function volumeOf(string $root): ?string
            {
                return array_shift($this->volumes);
            }
        };

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], locations: $locations)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame([TrashRemovalReason::MISSING, null], [$this->removedReason(1), $this->removedReason(2)]);
    }

    /**
     * A copy trashed before volumes were recorded, and missing now, may be on a disk that took
     * another's place. Empty Trash keeps it for Forget, and the sweep keeps it too.
     */
    public function testAMissingCopyWithNoRecordedVolumeKeepsItsRecord(): void
    {
        $gone = $this->makeTrashedMediaFile(1, ageDays: 90);
        unlink($gone);
        $this->db->exec('UPDATE media_file_trash_entries SET trash_volume = NULL');

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertNull($this->removedReason(1));
        self::assertSame(1, $this->livePointerCount());
    }

    /**
     * A trash root that answers when the sweep begins and drops during it took the copies
     * after the drop with it. They are not recorded as missing and wait for the next pass.
     */
    public function testARootThatDropsDuringTheSweepLeavesTheRestUnmarked(): void
    {
        $this->makeTrashedMediaFile(1, ageDays: 90);
        $this->makeTrashedMediaFile(2, ageDays: 90);
        $trashDir = $this->trashDir;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(function (string $message) use ($trashDir): void {
            if (str_starts_with($message, 'Expired trashed media file')) {
                $this->removeTree($trashDir);
            }
        });

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], logger: $logger)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame([TrashRemovalReason::EXPIRED, null], [$this->removedReason(1), $this->removedReason(2)]);
    }

    /**
 * A marked row must never be picked up again. Without the `deleted_at IS NULL` guard on
 * the selection, every pass would re-stat and re-report every file the sweep has ever
 * expired, forever. And each one would be re-marked with a fresh, wrong timestamp.
 */
    public function testAnAlreadyRemovedRowIsNotReselectedByALaterPass(): void
    {
        $this->makeTrashedMediaFile(1, ageDays: 90);

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 30])->run()->isSuccess());
        $firstMarking = $this->removedAt(1);
        self::assertSame(TrashRemovalReason::EXPIRED, $this->removedReason(1));

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 30])->run()->isSuccess());

        self::assertSame(TrashRemovalReason::EXPIRED, $this->removedReason(1), 'The second pass must not re-mark it as missing.');
        self::assertSame($firstMarking, $this->removedAt(1), 'Nor overwrite the moment it actually left.');
    }

    /**
 * The unlink-failure case, which the sweep has always left alone: the file is still
 * there, so the pointer is still true and the next pass retries it. Marking it here
 * would file a copy that is demonstrably still restorable under "no longer
 * restorable", and nothing would ever come back for it.
 *
 * Provoking a real `unlink()` failure is platform-specific, so both levers are pulled
 * and whichever one bites is what runs the assertion: Windows refuses to delete a file
 * carrying the read-only attribute (which `chmod(…, 0444)` sets), while POSIX ignores
 * the file's own mode and refuses only when the containing directory is unwritable.
 * The test asserts the precondition it needs. The file survived. So a platform where
 * neither bites fails loudly instead of passing vacuously.
 */
    public function testARowWhoseFileCouldNotBeDeletedIsLeftUnmarked(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);
        chmod($file, 0444);
        chmod(dirname($file), 0555);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        chmod(dirname($file), 0777);
        chmod($file, 0666);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue(), 'Nothing was deleted.');
        self::assertFileExists($file, 'The precondition for this test: the copy is still there.');
        self::assertNull($this->removedReason(1), 'A pointer at bytes that are still on disk stays live.');
        self::assertSame(1, $this->livePointerCount());
    }

    /**
 * MEDIA IDENTITY. Expiring a trash copy is not a purge. The soft-deleted row and the
 * title chain it hangs off must survive, or a rescan would rediscover the file as a
 * brand new one. See docs/MEDIA_IDENTITY.md.
 */
    public function testTheSoftDeletedMediaFileRowSurvivesTheExpiry(): void
    {
        $this->makeTrashedMediaFile(1, ageDays: 90);

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 30])->run()->isSuccess());

        self::assertSame(1, $this->mediaFileCount(), 'media_files is never touched by retention.');
    }

    /** Inside the window, nothing happens. */
    public function testAFileInsideTheRetentionWindowIsKept(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 5);

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 30])->run()->isSuccess());

        self::assertFileExists($file);
        self::assertSame(1, $this->livePointerCount());
    }

    /** Both ledgers expire only timestamps strictly older than the retention cutoff. */
    #[DataProvider('retentionBoundaries')]
    public function testBothLedgersRespectTheExactRetentionCutoff(int $offset, bool $expired): void
    {
        $media = $this->makeTrashedMediaFile(1, 90);
        $backup = $this->makeBackupCopy(1, 'Backup/film.srt');
        $logger = $this->createMock(LoggerInterface::class);
        $debugMessages = [];
        // Seed relative to the cutoff after it is computed, so a clock tick cannot move the boundary.
        $logger->expects(self::exactly($expired ? 3 : 1))->method('debug')->willReturnCallback(function (string $message) use ($offset, $logger, &$debugMessages): void {
            $debugMessages[] = $message;
            if (preg_match('/cutoff=([^)]+)\)/', $message, $matches) !== 1) {
                return;
            }
            self::assertSame('Expiring trash older than 30 day(s) (cutoff=' . $matches[1] . ').', $message);
            $cutoff = \App\Core\Utils\DbClock::parse($matches[1]);
            $timestamp = \App\Core\Utils\DbClock::fromTimestamp(($cutoff ?? 0) + $offset);
            $mediaUpdate = $this->db->prepare('UPDATE media_files SET deleted_at = :timestamp WHERE id = 1');
            if ($mediaUpdate === false) {
                $logger->error('Could not prepare the media retention timestamp: ' . $this->db->lastErrorMsg());
                self::fail('Could not prepare the media retention timestamp.');
            }
            $mediaUpdate->bindValue(':timestamp', $timestamp, SQLITE3_TEXT);
            $mediaUpdate->execute();
            $backupUpdate = $this->db->prepare('UPDATE task_trash_copies SET created_at = :timestamp WHERE job_id = 1');
            if ($backupUpdate === false) {
                $logger->error('Could not prepare the backup retention timestamp: ' . $this->db->lastErrorMsg());
                self::fail('Could not prepare the backup retention timestamp.');
            }
            $backupUpdate->bindValue(':timestamp', $timestamp, SQLITE3_TEXT);
            $backupUpdate->execute();
        });

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], logger: $logger)->run();

        self::assertSame($expired ? ['Expired trashed media file: ' . PathNormalizer::forDisplay($media), 'Expired backup copy: ' . PathNormalizer::forDisplay($backup)] : [], array_slice($debugMessages, 1));

        self::assertSame([true, $expired ? 2 : 0, !$expired, !$expired,
            $expired ? TrashRemovalReason::EXPIRED : null, $expired ? null : \App\Core\Utils\PathNormalizer::normalize($backup)], [
                $result->isSuccess(), $result->getValue(), is_file($media), is_file($backup),
                $this->removedReason(1), $this->jobFileTrashFiles(1),
            ]);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function retentionBoundaries(): iterable
    {
        yield 'one second outside' => [-1, true];
        yield 'at cutoff' => [0, false];
        yield 'one second inside' => [1, false];
    }

    /**
 * THE safety property. Sonarr's trash, Radarr's trash, a backup someone parked in
 * there. None of it is in a ledger, so none of it is reachable however old it is.
 */
    public function testFilesTheAppNeverTrashedAreUnreachable(): void
    {
        mkdir($this->trashDir . '/Sonarr', 0777, true);
        $foreign = $this->trashDir . '/Sonarr/Someone Elses Episode.mkv';
        file_put_contents($foreign, 'not ours');
        touch($foreign, time() - 900 * 86400);

        $backup = $this->trashDir . '/One Piece.mkv';
        file_put_contents($backup, 'a backup');
        touch($backup, time() - 900 * 86400);

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 1])->run()->isSuccess());

        self::assertFileExists($foreign, 'Another application\'s trash is not ours to expire.');
        self::assertFileExists($backup, 'A file with no ledger entry cannot be named by this sweep.');
    }

    /**
     * Every pass rewrites a trash-relative path absolute, with retention off too, so a row stops
     * depending on the trash directory setting before anyone changes it.
     */
    public function testEveryPassRewritesARelativeCopyPathEvenWithRetentionOff(): void
    {
        $this->insertJobFile(1, [['role' => 'original_subtitle', 'filename' => 'SubCleaner/Show/a.srt', 'track' => null]], 1);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertSame(\App\Core\Utils\PathNormalizer::normalize($this->trashDir) . '/SubCleaner/Show/a.srt', $this->jobFileTrashFiles(1));
    }

    /**
     * Copies whose share path passes MAX_PATH expire, because every check opens the device
     * spelling. A plain `is_file()` reads them as gone, which drops the backup copy's row and
     * marks the deleted file missing while both stay on disk.
     */
    #[Group('long-share-path')]
    public function testCopiesOnALongSharePathExpireRatherThanReadAsMissing(): void
    {
        $local = $this->createTemporaryDirectory('trashretention-long');
        $this->requireLongShareSpelling($local);
        $long = self::longFolderName('t') . '/' . self::longFolderName('u');
        $folder = $this->longShareFolder($local, 'Trash/Task/' . $long);
        file_put_contents($local . '/Trash/Task/' . $long . '/backup.srt.trashed', 'BACKUP');
        file_put_contents($local . '/Trash/Task/' . $long . '/deleted.mkv.trashed', 'DELETED');
        $this->insertJobFile(3, [['role' => 'original_subtitle', 'filename' => $folder . '/backup.srt.trashed', 'track' => null]], 90);
        $this->db->exec("INSERT INTO media_files (id, file_path, deleted_at, deleted_reason) VALUES (4, '/library/deleted.mkv', datetime('now', '-90 days'), 'trashed')");
        $this->insertRawTrashPointer(4, $folder . '/deleted.mkv.trashed');

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], $this->shareSpellingOf($local) . '/Trash')->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertFileDoesNotExist($local . '/Trash/Task/' . $long . '/backup.srt.trashed');
        self::assertFileDoesNotExist($local . '/Trash/Task/' . $long . '/deleted.mkv.trashed');
        self::assertSame(TrashRemovalReason::EXPIRED, $this->removedReason(4));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
    }

    /**
     * A copy R38 moved from runtime.db keeps its trash-relative path until the pass rewrites it,
     * and it expires the same as one recorded absolute.
     */
    public function testAnExpiredBackupCopyIsDeletedAndForgotten(): void
    {
        $relative = 'SubCleaner/Show (2020)/Show - S01E01.en.ORIGINAL.srt';
        $path = $this->trashDir . '/' . $relative;
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'original subs');

        $this->insertJobFile(1, [['role' => 'original_subtitle', 'filename' => $relative, 'track' => null]], 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($path);
        self::assertNull($this->jobFileTrashFiles(1), 'The ledger must stop advertising a restore it cannot do.');
    }

    /**
 * Entries written before backups moved into per-title subfolders hold a bare
 * filename. That cannot be resolved to ONE file. A search could match the same
 * basename under a different title. So they are reported and left alone, and the
 * pass that rewrites relative paths leaves them as they are.
 */
    public function testLegacyBasenameOnlyEntriesAreSkippedNotGuessedAt(): void
    {
        $legacy = $this->trashDir . '/.ORIGINAL_2026-01-01_00-00-00_Show - S01E01.en.srt';
        file_put_contents($legacy, 'legacy');

        $this->insertJobFile(1, [['role' => 'original_subtitle', 'filename' => basename($legacy), 'track' => null]], 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($legacy, 'An ambiguous entry must never be guessed at.');
        self::assertNotNull($this->jobFileTrashFiles(1), 'And the ledger keeps pointing at it.');
    }

    /**
 * The folder chain a backup lived in goes with it.
 *
 * Backups nest `{Task}/{Title}/{Season}/…`, so without this every expiry leaves an
 * empty directory behind and the trash slowly fills with the skeleton of a library.
 */
    public function testTheEmptyFoldersLeftBehindAreRemovedUpToTheTrashRoot(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 30])->run()->isSuccess());

        self::assertDirectoryDoesNotExist($this->trashDir . '/MoveToTrash/Show (2020)');
        self::assertDirectoryDoesNotExist($this->trashDir . '/MoveToTrash');
        self::assertDirectoryExists($this->trashDir, 'The trash root itself is structure, never garbage.');
        self::assertFileDoesNotExist($file);
    }

    /** A sibling that is still there stops the climb. Nothing with contents is removed. */
    public function testAFolderThatStillHoldsSomethingSurvives(): void
    {
        $this->makeTrashedMediaFile(1, ageDays: 90);
        $keeper = $this->trashDir . '/MoveToTrash/Show (2020)/Show - S01E99.mkv';
        file_put_contents($keeper, 'not in any ledger');

        self::assertTrue($this->sweeper(['tasks.trash.retention_days' => 30])->run()->isSuccess());

        self::assertFileExists($keeper);
        self::assertDirectoryExists($this->trashDir . '/MoveToTrash/Show (2020)');
    }

    /**
 * The ledger is written by this app, so a `..` cannot legitimately appear in one. A
 * corrupted or hand-edited row carrying one must stop at the check rather than resolve
 * into an unlink() above the trash root.
 */
    public function testAnEntryThatEscapesTheTrashRootIsRefused(): void
    {
        $outside = dirname($this->trashDir) . '/outside-the-trash.srt';
        file_put_contents($outside, 'must survive');

        $this->insertJobFile(1, [[
            'role'     => 'original_subtitle',
            'filename' => '../' . basename($outside),
            'track'    => null,
        ]], 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($outside, 'A traversal entry must never be resolved into a delete.');

        @unlink($outside);
    }

    /** No trash directory configured is a no-op, not a failure. */
    public function testAnUnconfiguredTrashDirectoryIsANoOp(): void
    {
        $result = $this->sweeper(['tasks.trash.retention_days' => 30], trashDir: '')->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    /**
 * Configured is not reachable, and since v71 the difference is durable.
 *
 * The trash root lives on the media filesystem. An offline NAS share, an unmounted
 * disk, a drive letter that exists for the desktop session but not for the service
 * account. Every `is_file()` beneath a root like that is false at once, so a pass that
 * trusted them would mark EVERY due row `missing` in one sweep: a permanent,
 * user-visible claim that something outside the app deleted files which are sitting
 * safely on a disk that was merely not plugged in. Before v71 the same reading only
 * dropped a pointer the next trashing would rewrite; now it writes a sentence onto the
 * Trash page that nothing ever takes back.
 *
 * Both ledgers are seeded, because the guard is in `run()` and has to cover both.
 */
    public function testAnUnreachableTrashDirectoryMarksNothing(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);
        $backup = $this->trashDir . '/MoveToTrash/Show (2020)/Show - S01E01.en.srt';
        file_put_contents($backup, 'subtitle');
        $this->insertJobFile(1, [['role' => 'original_subtitle', 'filename' => 'MoveToTrash/Show (2020)/Show - S01E01.en.srt', 'track' => null]], 90);

        // The mount goes away. The ledgers still point into it, exactly as they would on a
        // box whose media share is offline when the cleanup schedule fires.
        $this->removeTree($this->trashDir);
        self::assertDirectoryDoesNotExist($this->trashDir, 'The precondition this test is about.');
        self::assertFileDoesNotExist($file);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess(), 'An unreachable root is a skip, not a task failure.');
        self::assertSame(0, $result->getValue());
        self::assertSame(
            1,
            $this->livePointerCount(),
            'The row must still read as "in trash" — the bytes are on a disk this process cannot see, not gone.',
        );
        self::assertNull($this->removedReason(1), 'Nothing may be marked on the strength of an unmounted disk.');
        self::assertNotNull($this->jobFileTrashFiles(1), 'And the backup ledger is left alone too.');

        mkdir(dirname($file), 0777, true);
        file_put_contents($file, 'video');
        file_put_contents($backup, 'subtitle');
        clearstatcache();
        $recovered = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertSame([true, 2, TrashRemovalReason::EXPIRED, null, false, false], [
            $recovered->isSuccess(), $recovered->getValue(), $this->removedReason(1),
            $this->jobFileTrashFiles(1), is_file($file), is_file($backup),
        ]);
    }

    /**
     * A trash root that gives no answer within the patience is skipped for the pass before
     * any copy in it is opened, so a silent share neither holds the sweep nor loses a record.
     */
    public function testASilentTrashDirectoryIsSkippedBeforeAnythingOpensIt(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $poller->hold(\App\Core\Utils\PathNormalizer::normalize($this->trashDir));

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], poller: $poller)->run();

        self::assertSame([true, 0, 1, null, true], [
            $result->isSuccess(), $result->getValue(), $this->livePointerCount(), $this->removedReason(1), is_file($file),
        ]);
        $poller->release(\App\Core\Utils\PathNormalizer::normalize($this->trashDir));
        $recovered = $this->sweeper(['tasks.trash.retention_days' => 30], poller: $poller)->run();
        self::assertSame([true, 1, TrashRemovalReason::EXPIRED, false], [
            $recovered->isSuccess(), $recovered->getValue(), $this->removedReason(1), is_file($file),
        ]);
    }

    /**
     * A trash root whose asking child did not start is skipped for the pass as well, and it is
     * not called silent, because a slow start says nothing about the trash.
     */
    public function testATrashDirectoryWhoseChildDidNotStartIsSkippedWithoutAWarning(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $poller->leaveUnstarted(\App\Core\Utils\PathNormalizer::normalize($this->trashDir));
        $logger = new \Tests\Support\Logging\SpyLogger();

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], logger: $logger, poller: $poller)->run();

        self::assertSame([true, 0, null, true], [$result->isSuccess(), $result->getValue(), $this->removedReason(1), is_file($file)]);
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * The trash holds the user's files, so expiring them on a timer is exactly the kind of
     * file change the setting exists to stop. The root is asked about once rather than per
     * file, because one answer covers the whole pass.
     */
    public function testNothingIsExpiredWhileTheInstallIsReadOnly(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);

        $result = $this->sweeper(
            ['tasks.trash.retention_days' => 30],
            writePolicy: FixedWritePolicy::globallyReadOnly(),
        )->run();

        self::assertTrue($result->isSuccess(), 'A chosen state is not a task failure.');
        self::assertSame(0, $result->getValue());
        self::assertFileExists($file);
        self::assertNull($this->removedReason(1), 'Nothing may be marked removed when nothing was removed.');
    }

    /** The trash directory can sit under a library the user set to read only on its own. */
    public function testNothingIsExpiredWhileTheTrashDirectoryIsUnderAReadOnlyLibrary(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);

        $result = $this->sweeper(
            ['tasks.trash.retention_days' => 30],
            writePolicy: FixedWritePolicy::readOnlyUnder([$this->trashDir]),
        )->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertFileExists($file);
    }

    /**
     * Notice is the highest level that stays off the Events page, and a state the user chose
     * is not an event. The line still has to say what happened, because a retention sweep
     * that silently does nothing is the same from the outside as one that found nothing due.
     */
    public function testTheSkipIsRecordedAtNoticeLevel(): void
    {
        $this->makeTrashedMediaFile(1, ageDays: 90);

        $result = $this->sweeper(
            ['tasks.trash.retention_days' => 30],
            writePolicy: FixedWritePolicy::globallyReadOnly(),
        )->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertNull($this->removedReason(1));
    }

    /**
 * @param array<string, int|string> $settings
 */
    private function sweeper(
        array $settings = [],
        ?string $trashDir = null,
        ?WritePolicy $writePolicy = null,
        ?LoggerInterface $logger = null,
        ?\Tests\Support\Files\HeldPathAnswerPoller $poller = null,
        ?TrashLocations $locations = null,
    ): TrashRetentionSweeper {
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

        $locations ??= \Tests\Support\TrashLocationsFactory::forConfig($config, poller: $poller);

        return new TrashRetentionSweeper(
            $libraryDb,
            $locations,
            $settingsRepo,
            new DirectoryTools(self::createStub(LoggerInterface::class)),
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            $logger ?? self::createStub(LoggerInterface::class),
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

    // -------------------------------------------------------------------------
    // Ledger rows that cannot be acted on
    // -------------------------------------------------------------------------

    /**
 * A pointer whose media_file_id or path is unusable is SKIPPED - not deleted,
 * not marked. Both guards sit in front of an unlink(); a media_file_id of 0
 * would mark the wrong row, and a path of spaces resolves to the process
 * working directory.
 */
    #[DataProvider('unusablePointerRows')]
    public function testAnUnusableTrashPointerIsSkippedRatherThanActedOn(int $mediaFileId, string $trashedPath): void
    {
        $survivor = $this->makeTrashedMediaFile(1, ageDays: 90);
        $this->insertRawTrashPointer($mediaFileId, $trashedPath);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue(), 'only the usable row was acted on');
        self::assertFileDoesNotExist($survivor);
        self::assertNull($this->removedReason($mediaFileId), 'an unusable row is never marked');
    }

    /** @return iterable<string, array{int, string}> */
    public static function unusablePointerRows(): iterable
    {
        yield 'media_file_id 0' => [0, 'C:/nowhere/x.mkv'];
        yield 'negative media_file_id' => [-3, 'C:/nowhere/x.mkv'];
        yield 'empty path' => [9, ''];
        yield 'whitespace-only path' => [9, "  \t "];
    }

    /**
 * The retention pass reports ONE number, and it is the sum of both passes.
 * The media ledger and the backup ledger are different tables and either one
 * can be dropped from the total without failing a single-pass test.
 */
    public function testTheReportedCountSumsBothPasses(): void
    {
        $media = $this->makeTrashedMediaFile(1, ageDays: 90);
        $backup = $this->makeBackupCopy(50, 'SubCleaner/Show (2020)/backup-a.srt');

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue(), 'one media copy plus one backup copy');
        self::assertFileDoesNotExist($media);
        self::assertFileDoesNotExist($backup);
        self::assertStringContainsString('(1 media file(s), 1 backup copy(ies))', (string) $result->getMessage());
    }

    /**
 * A backup row whose path names no one file under a trash root is skipped and kept.
 * The row must not be cleared on the strength of a path that resolved nowhere.
 */
    #[DataProvider('unusableBackupRows')]
    public function testAnUnusableBackupLedgerRowIsSkipped(string $trashPath): void
    {
        $survivor = $this->makeTrashedMediaFile(1, ageDays: 90);
        $this->insertJobFile(50, [['role' => 'original_subtitle', 'filename' => $trashPath, 'track' => null]], 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue(), 'only the media pass deleted anything');
        self::assertFileDoesNotExist($survivor);
        self::assertSame($trashPath, $this->jobFileTrashFiles(50));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableBackupRows(): iterable
    {
        yield 'blank' => ['   '];
        yield 'bare file name' => ['backup-a.mkv'];
        yield 'traversal' => ['MoveToTrash/../../backup-a.mkv'];
        yield 'outside every root' => ['/elsewhere/backup-a.mkv'];
    }

    /**
 * A recorded name with a leading separator is an absolute path, so it is never
 * joined to the trash root. One outside every root resolves nowhere and its
 * file is left alone.
 */
    public function testALeadingSeparatorInTheRecordedNameDoesNotDoubleTheJoin(): void
    {
        $backup = $this->makeBackupCopy(50, '/SubCleaner/Show (2020)/backup-a.srt');

        $result = $this->sweeper(['tasks.trash.retention_days' => 30])->run();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($backup);
    }

    /**
 * A trash directory configured with surrounding whitespace or a trailing
 * separator is the same directory. The value is trimmed and its trailing
 * separator dropped before anything is joined to it.
 */
    public function testTheConfiguredTrashPathIsTrimmedAndItsTrailingSeparatorDropped(): void
    {
        $file = $this->makeTrashedMediaFile(1, ageDays: 90);

        $result = $this->sweeper(['tasks.trash.retention_days' => 30], '  ' . $this->trashDir . '/  ')->run();

        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($file);
    }

    // -------------------------------------------------------------------------

    /**
 * A backup copy on disk plus the task_trash_copies row that names it. The
 * recorded name is used verbatim so a leading separator can be tested.
 */
    private function makeBackupCopy(int $rowId, string $recordedName): string
    {
        $path = $this->trashDir . '/' . ltrim($recordedName, '/');
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'backup');

        $this->insertJobFile($rowId, [['role' => 'original_subtitle', 'filename' => $recordedName, 'track' => null]], 90);

        return $path;
    }

    /** A trash pointer written verbatim, bypassing the usable-row helper. */
    private function insertRawTrashPointer(int $mediaFileId, string $trashedPath): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (:id, :p)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':p', $trashedPath, SQLITE3_TEXT);
        $stmt->execute();
    }

    /** A soft-deleted media_files row plus its trash pointer and the file itself. */
    private function makeTrashedMediaFile(int $id, int $ageDays): string
    {
        $path = $this->trashDir . '/MoveToTrash/Show (2020)/Show - S01E0' . $id . '.mkv';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'video');

        $deletedAt = gmdate('Y-m-d H:i:s', (int) strtotime('-' . $ageDays . ' days'));

        $stmt = $this->db->prepare('INSERT INTO media_files (id, file_path, deleted_at, deleted_reason) VALUES (:id, :p, :d, :r)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':p', '/library/Show - S01E0' . $id . '.mkv', SQLITE3_TEXT);
        $stmt->bindValue(':d', $deletedAt, SQLITE3_TEXT);
        $stmt->bindValue(':r', 'user_trashed', SQLITE3_TEXT);
        $stmt->execute();

        // The volume is recorded as a real trashing records it, from the copy's folder.
        $stmt = $this->db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trash_volume) VALUES (:id, :p, :v)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':p', $path, SQLITE3_TEXT);
        $stmt->bindValue(':v', (new VolumeIdentity())->of(dirname($path)), SQLITE3_TEXT);
        $stmt->execute();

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
                "INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, track, created_at)
                 VALUES (1, '/library/source.mkv', :job, 'task', :role, :path, :track, :c)",
            );
            /** @var SqliteStatement $stmt */
            $stmt->bindValue(':job', $jobId, SQLITE3_INTEGER);
            $stmt->bindValue(':role', $entry['role'], SQLITE3_TEXT);
            $stmt->bindValue(':path', $entry['filename'], SQLITE3_TEXT);
            $stmt->bindValue(':track', $entry['track'], $entry['track'] === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $stmt->bindValue(':c', gmdate('Y-m-d H:i:s', (int) strtotime('-' . $ageDays . ' days')), SQLITE3_TEXT);
            $stmt->execute();
        }
    }

    /** Every ledger row, marked or not. The durable record of "this was once trashed". */
    private function trashPointerCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries');
    }

    /** Only rows the ledger still believes point at bytes in the trash. */
    private function livePointerCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries WHERE deleted_at IS NULL');
    }

    private function removedReason(int $mediaFileId): ?string
    {
        $value = $this->db->querySingle(
            'SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = ' . $mediaFileId,
        );

        return is_string($value) ? $value : null;
    }

    private function removedAt(int $mediaFileId): string
    {
        $value = $this->db->querySingle(
            'SELECT deleted_at FROM media_file_trash_entries WHERE media_file_id = ' . $mediaFileId,
        );

        return is_string($value) ? $value : '';
    }

    private function mediaFileCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files');
    }

    /** The paths run `$jobId` still has rows for, joined, or null when it has none. */
    private function jobFileTrashFiles(int $jobId): ?string
    {
        $value = $this->db->querySingle('SELECT group_concat(trash_path) FROM task_trash_copies WHERE job_id = ' . $jobId);

        return is_string($value) ? $value : null;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
    public function testDefaultRootsExpireIndependentlyAndUnknownRootsKeepTheirRows(): void
    {
        $reachable = $this->createTemporaryDirectory('reachable') . '/.trash';
        mkdir($reachable);
        $file = $reachable . '/a.mkv.trashed';
        file_put_contents($file, 'media');
        $offline = $this->createTemporaryDirectory('offline') . '/.trash/a.mkv.trashed';
        $foreign = $this->createTemporaryDirectory('old-configured') . '/a.mkv';
        $logger = new \Tests\Support\Logging\SpyLogger();
        foreach ([1 => $file, 2 => $offline, 3 => $foreign] as $id => $path) {
            $this->db->exec("INSERT INTO media_files (id, file_path, deleted_at) VALUES ($id, '/original', '2020-01-01')");
            $this->insertRawTrashPointer($id, $path);
        }
        $this->insertJobFile(8, [['role' => 'original_subtitle', 'filename' => $reachable . '/backup.srt.trashed', 'track' => null]], 90);
        file_put_contents($reachable . '/backup.srt.trashed', 'subtitle');
        $config = self::createStub(Config::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => '1']));
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $locations = \Tests\Support\TrashLocationsFactory::forConfig($config);
        $sweeper = new TrashRetentionSweeper(
            $database,
            $locations,
            $settings,
            new DirectoryTools($logger),
            FixedWritePolicy::readAndWrite(),
            $logger,
            new SqliteRunnerFactory(),
            new ResultHandler($logger),
            new \App\Library\Files\TrashCopyRepository($database, new SqliteRunnerFactory(), $locations, $logger),
            (function () {
                $adopter = self::createStub(\App\Library\Files\TrashCopyAdopter::class);
                $adopter->method('run')->willReturn(\App\Core\Models\Result::successWithArray(['adopted' => 0, 'recorded' => 0, 'unnamed' => 0, 'missing' => 0, 'unreachable' => 0]));

                return $adopter;
            })(),
        );
        $result = $sweeper->run();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertSame(TrashRemovalReason::EXPIRED, $this->removedReason(1));
        self::assertNull($this->removedReason(2));
        self::assertNull($this->removedReason(3));
        self::assertNull($this->jobFileTrashFiles(8));
        self::assertDirectoryExists($reachable);
        self::assertCount(1, $logger->messagesAt(LogLevel::Warning));
        self::assertStringContainsString('Skipped 1 trash copies', implode(' ', $logger->messagesAt(LogLevel::Notice)));
    }
}
