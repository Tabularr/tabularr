<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\OwedTrashRecord;
use App\Library\Files\OwedTrashRecords;
use App\Library\Files\OwedTrashRecordSettler;
use App\Library\Files\OwedTrashSettlement;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Owed\OwedWorkLedger;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\FileTransferFactory;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * A move into the trash whose run ended before any ledger recorded it is recorded from the
 * disk, so Settings, Trash lists the file and Restore can put it back (S3). Nothing is deleted but the
 * copy of a subtitle track whose video the run left as it was.
 */
final class OwedTrashRecordSettlerTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private string $library;
    private string $trash;
    private OwedTrashRecords $records;
    /** @var list<array{0: string, 1: string}> */
    private array $putBack = [];
    private bool $putBackFails = false;
    private ?FakeTempFileRegistry $ledger = null;
    private ?FileTransfer $transfer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('owed-trash'));
        $this->library = $root . '/tv';
        $this->trash = $root . '/trash';
        mkdir($this->library . '/Show/Season 01', 0777, true);
        mkdir($this->trash . '/MoveToTrash/Show/Season 01', 0777, true);
        $this->records = new OwedTrashRecords($this->main, $this->factory, $this->logger, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->seedTrack();
        $this->exec("UPDATE media_files SET file_path = '{$this->library}/Show/Season 01/e1.mkv' WHERE id = 1");
    }

    public function testAFileTheRunMovedIsRecordedAsTrashedWithItsCopy(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        $this->owe($copy, $source);
        file_put_contents($copy, 'bytes');

        self::assertSame(OwedTrashSettlement::RecordedFile, $this->settle());

        self::assertSame([['deleted_reason' => 'trashed']], $this->rows('SELECT deleted_reason FROM media_files WHERE id = 1'));
        self::assertSame([['trashed_path' => $copy, 'deleted_at' => null]], $this->rows('SELECT trashed_path, deleted_at FROM media_file_trash_entries WHERE media_file_id = 1'));
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
        self::assertFileExists($copy);
    }

    /** A share shows the file at the name it left for a minute after the run was killed in the move. */
    public function testAFileAShareStillShowsAtTheNameItLeftIsRecordedAsTrashed(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        $this->owe($copy, $source);
        file_put_contents($copy, 'bytes');
        $transfer = FileTransferFactory::showingFormerNames();
        $transfer->show($source, $copy);
        $this->transfer = $transfer;

        self::assertSame(OwedTrashSettlement::RecordedFile, $this->settle());

        self::assertSame([['deleted_reason' => 'trashed']], $this->rows('SELECT deleted_reason FROM media_files WHERE id = 1'));
        self::assertFileExists($copy);
    }

    public function testAMoveThatNeverLandedIsTakenBack(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        file_put_contents($source, 'bytes');
        $this->owe($this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed', $source);

        self::assertSame(OwedTrashSettlement::NothingMoved, $this->settle());

        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
        self::assertSame([], $this->rows('SELECT media_file_id FROM media_file_trash_entries'));
    }

    /**
     * A run killed while it copied a file to a trash on another disk leaves the part-made copy in
     * the `.tmp` folder beside the copy's place. The process that made the note is known to have ended,
     * so the part-made copy goes although a process has that number now, as this test's own has.
     */
    public function testThePartMadeCopyOfAMoveThatNeverLandedIsRemoved(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        file_put_contents($source, 'bytes');
        $this->owe($this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed', $source);
        mkdir($this->trash . '/MoveToTrash/Show/Season 01/.tmp');
        $partMade = $this->trash . '/MoveToTrash/Show/Season 01/.tmp/e1.mkv.trashed.1a2b3c4d';
        file_put_contents($partMade, 'byt');
        $this->ledger = new FakeTempFileRegistry([$partMade => (int) getmypid()]);

        self::assertSame(OwedTrashSettlement::NothingMoved, $this->settle());

        self::assertFileDoesNotExist($partMade);
        self::assertDirectoryDoesNotExist($this->trash . '/MoveToTrash/Show/Season 01/.tmp');
        self::assertSame('bytes', file_get_contents($source));
    }

    /**
     * The record of a copy names the file it is a copy of, before the copy is settled and after,
     * so a run that finds a copy of the same bytes in the trash takes it only when it is a copy of
     * the same file.
     */
    public function testTheRecordOfACopyNamesItsOwnFileAndNoOther(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $other = $this->library . '/Show HD/Season 01/e1.mkv';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        file_put_contents($source, 'bytes');
        file_put_contents($copy, 'bytes');
        $this->owe($copy, $source);

        self::assertTrue($this->records->recordsCopyOf($copy, $source)->getValue());
        self::assertFalse($this->records->recordsCopyOf($copy, $other)->getValue());
        self::assertFalse($this->records->recordsCopyOf($copy . '_1', $source)->getValue());

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertTrue($this->records->recordsCopyOf($copy, $source)->getValue());
        self::assertFalse($this->records->recordsCopyOf($copy, $other)->getValue());
    }

    public function testACopyWhoseFileStayedInPlaceBecomesABackupCopyAndNothingIsDeleted(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        file_put_contents($source, 'bytes');
        file_put_contents($copy, 'bytes');
        $this->owe($copy, $source);

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertSame(
            [['media_file_id' => 1, 'role' => TrashCopyRole::UNFINISHED, 'trash_path' => $copy, 'original_path' => $source, 'job_id' => 7, 'task_key' => 'cb0081ea']],
            $this->rows('SELECT media_file_id, role, trash_path, original_path, job_id, task_key FROM task_trash_copies'),
        );
        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertFileExists($source);
        self::assertFileExists($copy);
    }

    /** An NFO file that went to the trash with its video keeps that role, so the Trash page says which file it went with. */
    public function testAnNfoFileTrashedWithAVideoKeepsItsRole(): void
    {
        $nfo = $this->library . '/Show/Season 01/e1.nfo';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.nfo.trashed';
        file_put_contents($copy, 'nfo');
        $this->owe($copy, $nfo, $this->library . '/Show/Season 01/e1.mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo));

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertSame(
            [['media_file_id' => 1, 'role' => TrashCopyRole::TRASHED_WITH, 'original_path' => $nfo]],
            $this->rows('SELECT media_file_id, role, original_path FROM task_trash_copies'),
        );
    }

    /**
     * A library that lists NFO files gives an NFO file a row of its own, and the NFO file that went
     * to the trash with a video still keeps its role and that video, so the video's restore puts it
     * back. Its own row leaves the library without a trash entry of its own, so the Trash page
     * lists the file once, as trashed with the video.
     */
    public function testAnNfoFileTheLibraryListsKeepsItsRoleAndItsVideo(): void
    {
        $nfo = $this->library . '/Show/Season 01/e1.nfo';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.nfo.trashed';
        $this->seedTrack(2);
        $this->exec("UPDATE media_files SET file_path = '{$nfo}', filename = 'e1.nfo', file_extension = 'nfo' WHERE id = 2");
        file_put_contents($copy, 'nfo');
        $this->owe($copy, $nfo, $this->library . '/Show/Season 01/e1.mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo));

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertSame(
            [['media_file_id' => 1, 'role' => TrashCopyRole::TRASHED_WITH, 'trash_path' => $copy, 'original_path' => $nfo]],
            $this->rows('SELECT media_file_id, role, trash_path, original_path FROM task_trash_copies'),
        );
        self::assertSame([['deleted_reason' => 'trashed']], $this->rows('SELECT deleted_reason FROM media_files WHERE id = 2 AND deleted_at IS NOT NULL'));
        self::assertSame([], $this->rows('SELECT media_file_id FROM media_file_trash_entries'), 'The copy has one record, the one of the video it went with.');
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
        self::assertFileExists($copy);
    }

    /**
     * The row of such an NFO file is listed again once the file is back at its path, and a row that
     * has a trash entry of its own, or a path another row holds, stays as it is.
     */
    public function testTheRowOfAnNfoFileTrashedWithAVideoIsListedAgainOnceTheFileIsBack(): void
    {
        $nfo = $this->library . '/Show/Season 01/e1.nfo';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.nfo.trashed';
        $this->seedTrack(2);
        $this->exec("UPDATE media_files SET file_path = '{$nfo}', filename = 'e1.nfo', file_extension = 'nfo' WHERE id = 2");
        file_put_contents($copy, 'nfo');
        $this->owe($copy, $nfo, $this->library . '/Show/Season 01/e1.mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo));
        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());
        $lifecycle = new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, new MediaFileRepository($this->main, $this->logger, $this->factory));

        self::assertSame(0, self::assertSucceeded($lifecycle->restoreTrashedWithAt($this->library . '/Show/Season 01/e1.mkv')), 'The video\'s own path names no such row.');
        self::assertSame(2, self::assertSucceeded($lifecycle->restoreTrashedWithAt($nfo)));

        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 2'));
        self::assertSame(0, self::assertSucceeded($lifecycle->restoreTrashedWithAt($nfo)), 'A path with a live row is left as it is.');
    }

    /**
     * An NFO file whose video is not known still has a record, its own row's, so nothing it went
     * with is lost and it can be restored on its own.
     */
    public function testAnNfoFileTheLibraryListsWhoseVideoIsNotKnownIsRecordedAsItsOwnFile(): void
    {
        $nfo = $this->library . '/Show/Season 01/e1.nfo';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.nfo.trashed';
        $this->seedTrack(2);
        $this->exec("UPDATE media_files SET file_path = '{$nfo}', filename = 'e1.nfo', file_extension = 'nfo' WHERE id = 2");
        file_put_contents($copy, 'nfo');
        $this->owe($copy, $nfo, $nfo, new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, originalPath: $nfo));

        self::assertSame(OwedTrashSettlement::RecordedFile, $this->settle());

        self::assertSame([['trashed_path' => $copy]], $this->rows('SELECT trashed_path FROM media_file_trash_entries WHERE media_file_id = 2'));
        self::assertSame([], $this->rows('SELECT id FROM task_trash_copies'));
    }

    /** An NFO file whose move stopped before it left its place is an unfinished move, as any other file's. */
    public function testAnNfoFileThatStayedInPlaceIsAnUnfinishedMove(): void
    {
        $nfo = $this->library . '/Show/Season 01/e1.nfo';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.nfo.trashed';
        file_put_contents($copy, 'nfo');
        file_put_contents($nfo, 'nfo');
        $this->owe($copy, $nfo, $this->library . '/Show/Season 01/e1.mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo));

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertSame([['role' => TrashCopyRole::UNFINISHED]], $this->rows('SELECT role FROM task_trash_copies'));
        self::assertFileExists($nfo);
    }

    public function testABackupOfATrackKeepsTheRoleItsMarkerNamed(): void
    {
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.eng.ORIGINAL.srt.trashed';
        file_put_contents($copy, 'subtitle');
        $this->owe($copy, '/tmp/.extracted-3.srt', $this->library . '/Show/Season 01/e1.mkv', new TrashRecordHint(role: TrashCopyRole::ORIGINAL_SUBTITLE));

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertSame(
            [['media_file_id' => 1, 'role' => TrashCopyRole::ORIGINAL_SUBTITLE, 'original_path' => null]],
            $this->rows('SELECT media_file_id, role, original_path FROM task_trash_copies'),
        );
    }

    public function testAFileHeldForATitleThatWasNeverRemovedGoesBack(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/DeleteTitle/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'bytes');
        $this->owe($copy, $source, hint: new TrashRecordHint(mediaFileId: 1, heldTitlePath: $this->library . '/Show'));

        self::assertSame(OwedTrashSettlement::PutBack, $this->settle());

        self::assertSame([[$copy, $source]], $this->putBack);
        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
    }

    public function testAHeldFileThatCannotGoBackIsRecordedInTheTrash(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/DeleteTitle/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'bytes');
        $this->putBackFails = true;
        $this->owe($copy, $source, hint: new TrashRecordHint(mediaFileId: 1, heldTitlePath: $this->library . '/Show'));

        self::assertSame(OwedTrashSettlement::RecordedFile, $this->settle());
        self::assertSame([['trashed_path' => $copy]], $this->rows('SELECT trashed_path FROM media_file_trash_entries'));
    }

    public function testAFileSetAsideForAnInstallGoesBackWhileNothingHasItsName(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/Remux/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'bytes');
        $this->owe($copy, $source, hint: new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $source));

        self::assertSame(OwedTrashSettlement::PutBack, $this->settle());

        self::assertSame([[$copy, $source]], $this->putBack);
        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 1'));
        self::assertSame([], $this->rows('SELECT media_file_id FROM media_file_trash_entries'));
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
    }

    public function testAFileSetAsideWhoseNameTheNewFileTookIsAReplacedCopy(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/Remux/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'old bytes');
        file_put_contents($source, 'new bytes');
        $this->owe($copy, $source, hint: new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $source));

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertSame([], $this->putBack);
        self::assertSame(
            [['media_file_id' => 1, 'role' => TrashCopyRole::REPLACED, 'original_path' => $source]],
            $this->rows('SELECT media_file_id, role, original_path FROM task_trash_copies'),
        );
        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 1'));
    }

    public function testAFileSetAsideForANewNameStaysInTheTrashOnceTheNewNameHoldsAFile(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $installed = $this->library . '/Show/Season 01/e1.mp4';
        $copy = $this->trash . '/Convert/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'old bytes');
        file_put_contents($installed, 'new bytes');
        $this->owe($copy, $source, $installed, new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $source));

        self::assertSame(OwedTrashSettlement::RecordedFile, $this->settle());

        self::assertSame([], $this->putBack);
        self::assertFileExists($copy);
    }

    public function testAFileSetAsideForANewNameGoesBackWhileTheNewNameIsEmpty(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/Convert/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'old bytes');
        $this->owe($copy, $source, $this->library . '/Show/Season 01/e1.mp4', new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $source));

        self::assertSame(OwedTrashSettlement::PutBack, $this->settle());
        self::assertSame([[$copy, $source]], $this->putBack);
    }

    public function testAFileToGoBackWaitsWhileItsLibraryDoesNotAnswer(): void
    {
        $source = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/DeleteTitle/Show/Season 01/e1.mkv.trashed';
        mkdir(dirname($copy), 0777, true);
        file_put_contents($copy, 'bytes');
        $this->owe($copy, $source, hint: new TrashRecordHint(mediaFileId: 1, heldTitlePath: $this->library . '/Show'));
        rename($this->library, $this->library . '-away');

        self::assertSame(OwedTrashSettlement::Waiting, $this->settle());

        self::assertSame([], $this->putBack);
        self::assertCount(1, $this->rows('SELECT id FROM owed_trash_records'));
    }

    /**
     * The record must reach the disk before the file moves, or a power cut after the move leaves a
     * file in the trash and no record of it. A commit synced to disk is `synchronous = FULL`.
     */
    public function testARecordIsCommittedToDiskBeforeTheMoveAndTheLevelComesBack(): void
    {
        $db = $this->main->getDb();
        self::assertTrue($db->exec('PRAGMA main.synchronous = NORMAL'));
        self::assertTrue($db->exec('CREATE TEMP TABLE seen_level (level INTEGER)'));
        self::assertTrue($db->exec('CREATE TEMP TRIGGER owed_level AFTER INSERT ON main.scan_owed_work_items
            BEGIN INSERT INTO seen_level SELECT synchronous FROM pragma_synchronous; END'));

        $this->owe($this->trash . '/a.trashed', $this->library . '/Show/a.mkv');

        self::assertSame([['level' => 2]], $this->rows('SELECT level FROM seen_level'));
        self::assertSame(1, (int) $db->querySingle('PRAGMA main.synchronous'));
    }

    /** Inside a caller's transaction the level cannot change, so the caller's commit decides and nothing fails. */
    public function testARecordWrittenInsideATransactionIsWrittenAsItIs(): void
    {
        $db = $this->main->getDb();
        self::assertTrue($db->exec('BEGIN'));
        $this->owe($this->trash . '/a.trashed', $this->library . '/Show/a.mkv');
        self::assertTrue($db->exec('COMMIT'));

        self::assertCount(1, $this->rows('SELECT id FROM owed_trash_records'));
    }

    public function testALibraryThatDoesNotAnswerLeavesTheRecordForLater(): void
    {
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        file_put_contents($copy, 'bytes');
        $this->owe($copy, $this->library . '/Show/Season 01/e1.mkv');
        rename($this->library, $this->library . '-away');

        self::assertSame(OwedTrashSettlement::Waiting, $this->settle());
        self::assertCount(1, $this->rows('SELECT id FROM owed_trash_records'));
        self::assertSame([['deleted_at' => null]], $this->rows('SELECT deleted_at FROM media_files WHERE id = 1'));
    }

    public function testALedgerWriteOfTheSamePathSettlesTheRecordInItsTransaction(): void
    {
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        $this->owe($copy, $this->library . '/Show/Season 01/e1.mkv');
        $this->owe($copy . '2', $this->library . '/Show/Season 01/e2.mkv');
        $this->owe($copy . '3', $this->library . '/Show/Season 01/e3.mkv');

        $this->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (1, '{$copy}')");
        $this->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (2, 'elsewhere')");
        $this->exec("UPDATE media_file_trash_entries SET trashed_path = '{$copy}2' WHERE media_file_id = 2");
        $this->exec("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
            VALUES (1, 's', 1, 't', 'replaced', '{$copy}3', '2026-11-25 00:00:00')");

        self::assertSame([], $this->rows('SELECT trash_path FROM owed_trash_records'));
    }

    public function testARunsTitleReleaseKeepsItsFilesInTheTrash(): void
    {
        $this->owe($this->trash . '/a.trashed', $this->library . '/Show/a.mkv', hint: new TrashRecordHint(heldTitlePath: $this->library . '/Show', jobId: 7));
        $this->owe($this->trash . '/b.trashed', $this->library . '/Other/b.mkv', hint: new TrashRecordHint(heldTitlePath: $this->library . '/Other', jobId: 7));
        $this->owe($this->trash . '/c.trashed', $this->library . '/Show/c.mkv', hint: new TrashRecordHint(heldTitlePath: $this->library . '/Show', jobId: 8));

        self::assertSame(1, self::assertSucceeded($this->records->releaseTitle(7, $this->library . '/Show')));

        self::assertSame(
            [['held_title_path' => null], ['held_title_path' => $this->library . '/Other'], ['held_title_path' => $this->library . '/Show']],
            $this->rows('SELECT held_title_path FROM owed_trash_records ORDER BY id'),
        );
    }

    /**
     * A run stopped after it kept copies of a video's subtitle tracks, before it changed the video,
     * leaves copies of a change that never happened, so they are deleted with their empty folders and
     * the Trash page lists none.
     */
    public function testACopyOfATrackWhoseVideoStayedAsItWasIsDeleted(): void
    {
        [$video, $copy] = $this->trackCopy();

        self::assertSame(OwedTrashSettlement::TakenBack, $this->settle());

        self::assertFileDoesNotExist($copy);
        self::assertDirectoryDoesNotExist($this->trash . '/MoveToTrash');
        self::assertDirectoryExists($this->trash);
        self::assertSame('the video', file_get_contents($video));
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
        self::assertSame([], $this->rows('SELECT trash_path FROM task_trash_copies'));
    }

    /** The run changed the video before it was stopped, so the copy is of a change that happened. */
    public function testACopyOfATrackWhoseVideoChangedIsRecorded(): void
    {
        [$video, $copy] = $this->trackCopy();
        file_put_contents($video, 'the video with its new track');

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertFileExists($copy);
        self::assertSame([['role' => 'original_subtitle', 'trash_path' => $copy]], $this->rows('SELECT role, trash_path FROM task_trash_copies'));
    }

    /** A new version that waits in Staged Files is a change a person decides, so its copies stay. */
    public function testACopyOfATrackWhoseNewVersionWaitsIsRecorded(): void
    {
        [, $copy] = $this->trackCopy();

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle(newVersionWaits: true));

        self::assertFileExists($copy);
    }

    /** A record of an earlier version names no video, and its copy is recorded as it was then. */
    public function testACopyOfATrackWithNoVideoInItsRecordIsRecorded(): void
    {
        [, $copy] = $this->trackCopy(stamped: false);

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertFileExists($copy);
    }

    /**
     * A run stopped inside its install left the original in the trash and nothing at its name. The
     * original goes back, which leaves the video as it was, so the copies of its tracks go too,
     * although the copy's record comes first. The original's own record is gone when its turn comes.
     */
    public function testACopyOfATrackGoesWhenTheOriginalOfAStoppedInstallGoesBack(): void
    {
        [$video, $copy] = $this->trackCopy();
        $original = $this->trash . '/MoveToTrash/Show/Season 01/e1.mkv.trashed';
        $this->owe($original, $video, $video, new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $video));
        rename($video, $original);

        self::assertSame(OwedTrashSettlement::TakenBack, $this->settle());

        self::assertSame('the video', file_get_contents($video));
        self::assertFileDoesNotExist($copy);
        self::assertFileDoesNotExist($original);
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
    }

    /** A video that is gone for another reason says nothing of the change, so the copy may be all that is left of it. */
    public function testACopyOfATrackWhoseVideoIsGoneIsRecorded(): void
    {
        [$video, $copy] = $this->trackCopy();
        unlink($video);

        self::assertSame(OwedTrashSettlement::RecordedCopy, $this->settle());

        self::assertFileExists($copy);
    }

    /** A library that does not answer hides the video, so the copy waits. */
    public function testACopyOfATrackWaitsWhileTheVideosLibraryDoesNotAnswer(): void
    {
        [, $copy] = $this->trackCopy();
        rename($this->library, $this->library . '-away');

        self::assertSame(OwedTrashSettlement::Waiting, $this->settle());

        self::assertFileExists($copy);
        self::assertCount(1, $this->rows('SELECT id FROM owed_trash_records'));
    }

    /** @return array{0: string, 1: string} The video and the copy of its track in the trash. */
    private function trackCopy(bool $stamped = true): array
    {
        $video = $this->library . '/Show/Season 01/e1.mkv';
        $copy = $this->trash . '/MoveToTrash/Show/Season 01/e1.4.ORIGINAL.srt.trashed';
        file_put_contents($video, 'the video');
        file_put_contents($copy, 'the track');
        $this->owe($copy, dirname($this->library) . '/tmp/e1.4.srt', $video, new TrashRecordHint(role: TrashCopyRole::ORIGINAL_SUBTITLE, jobId: 7, videoBefore: $stamped ? FileStamp::of($video) : null));

        return [$video, $copy];
    }

    private function owe(string $copy, string $source, ?string $anchor = null, ?TrashRecordHint $hint = null): void
    {
        $hint ??= new TrashRecordHint(jobId: 7);
        if ($hint->jobId === 0) {
            $hint = new TrashRecordHint($hint->role, $hint->mediaFileId, $hint->originalPath, $hint->heldTitlePath, 7, $hint->taskKey, $hint->takenBy, $hint->videoBefore);
        }
        self::assertSucceeded($this->records->owe($copy, $source, $anchor ?? $source, $hint));
    }

    private function settle(bool $newVersionWaits = false): OwedTrashSettlement
    {
        $page = self::assertSucceeded($this->records->after(0));
        self::assertNotSame([], $page);
        $record = $page[0];
        self::assertInstanceOf(OwedTrashRecord::class, $record);

        return self::assertSucceeded($this->settler()->settle($record, 'cb0081ea', $newVersionWaits));
    }

    private function settler(): OwedTrashRecordSettler
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trash);
        $libraries = FixedLibraryRegistry::withPaths([new LibraryPath($this->library, 'series', 1, null, false)]);
        $handler = new ResultHandler($this->logger);
        $regenerable = self::createStub(RegenerableFileDataCleaner::class);
        $regenerable->method('purgeByMediaFileIds')->willReturn(Result::success());
        $mover = self::createStub(TrashFileMover::class);
        $mover->method('putBack')->willReturnCallback(function (string $copy, string $source): Result {
            if ($this->putBackFails) {
                return Result::fileSystemFailure('Something else is at ' . $source . ' now.');
            }
            $this->putBack[] = [$copy, $source];
            rename($copy, $source);

            return Result::success();
        });
        $locations = TrashLocationsFactory::forConfig($config, $libraries);

        return new OwedTrashRecordSettler(
            $this->records,
            $locations,
            $libraries,
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, new MediaFileRepository($this->main, $this->logger, $this->factory)),
            $regenerable,
            new TrashCopyRepository($this->main, $this->factory, $locations, $this->logger),
            $mover,
            $handler,
            $this->logger,
            $this->transfer ?? FileTransferFactory::scriptedSource($this->ledger ?? new FakeTempFileRegistry()),
        );
    }
}
