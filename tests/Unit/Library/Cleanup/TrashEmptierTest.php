<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashEmptier;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Cleanup\TrashSurveyAnswer;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashLedgerCopies;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashRemovalReason;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Web\Services\TrashEmptyService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\HeldPathAnswerPoller;
use Tests\Support\Files\InProcessTrashSurvey;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * Delete only deletes recorded copies beneath their root. The worker's {@see TrashEmptier} deletes,
 * and the web's {@see TrashEmptyService} counts and forgets through a survey, so each test asks
 * both through one pair.
 */
final class TrashEmptierTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    public function testDeletesTheMatchingCopyAndMarksItsHistory(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $copy = $root . '/tracked.mkv';
        file_put_contents($copy, 'tracked');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->expects(self::once())->method('activeCopies')
            ->with('Show', TrashLedgerSource::User, '')
            ->willReturn(Result::successWithArray([['kind' => 'file', 'row_id' => 7, 'trash_path' => $copy]]));
        $repo->expects(self::once())->method('markCopyRemoved')
            ->with(7, TrashRemovalReason::EMPTIED)
            ->willReturn(Result::success());

        $result = $this->service($root, $repo)->empty('Show', TrashLedgerSource::User);

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileDoesNotExist($copy);
    }

    public function testTaskFilterLimitsTheCopiesConsideredForDeletion(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->expects(self::once())->method('activeCopies')
            ->with('', TrashLedgerSource::All, TaskKeys::of(ConvertToMp4::class))
            ->willReturn(Result::successWithArray([]));
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('delete');

        $result = $this->service($root, $repo, $copies)->empty('', TrashLedgerSource::All, TaskKeys::of(ConvertToMp4::class));

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
    }

    public function testARecordedPathOutsideTheRootIsRefused(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $outside = $this->createTemporaryFile('outside-trash', 'keep.mkv');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 7, 'trash_path' => $outside],
        ]));
        $repo->expects(self::never())->method('markCopyRemoved');

        $result = $this->service($root, $repo)->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 0, 'missing' => 0, 'outside' => 1, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileExists($outside);
    }

    public function testEmptyAlsoDeletesRecordedTaskBackups(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        mkdir($root . '/Task');
        $backup = $root . '/Task/original.mkv';
        $untracked = $root . '/keep.mkv';
        file_put_contents($backup, 'backup');
        file_put_contents($untracked, 'untracked');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray(self::backupRows([9 => 'Task/original.mkv'])));
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::once())->method('delete')->with([9])->willReturn(Result::successWithInt(1));
        $repo->expects(self::never())->method('markCopyRemoved');
        $service = $this->service($root, $repo, $copies);

        self::assertSame(1, $service->count('', TrashLedgerSource::All)->getValue()['count']);
        $result = $service->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileDoesNotExist($backup);
        self::assertFileExists($untracked);
    }

    public function testAnAmbiguousBackupBasenameNeverSelectsAFile(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $untracked = $root . '/keep.mkv';
        file_put_contents($untracked, 'keep');
        $repo = self::createStub(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray(self::backupRows([9 => 'keep.mkv'])));
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('delete');

        $result = $this->service($root, $repo, $copies)->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 1, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileExists($untracked);
    }

    public function testMissingCopiesAreReportedOnceEvenAfterTheTrashRootChanges(): void
    {
        $oldRoot = $this->createTemporaryDirectory('old-trash');
        $root = $oldRoot . '/Tabularr';
        mkdir($root);
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT, file_size INTEGER DEFAULT 0, file_extension TEXT, deleted_at TEXT, deleted_reason TEXT)');
        $db->exec(\App\Core\Database\Schema\CurrentSchema::mediaFileTrashEntriesDdl());
        $db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $db->exec("INSERT INTO media_files (id, filename, file_path, file_size) VALUES (1, 'old.mkv', '/library/old.mkv', 0), (2, 'new.mkv', '/library/new.mkv', 0)");
        $insert = $db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trash_volume) VALUES (:id, :path, :volume)');
        self::assertNotFalse($insert);
        foreach ([1 => $oldRoot . '/old.mkv', 2 => $root . '/new.mkv'] as $id => $path) {
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':path', $path, SQLITE3_TEXT);
            $insert->bindValue(':volume', self::volumeOf($oldRoot), SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
        }
        $insert->close();
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $repo = new TrashLedgerCopies($database, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $service = $this->service($root, $repo);

        self::assertSame(1, $service->count('', TrashLedgerSource::All)->getValue()['count']);
        $first = $service->empty('', TrashLedgerSource::All);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(['deleted' => 0, 'missing' => 1, 'outside' => 1, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $first->getValue());
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM media_file_trash_entries WHERE deleted_at IS NOT NULL AND deleted_reason = 'missing'"));
        self::assertSame(0, $service->count('', TrashLedgerSource::All)->getValue()['count']);
        $second = $service->empty('', TrashLedgerSource::All);
        self::assertTrue($second->isSuccess());
        self::assertSame(['deleted' => 0, 'missing' => 0, 'outside' => 1, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $second->getValue());
        $db->close();
    }

    public function testADirectoryAtARecordedFilePathIsAFailureRatherThanAMissingCopy(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        mkdir($root . '/directory.mkv');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 7, 'trash_path' => $root . '/directory.mkv'],
        ]));
        $repo->expects(self::never())->method('markCopyRemoved');

        $result = $this->service($root, $repo)->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 1, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertDirectoryExists($root . '/directory.mkv');
    }

    /** Emptying retires the active trash copy while preserving live and unrecorded files. */
    public function testEmptyPreservesLiveFilesAndRemovedLedgerEntries(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $library = $this->createTemporaryDirectory('live-library');
        $trash = $root . '/deleted.mkv';
        $live = $library . '/live.mkv';
        $removed = $root . '/restored.mkv';
        $unrecorded = $root . '/unrecorded.mkv';
        foreach ([$trash => 'TRASH', $live => 'LIVE', $removed => 'RESTORED', $unrecorded => 'UNRECORDED'] as $path => $bytes) {
            file_put_contents($path, $bytes);
        }
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT, file_size INTEGER DEFAULT 0, file_extension TEXT, deleted_at TEXT, deleted_reason TEXT)');
        $db->exec(\App\Core\Database\Schema\CurrentSchema::mediaFileTrashEntriesDdl());
        $db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $file = $db->prepare('INSERT INTO media_files (id, filename, file_path, deleted_at) VALUES (:id, :name, :path, :deleted)');
        $ledger = $db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path, deleted_at, deleted_reason) VALUES (:id, :path, :deleted, :reason)');
        if ($file === false || $ledger === false) {
            self::fail('Could not prepare the trash ledger fixture.');
        }
        foreach ([1 => $trash, 2 => $live, 3 => $removed] as $id => $path) {
            $file->bindValue(':id', $id, SQLITE3_INTEGER);
            $file->bindValue(':name', basename($path), SQLITE3_TEXT);
            $file->bindValue(':path', $path, SQLITE3_TEXT);
            $file->bindValue(':deleted', $id === 1 ? '2026-10-06 10:00:00' : null, $id === 1 ? SQLITE3_TEXT : SQLITE3_NULL);
            $file->execute();
            $ledger->bindValue(':id', $id, SQLITE3_INTEGER);
            $ledger->bindValue(':path', $path, SQLITE3_TEXT);
            $ledger->bindValue(':deleted', $id === 3 ? '2026-10-06 11:00:00' : null, $id === 3 ? SQLITE3_TEXT : SQLITE3_NULL);
            $ledger->bindValue(':reason', $id === 3 ? TrashRemovalReason::RESTORED : null, $id === 3 ? SQLITE3_TEXT : SQLITE3_NULL);
            $ledger->execute();
        }
        $file->close();
        $ledger->close();
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $repo = new TrashLedgerCopies($database, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));

        $result = $this->service($root, $repo)->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['deleted' => 1, 'missing' => 0, 'outside' => 1, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []],
            false, 'LIVE', 'RESTORED', 'UNRECORDED', TrashRemovalReason::EMPTIED, TrashRemovalReason::RESTORED, 2,
        ], [
            $result->getValue(), is_file($trash),
            file_get_contents($live), file_get_contents($removed), file_get_contents($unrecorded),
            $db->querySingle('SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = 1'),
            $db->querySingle('SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = 3'),
            $db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'),
        ]);
        $db->close();
    }

    public function testUnavailableTrashRootSkipsItsRowsWithoutMarking(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash') . '/missing';
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([['kind' => 'file', 'row_id' => 7, 'trash_path' => $root . '/a.mkv']]));
        $repo->expects(self::never())->method('markCopyRemoved');
        $service = $this->service($root, $repo);
        self::assertSame(0, $service->count('', TrashLedgerSource::All)->getValue()['count']);
        self::assertSame(
            ['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 1, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => [PathNormalizer::normalize($root)]],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
    }

    /**
     * A `.trash` that is unreachable and that no library, work folder or setting names any
     * more is gone, as after its library was deleted and its folder removed. Its file entry
     * is marked missing, its backup row goes, and count offers them at no size, so Delete
     * clears what nothing could ever reach instead of leaving it for good.
     */
    public function testAGoneRootThatNothingNamesClearsItsRecords(): void
    {
        $base = $this->createTemporaryDirectory('gone-trash');
        mkdir($base . '/Other Library');
        $gone = $base . '/Deleted Library/.trash';
        $repo = $this->createMock(TrashLedgerCopies::class);
        $volume = self::volumeOf($base);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $gone . '/ConvertToMp4/Film.mkv.trashed', 'file_size' => 900, 'trash_volume' => $volume],
            ...self::backupRows([6 => $gone . '/Task/Film.srt.trashed'], $volume),
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(4, TrashRemovalReason::MISSING)->willReturn(Result::success());
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::once())->method('delete')->with([6])->willReturn(Result::successWithInt(1));
        $service = $this->service('', $repo, $copies, $base . '/Other Library');

        self::assertSame(['count' => 2, 'bytes' => 0], $service->count('', TrashLedgerSource::All)->getValue());
        self::assertSame(
            ['deleted' => 0, 'missing' => 2, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
    }

    /**
     * A copy trashed before volumes were recorded, and missing from a root that answers, is
     * never concluded gone: another disk may answer at its path. Delete keeps its record and
     * says why, the offline question counts it, and Forget clears it.
     */
    public function testAMissingCopyWithNoRecordedVolumeStaysUntilForgotten(): void
    {
        $root = $this->createTemporaryDirectory('unrecorded-trash');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $root . '/Task/Film.mkv.trashed', 'file_size' => 900],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(4, TrashRemovalReason::FORGOTTEN)->willReturn(Result::success());
        $service = $this->service($root, $repo);

        self::assertSame(['count' => 0, 'bytes' => 0], $service->count('', TrashLedgerSource::All)->getValue());
        self::assertSame(
            ['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 1, 'offline_folders' => []],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
        self::assertSame(['offline' => 0, 'offline_folders' => [], 'unrecorded' => 1, 'silent' => 0], $service->offline('', TrashLedgerSource::All)->getValue());
        self::assertSame(['forgotten' => 1, 'reachable' => 0, 'silent' => 0], $service->forget('', TrashLedgerSource::All)->getValue());
    }

    /**
     * Another disk took the trash root's place, or the volume's name changed, and the root
     * answers from a volume other than the recorded one. A copy missing there may be on the
     * volume that went away, so it is never read as missing and stays offline. A copy found at
     * its path is there, so Delete deletes it.
     */
    public function testARootThatAnswersFromAnotherVolumeKeepsOnlyTheCopiesItDoesNotHold(): void
    {
        $root = $this->createTemporaryDirectory('other-volume-trash');
        mkdir($root . '/Task');
        file_put_contents($root . '/Task/Film.mkv.trashed', 'x');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $root . '/Task/Film.mkv.trashed', 'file_size' => 900, 'trash_volume' => 'cifs://nas/media'],
            ['kind' => 'file', 'row_id' => 5, 'trash_path' => $root . '/Task/Gone.mkv.trashed', 'file_size' => 900, 'trash_volume' => 'cifs://nas/media'],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(4, TrashRemovalReason::EMPTIED)->willReturn(Result::success());
        $service = $this->service($root, $repo);

        self::assertSame(['count' => 1, 'bytes' => 900], $service->count('', TrashLedgerSource::All)->getValue());
        self::assertSame(
            ['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 1, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => [PathNormalizer::normalize($root)]],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
        self::assertFileDoesNotExist($root . '/Task/Film.mkv.trashed');
    }

    /**
     * Forget never clears a copy that is still at its path. Under a root that answers from
     * another volume, the copy found there is left for Delete and the one missing is forgotten.
     */
    public function testForgetLeavesACopyFoundUnderARootOnAnotherVolume(): void
    {
        $root = $this->createTemporaryDirectory('other-volume-forget');
        mkdir($root . '/Task');
        file_put_contents($root . '/Task/Film.mkv.trashed', 'x');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $root . '/Task/Film.mkv.trashed', 'file_size' => 900, 'trash_volume' => 'serial:00000001'],
            ['kind' => 'file', 'row_id' => 5, 'trash_path' => $root . '/Task/Gone.mkv.trashed', 'file_size' => 900, 'trash_volume' => 'serial:00000001'],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(5, TrashRemovalReason::FORGOTTEN)->willReturn(Result::success());
        $service = $this->service($root, $repo);

        self::assertSame(
            ['offline' => 1, 'offline_folders' => [PathNormalizer::normalize($root)], 'unrecorded' => 0, 'silent' => 0],
            $service->offline('', TrashLedgerSource::All)->getValue(),
        );
        self::assertSame(['forgotten' => 1, 'reachable' => 1, 'silent' => 0], $service->forget('', TrashLedgerSource::All)->getValue());
        self::assertFileExists($root . '/Task/Film.mkv.trashed');
    }

    /**
     * Forget leaves a copy whose root gave no answer in time. A share slow to wake, or one whose
     * server is silent for now, answers again with the copy on it, and its record must be there.
     */
    public function testForgetLeavesACopyWhoseRootGaveNoAnswer(): void
    {
        $root = $this->createTemporaryDirectory('silent-forget');
        file_put_contents($root . '/one.mkv.trashed', 'x');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $root . '/one.mkv.trashed', 'file_size' => 1, 'trash_volume' => 'cifs://nas/media'],
            ...self::backupRows([6 => $root . '/Task/one.srt.trashed']),
        ]));
        $repo->expects(self::never())->method('markCopyRemoved');
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('delete');
        $poller = new HeldPathAnswerPoller();
        $poller->hold(PathNormalizer::normalize($root));
        $service = $this->service($root, $repo, $copies, poller: $poller);

        self::assertSame(['offline' => 0, 'offline_folders' => [], 'unrecorded' => 0, 'silent' => 2], $service->offline('', TrashLedgerSource::All)->getValue());
        self::assertSame(['forgotten' => 0, 'reachable' => 0, 'silent' => 2], $service->forget('', TrashLedgerSource::All)->getValue());
    }

    /**
     * A `.trash` nothing names, on storage that does not answer, is offline rather than gone.
     * An unmounted share leaves an empty mount point, and the `.trash` beside a file no
     * library owns is never named, so neither may lose its records while the share is away.
     */
    public function testAnUnnamedRootOnStorageThatDoesNotAnswerKeepsItsRecords(): void
    {
        $mountPoint = $this->createTemporaryDirectory('unmounted-share');
        $root = $mountPoint . '/Loose Folder/.trash';
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $root . '/Task/Film.mkv.trashed', 'file_size' => 900],
            ...self::backupRows([6 => $root . '/Task/Film.srt.trashed']),
        ]));
        $repo->expects(self::never())->method('markCopyRemoved');
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('delete');
        $service = $this->service('', $repo, $copies, $this->createTemporaryDirectory('other-library'));

        self::assertSame(['count' => 0, 'bytes' => 0], $service->count('', TrashLedgerSource::All)->getValue());
        self::assertSame(
            ['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 2, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => [PathNormalizer::normalize($root)]],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
    }

    /**
     * A root whose child stops answering during the pass took its copies with it. The copies the
     * child had not reached are counted offline and keep their records.
     */
    public function testARootThatDropsDuringThePassKeepsTheRestOfItsRecords(): void
    {
        $root = $this->createTemporaryDirectory('dropping-trash');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $root . '/Task/one.mkv.trashed', 'file_size' => 1, 'trash_volume' => 'serial:1'],
            ['kind' => 'file', 'row_id' => 2, 'trash_path' => $root . '/Task/two.mkv.trashed', 'file_size' => 1, 'trash_volume' => 'serial:1'],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(1, TrashRemovalReason::EMPTIED)->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($root);
        $logger = self::createStub(LoggerInterface::class);
        $locations = \Tests\Support\TrashLocationsFactory::forConfig($config);
        $survey = new class ($locations, $logger) extends \App\Library\Cleanup\TrashSurvey {
            public function __construct(\App\Library\Cleanup\TrashLocations $locations, LoggerInterface $logger)
            {
                parent::__construct($locations, $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything(), ['php']);
            }

            #[\Override]
            public function delete(array $questions): array
            {
                return array_map(static fn(): TrashSurveyAnswer => new TrashSurveyAnswer(TrashRootJudgment::PRESENT, outcomes: ['file:1' => TrashSurveyAnswer::DELETED]), $questions);
            }
        };
        $emptier = new TrashEmptier($repo, self::createStub(TrashCopyRepository::class), $locations, FixedWritePolicy::readAndWrite(), $survey, new ResultHandler($logger), $logger);

        $result = $emptier->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 1, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => [PathNormalizer::normalize($root)]],
            $result->getValue(),
        );
    }

    /**
     * A root that gives no answer within the patience is offline before any copy in it is
     * opened, so a share whose server went silent costs one bounded wait and no record.
     */
    public function testASilentRootIsOfflineBeforeAnyCopyInItIsOpened(): void
    {
        $root = $this->createTemporaryDirectory('silent-trash');
        file_put_contents($root . '/one.mkv.trashed', 'x');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $root . '/one.mkv.trashed', 'file_size' => 1],
            ...self::backupRows([6 => $root . '/Task/one.srt.trashed']),
        ]));
        $repo->expects(self::never())->method('markCopyRemoved');
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('delete');
        $poller = new HeldPathAnswerPoller();
        $poller->hold(PathNormalizer::normalize($root));
        $service = $this->service($root, $repo, $copies, poller: $poller);

        self::assertSame(['count' => 0, 'bytes' => 0], $service->count('', TrashLedgerSource::All)->getValue());
        self::assertSame(
            ['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 2, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => [PathNormalizer::normalize($root)]],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
        self::assertFileExists($root . '/one.mkv.trashed');
        self::assertSame([PathNormalizer::normalize($root) => 1], $poller->opened);
    }

    /**
     * Forget clears the records of copies whose root is not reachable and touches no disk. A
     * copy whose root answers is counted and left for Delete.
     */
    public function testForgetClearsOnlyTheCopiesWhoseRootIsNotReachable(): void
    {
        $reachable = $this->createTemporaryDirectory('reachable-library');
        mkdir($reachable . '/.trash');
        file_put_contents($reachable . '/.trash/kept.mkv.trashed', 'x');
        $mountPoint = $this->createTemporaryDirectory('drive-gone');
        $offline = $mountPoint . '/Films/.trash';
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->expects(self::once())->method('activeCopies')->with('', TrashLedgerSource::All, '', ['file:3', 'file:4', 'copy:6'])->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 3, 'trash_path' => $reachable . '/.trash/kept.mkv.trashed', 'file_size' => 1],
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $offline . '/Film.mkv.trashed', 'file_size' => 900],
            ...self::backupRows([6 => $offline . '/Task/Film.srt.trashed']),
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(4, TrashRemovalReason::FORGOTTEN)->willReturn(Result::success());
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::once())->method('delete')->with([6])->willReturn(Result::successWithInt(1));

        $result = $this->service('', $repo, $copies, $reachable)->forget('', TrashLedgerSource::All, '', ['file:3', 'file:4', 'copy:6']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['forgotten' => 2, 'reachable' => 1, 'silent' => 0], $result->getValue());
        self::assertFileExists($reachable . '/.trash/kept.mkv.trashed');
    }

    /** Invalid ledger ids and empty paths never select a file for deletion. */
    public function testInvalidLedgerCopiesAreRefused(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $copy = $root . '/keep.mkv';
        file_put_contents($copy, 'KEEP');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 0, 'trash_path' => $copy],
            ['kind' => 'file', 'row_id' => 7, 'trash_path' => ''],
        ]));
        $repo->expects(self::never())->method('markCopyRemoved');

        $result = $this->service($root, $repo)->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame([['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 2, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], 'KEEP'], [
            $result->getValue(), file_get_contents($copy),
        ]);
    }

    /** Ledger read errors retain their detail at the service boundary. */
    public function testLedgerReadFailureIsReportedByCountAndEmpty(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash');
        $repo = self::createStub(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::databaseFailure('ledger unavailable'));
        $service = $this->service($root, $repo);

        foreach ([$service->count('', TrashLedgerSource::All), $service->empty('', TrashLedgerSource::All)] as $result) {
            self::assertSame([ResultSubtype::DatabaseFailure, 'ledger unavailable'], [
                $result->getSubtype(), $result->getMessage(),
            ]);
        }
    }

    /**
     * A copy whose share path passes MAX_PATH is deleted with its row, and a deleted file's
     * entry is marked emptied, because every check opens the device spelling. A plain
     * `realpath()` reads such a copy as missing and drops its record with the file still there.
     */
    #[Group('long-share-path')]
    public function testACopyOnALongSharePathIsDeletedRatherThanForgotten(): void
    {
        $local = $this->createTemporaryDirectory('empty-trash-long');
        $this->requireLongShareSpelling($local);
        $long = self::longFolderName('t') . '/' . self::longFolderName('u');
        $folder = $this->longShareFolder($local, 'Trash/Task/' . $long);
        file_put_contents($local . '/Trash/Task/' . $long . '/backup.srt.trashed', 'BACKUP');
        file_put_contents($local . '/Trash/Task/' . $long . '/deleted.mkv.trashed', 'DELETED');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'copy', 'row_id' => 9, 'trash_path' => $folder . '/backup.srt.trashed', 'file_size' => 6],
            ['kind' => 'file', 'row_id' => 7, 'trash_path' => $folder . '/deleted.mkv.trashed'],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(7, TrashRemovalReason::EMPTIED)->willReturn(Result::success());
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::once())->method('delete')->with([9])->willReturn(Result::successWithInt(1));

        $result = $this->service($this->shareSpellingOf($local) . '/Trash', $repo, $copies)->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 2, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileDoesNotExist($local . '/Trash/Task/' . $long . '/backup.srt.trashed');
        self::assertFileDoesNotExist($local . '/Trash/Task/' . $long . '/deleted.mkv.trashed');
    }

    /**
     * The emptier and the web service over one set of locations. `$library` names the one
     * library folder configured, so a `.trash` inside it is claimed. `$poller` can hold a root
     * silent, for both.
     */
    private function service(
        string $root,
        TrashLedgerCopies $repo,
        ?TrashCopyRepository $copies = null,
        ?string $library = null,
        ?HeldPathAnswerPoller $poller = null,
    ): TrashPair {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($root);
        $logger = self::createStub(LoggerInterface::class);
        $libraries = $library === null ? null : FixedLibraryRegistry::withPaths([new LibraryPath($library, 'movies', 1, null, false)]);
        $locations = \Tests\Support\TrashLocationsFactory::forConfig($config, $libraries, poller: $poller);
        $copies ??= self::createStub(TrashCopyRepository::class);

        return new TrashPair(
            new TrashEmptier($repo, $copies, $locations, FixedWritePolicy::readAndWrite(), new InProcessTrashSurvey($locations, $logger), new ResultHandler($logger), $logger),
            new TrashEmptyService($repo, $copies, $locations, new InProcessTrashSurvey($locations, $logger), new ResultHandler($logger), FixedWritePolicy::readAndWrite()),
        );
    }

    public function testRealSqlCountsRecordedBytesAndDeduplicatesBackupPaths(): void
    {
        [$db, $service, $root] = $this->selectionFixture();
        self::assertSame(['count' => 4, 'bytes' => 80], $service->count('', TrashLedgerSource::All)->getValue());
        self::assertSame(['count' => 2, 'bytes' => 30], $service->count('', TrashLedgerSource::User)->getValue());
        self::assertSame(['count' => 1, 'bytes' => 10], $service->count('', TrashLedgerSource::User, selectedKeys: ['file:1', 'file:3', 'file:4', 'file:999'])->getValue());
        self::assertSame(['count' => 0, 'bytes' => 0], $service->count('', TrashLedgerSource::All, selectedKeys: [])->getValue());
        self::assertFileExists($root . '/Task/backup.mkv');
        $db->close();
    }

    public function testRealSqlSelectedKeysNameRowsOfBothLedgers(): void
    {
        [$db, $service, $root] = $this->selectionFixture();
        $backupId = $db->querySingle("SELECT id FROM task_trash_copies WHERE trash_path = 'Task/backup.mkv'");
        self::assertIsInt($backupId);

        // file:1 and copy:1 are different rows, because the two id spaces overlap.
        self::assertSame(['count' => 2, 'bytes' => 30], $service->count('', TrashLedgerSource::All, selectedKeys: ['file:1', 'copy:' . $backupId])->getValue());
        $result = $service->empty('', TrashLedgerSource::All, selectedKeys: ['file:2', 'copy:' . $backupId]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 2, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileDoesNotExist($root . '/two.mkv');
        self::assertFileDoesNotExist($root . '/Task/backup.mkv');
        self::assertFileExists($root . '/one.mkv');
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM task_trash_copies WHERE id = ' . $backupId), 'The copy leaves with its row.');
        self::assertSame('emptied', $db->querySingle('SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = 2'), 'The entry stays as the record.');
        $db->close();
    }

    public function testRealSqlSelectedDeletePreservesUnselectedRemovedAndFilteredCopies(): void
    {
        [$db, $service, $root] = $this->selectionFixture();
        $result = $service->empty('', TrashLedgerSource::User, selectedKeys: ['file:2', 'file:3', 'file:4', 'file:999']);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileDoesNotExist($root . '/two.mkv');
        foreach (['one.mkv', 'three.mkv', 'four.mkv', 'Task/backup.mkv'] as $name) {
            self::assertFileExists($root . '/' . $name);
        }
        self::assertSame(3, $db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries WHERE deleted_at IS NULL'));
        self::assertSame('expired', $db->querySingle('SELECT deleted_reason FROM media_file_trash_entries WHERE media_file_id = 4'));
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM task_trash_copies'), 'A selection of files leaves the backup copies.');
        $db->close();
    }

    /** @return array{SqliteConnection, TrashPair, string} A real ledger with a shared path and a task backup. */
    private function selectionFixture(): array
    {
        $root = $this->createTemporaryDirectory('selected-trash');
        mkdir($root . '/Task');
        foreach (['one.mkv', 'two.mkv', 'three.mkv', 'four.mkv', 'Task/backup.mkv'] as $name) {
            file_put_contents($root . '/' . $name, '1234567');
        }
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT, file_size INTEGER, deleted_reason TEXT, file_extension TEXT, deleted_at TEXT)');
        $db->exec(\App\Core\Database\Schema\CurrentSchema::mediaFileTrashEntriesDdl());
        $db->exec("INSERT INTO media_files (id, filename, file_path, file_size, deleted_reason) VALUES (1, 'one.mkv', '/library/one.mkv', 10, 'trashed'), (2, 'two.mkv', '/library/two.mkv', 20, 'trashed'), (3, 'three.mkv', '/library/three.mkv', 30, 'processed'), (4, 'four.mkv', '/library/four.mkv', 40, 'trashed'), (5, 'one.mkv', '/library/duplicate.mkv', 10, 'trashed')");
        $stmt = $db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path, deleted_at, deleted_reason) VALUES (:id, :path, :removed, :reason)');
        self::assertNotFalse($stmt);
        foreach ([1 => 'one.mkv', 2 => 'two.mkv', 3 => 'three.mkv', 4 => 'four.mkv', 5 => 'one.mkv'] as $id => $name) {
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->bindValue(':path', $root . '/' . $name, SQLITE3_TEXT);
            $stmt->bindValue(':removed', $id === 4 ? '2026-10-24 00:00:00' : null, $id === 4 ? SQLITE3_TEXT : SQLITE3_NULL);
            $stmt->bindValue(':reason', $id === 4 ? 'expired' : null, $id === 4 ? SQLITE3_TEXT : SQLITE3_NULL);
            self::assertNotFalse($stmt->execute());
        }
        $stmt->close();
        // A run kept one backup of its own and recorded a second path the media ledger also holds.
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
        $db->exec(\App\Core\Database\Schema\CurrentSchema::stagedOutputRejectionsDdl());
        $db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $backup = $db->prepare("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, file_size, created_at)
            VALUES (6, '/library/six.mkv', 1, 'task', 'original', :path, :size, '2026-10-24 00:00:00')");
        self::assertNotFalse($backup);
        foreach (['Task/backup.mkv' => 20, str_replace('\\', '/', $root) . '/one.mkv' => 10] as $path => $size) {
            $backup->bindValue(':path', $path, SQLITE3_TEXT);
            $backup->bindValue(':size', $size, SQLITE3_INTEGER);
            self::assertNotFalse($backup->execute());
        }
        $backup->close();
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $repository = new TrashLedgerCopies($database, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($root);
        $copies = new TrashCopyRepository($database, new SqliteRunnerFactory(), \Tests\Support\TrashLocationsFactory::forConfig($config), self::createStub(LoggerInterface::class));

        return [$db, $this->service($root, $repository, $copies), $root];
    }

    public function testADirectoryCopyDoesNotPreventALaterRegularCopyFromBeingDeleted(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash-batch');
        mkdir($root . '/directory');
        $copy = $root . '/regular.mkv';
        file_put_contents($copy, 'delete');
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $root . '/directory'],
            ['kind' => 'file', 'row_id' => 2, 'trash_path' => $copy],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(2, TrashRemovalReason::EMPTIED)->willReturn(Result::success());

        $result = $this->service($root, $repo)->empty('', TrashLedgerSource::All);
        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 1, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertDirectoryExists($root . '/directory');
        self::assertFileDoesNotExist($copy);
    }

    public function testMediaAndMultipleBackupRowsAccumulateCountsWithoutLosingInvalidRows(): void
    {
        $root = $this->createTemporaryDirectory('empty-trash-batch');
        mkdir($root . '/Task');
        foreach (['media.mkv', 'Task/backup-a.mkv', 'Task/backup-b.mkv'] as $name) {
            file_put_contents($root . '/' . $name, 'delete');
        }
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $root . '/media.mkv'],
            ['kind' => 'file', 'row_id' => 0, 'trash_path' => $root . '/invalid.mkv'],
            ...self::backupRows([2 => '   ', 3 => 'bare.mkv', 4 => 'Task/backup-a.mkv', 5 => 'Task/backup-b.mkv']),
        ]));
        $copies = $this->createMock(TrashCopyRepository::class);
        $repo->expects(self::once())->method('markCopyRemoved')->with(1, TrashRemovalReason::EMPTIED)->willReturn(Result::success());
        $copies->expects(self::once())->method('delete')->with([4, 5])->willReturn(Result::successWithInt(2));

        $result = $this->service($root, $repo, $copies)->empty('', TrashLedgerSource::All);
        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 3, 'missing' => 0, 'outside' => 0, 'failed' => 3, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertFileDoesNotExist($root . '/Task/backup-b.mkv');
    }

    public function testDefaultRootsSkipOfflineCopiesAndKeepTheirTrashDirectories(): void
    {
        $library = $this->createTemporaryDirectory('default-trash');
        $root = $library . '/.trash';
        mkdir($root . '/task', 0777, true);
        $copy = $root . '/task/a.mkv.trashed';
        file_put_contents($copy, 'media');
        $offline = $library . '/offline/.trash/a.mkv.trashed';
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $copy], ['kind' => 'file', 'row_id' => 2, 'trash_path' => $offline],
        ]));
        $repo->expects(self::once())->method('markCopyRemoved')->with(1, TrashRemovalReason::EMPTIED)->willReturn(Result::success());
        $service = $this->service('', $repo, null, $library . '/offline');
        self::assertSame(1, $service->count('', TrashLedgerSource::All)->getValue()['count']);
        self::assertSame(
            ['deleted' => 1, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 1, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => [PathNormalizer::normalize($library . '/offline/.trash')]],
            $service->empty('', TrashLedgerSource::All)->getValue(),
        );
        self::assertDirectoryExists($root);
        self::assertDirectoryDoesNotExist($root . '/task');
    }

    public function testSymbolicLinkCopiesAreRefused(): void
    {
        $root = $this->createTemporaryDirectory('link-trash');
        $outside = $this->createTemporaryFile('outside-link', 'a.mkv');
        $link = $root . '/a.mkv';
        self::assertTrue(symlink($outside, $link));
        $repo = $this->createMock(TrashLedgerCopies::class);
        $repo->method('activeCopies')->willReturn(Result::successWithArray([['kind' => 'file', 'row_id' => 1, 'trash_path' => $link]]));
        $repo->expects(self::never())->method('markCopyRemoved');
        self::assertSame(1, $this->service($root, $repo)->empty('', TrashLedgerSource::All)->getValue()['failed']);
        self::assertFileExists($outside);
        unlink($link);
    }
    /**
     * The ledger rows of one backup copy per entry of `$paths`, keyed by row id.
     *
     * @param array<int, string> $paths
     * @return list<array<string, mixed>>
     */
    private static function backupRows(array $paths, ?string $volume = null): array
    {
        $rows = [];
        foreach ($paths as $id => $path) {
            $rows[] = ['kind' => 'copy', 'row_id' => $id, 'media_file_id' => 7, 'trash_path' => $path, 'file_size' => null, 'trash_volume' => $volume];
        }

        return $rows;
    }

    /** The volume `$folder` is on, or a skip where this filesystem names none. */
    private static function volumeOf(string $folder): string
    {
        $volume = (new VolumeIdentity())->of($folder);
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }

        return $volume;
    }
}

/** The two halves of Delete over one set of locations, under the one name the tests call. */
final readonly class TrashPair
{
    public function __construct(
        private TrashEmptier $emptier,
        private TrashEmptyService $service,
    ) {}

    /**
     * @param list<string>|null $selectedKeys
     * @return \App\Core\Models\Result<array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, offline_folders: list<string>}>
     */
    public function empty(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): \App\Core\Models\Result
    {
        return $this->emptier->empty($search, $source, $taskKey, $selectedKeys);
    }

    /**
     * @param list<string>|null $selectedKeys
     * @return \App\Core\Models\Result<array{count: int, bytes: int}>
     */
    public function count(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): \App\Core\Models\Result
    {
        return $this->service->count($search, $source, $taskKey, $selectedKeys);
    }

    /**
     * @param list<string>|null $selectedKeys
     * @return \App\Core\Models\Result<array{forgotten: int, reachable: int}>
     */
    public function forget(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): \App\Core\Models\Result
    {
        return $this->service->forget($search, $source, $taskKey, $selectedKeys);
    }

    /**
     * @param list<string>|null $selectedKeys
     * @return \App\Core\Models\Result<array{offline: int, offline_folders: list<string>}>
     */
    public function offline(string $search, TrashLedgerSource $source, string $taskKey = '', ?array $selectedKeys = null): \App\Core\Models\Result
    {
        return $this->service->offline($search, $source, $taskKey, $selectedKeys);
    }
}
