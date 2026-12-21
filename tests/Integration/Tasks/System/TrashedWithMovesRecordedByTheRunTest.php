<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\OwedTrashRecords;
use App\Library\Files\OwedTrashRecordSettler;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Owed\OwedWorkLedger;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\System\OwedTrashMovesOfFileRecorder;
use App\Tasks\System\OwedTrashRecordOwners;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\FileTransferFactory;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * A file a run moves to the trash with another file, such as a video's NFO file, is recorded by
 * the run once the batch that moved it has recorded its own files, so a run that ends normally
 * leaves no move for Record Trash Moves, whose notice says the run ended before it recorded it.
 * On lab guest 1487 every Move to Trash run of a video with NFO files beside it ended with
 * "ended before it recorded 2 files", whatever the length of the video's file name.
 */
final class TrashedWithMovesRecordedByTheRunTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private string $library;
    private string $trash;
    private OwedTrashRecords $records;

    protected function setUp(): void
    {
        parent::setUp();
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('trashed-with-here'));
        $this->library = $root . '/movies';
        $this->trash = $root . '/trash';
        mkdir($this->library . '/Film (2020)', 0777, true);
        mkdir($this->trash . '/MoveToTrash/Film (2020)', 0777, true);
        $this->records = new OwedTrashRecords($this->main, $this->factory, $this->logger, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->seedTrack();
        $this->exec("UPDATE media_files SET file_path = '{$this->library}/Film (2020)/Film (2020).mkv' WHERE id = 1");
    }

    /**
     * The NFO files the run moved with the video are recorded as trashed with it, the one the
     * library lists leaves the library with no trash entry of its own, and no move is left owed.
     */
    public function testTheNfoFilesARunMovedWithAVideoAreRecordedByTheRun(): void
    {
        $named = $this->library . '/Film (2020)/Film (2020).nfo';
        $movie = $this->library . '/Film (2020)/movie.nfo';
        $this->seedTrack(2);
        $this->exec("UPDATE media_files SET file_path = '{$named}', filename = 'Film (2020).nfo', file_extension = 'nfo' WHERE id = 2");
        $namedCopy = $this->trashedWith($named);
        $movieCopy = $this->trashedWith($movie);

        $this->recorder()->recordMovedHere();

        self::assertSame(
            [
                ['media_file_id' => 1, 'role' => TrashCopyRole::TRASHED_WITH, 'trash_path' => $namedCopy, 'original_path' => $named, 'job_id' => 7],
                ['media_file_id' => 1, 'role' => TrashCopyRole::TRASHED_WITH, 'trash_path' => $movieCopy, 'original_path' => $movie, 'job_id' => 7],
            ],
            $this->rows('SELECT media_file_id, role, trash_path, original_path, job_id FROM task_trash_copies ORDER BY trash_path'),
        );
        self::assertSame([['deleted_reason' => 'trashed']], $this->rows('SELECT deleted_reason FROM media_files WHERE id = 2 AND deleted_at IS NOT NULL'));
        self::assertSame([], $this->rows('SELECT media_file_id FROM media_file_trash_entries'), 'Each copy has one record, the one of the video it went with.');
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
    }

    /**
     * A move Delete Title holds for a title until the title leaves its media manager is put back
     * should the run end first, so it waits for the title's release. The file's own move, which
     * the batch records itself, and another process's move, which Record Trash Moves settles once
     * that process ended, are left too.
     */
    public function testMovesThatAreNotTheRunsToRecordNowStayOwed(): void
    {
        $nfo = $this->library . '/Film (2020)/movie.nfo';
        $copy = $this->trash . '/MoveToTrash/Film (2020)/movie.nfo.trashed';
        file_put_contents($copy, 'nfo');
        self::assertSucceeded($this->records->owe($copy, $nfo, $this->library . '/Film (2020)/Film (2020).mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo, heldTitlePath: $this->library . '/Film (2020)', jobId: 7)));
        $video = $this->library . '/Film (2020)/Film (2020).mkv';
        $videoCopy = $this->trash . '/MoveToTrash/Film (2020)/Film (2020).mkv.trashed';
        file_put_contents($videoCopy, 'video');
        self::assertSucceeded($this->records->owe($videoCopy, $video, $video, new TrashRecordHint(mediaFileId: 1, jobId: 7)));
        $other = $this->library . '/Film (2020)/Film (2020).nfo';
        $otherCopy = $this->trashedWith($other);
        $this->exec("UPDATE owed_trash_records SET owner_pid = owner_pid + 1 WHERE trash_path = '{$otherCopy}'");

        $this->recorder()->recordMovedHere();

        self::assertSame([], $this->rows('SELECT id FROM task_trash_copies'));
        self::assertCount(3, $this->rows('SELECT id FROM owed_trash_records'));
    }

    /**
     * Delete Title releases the moves it held for a title once the title left its media manager,
     * in its afterBatch, which ends before the batch records what it moved with another file, so
     * the run records the NFO file it held as it records the rest.
     */
    public function testAHeldMoveIsRecordedByTheRunOnceTheTitleIsReleased(): void
    {
        $nfo = $this->library . '/Film (2020)/movie.nfo';
        $copy = $this->trash . '/MoveToTrash/Film (2020)/movie.nfo.trashed';
        file_put_contents($copy, 'nfo');
        self::assertSucceeded($this->records->owe($copy, $nfo, $this->library . '/Film (2020)/Film (2020).mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo, heldTitlePath: $this->library . '/Film (2020)', jobId: 7)));

        self::assertSucceeded($this->records->releaseTitle(7, $this->library . '/Film (2020)'));
        $this->recorder()->recordMovedHere();

        self::assertSame(
            [['media_file_id' => 1, 'role' => TrashCopyRole::TRASHED_WITH, 'trash_path' => $copy, 'job_id' => 7]],
            $this->rows('SELECT media_file_id, role, trash_path, job_id FROM task_trash_copies'),
        );
        self::assertSame([], $this->rows('SELECT id FROM owed_trash_records'));
    }

    /**
     * A batch asks for the moves made here with another file as each file ends, so a process that
     * made none since it last read them reads nothing. The ledger's table is renamed away, so a
     * read would fail.
     */
    public function testAProcessThatMovedNoFileWithAnotherReadsNothing(): void
    {
        $this->exec('ALTER TABLE scan_owed_work_items RENAME TO scan_owed_work_items_away');

        self::assertSame([], $this->records->movedWithHere()->getValue());
    }

    /**
     * A move held for its title is read once and found to wait, so the next read is made only
     * after Delete Title releases the title, and then finds the move.
     */
    public function testAReleasedTitleIsReadAgain(): void
    {
        $nfo = $this->library . '/Film (2020)/movie.nfo';
        $copy = $this->trash . '/MoveToTrash/Film (2020)/movie.nfo.trashed';
        file_put_contents($copy, 'nfo');
        self::assertSucceeded($this->records->owe($copy, $nfo, $this->library . '/Film (2020)/Film (2020).mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo, heldTitlePath: $this->library . '/Film (2020)', jobId: 7)));
        self::assertSame([], $this->records->movedWithHere()->getValue());

        self::assertSucceeded($this->records->releaseTitle(7, $this->library . '/Film (2020)'));

        $found = $this->records->movedWithHere()->getValue();
        self::assertSame([$copy], array_column($found, 'trashPath'));
    }

    /** The NFO file's move, made by this process for the run 7 as Move to Trash makes it, with its copy in the trash. */
    private function trashedWith(string $nfo): string
    {
        $copy = $this->trash . '/MoveToTrash/Film (2020)/' . basename($nfo) . '.trashed';
        file_put_contents($copy, 'nfo');
        self::assertSucceeded($this->records->owe($copy, $nfo, $this->library . '/Film (2020)/Film (2020).mkv', new TrashRecordHint(role: TrashCopyRole::TRASHED_WITH, mediaFileId: 1, originalPath: $nfo, jobId: 7)));

        return $copy;
    }

    private function recorder(): OwedTrashMovesOfFileRecorder
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trash);
        $libraries = FixedLibraryRegistry::withPaths([new LibraryPath($this->library, 'movie', 1, null, false)]);
        $handler = new ResultHandler($this->logger);
        $regenerable = self::createStub(RegenerableFileDataCleaner::class);
        $regenerable->method('purgeByMediaFileIds')->willReturn(Result::success());
        $locations = TrashLocationsFactory::forConfig($config, $libraries);
        $settler = new OwedTrashRecordSettler(
            $this->records,
            $locations,
            $libraries,
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, new MediaFileRepository($this->main, $this->logger, $this->factory)),
            $regenerable,
            new TrashCopyRepository($this->main, $this->factory, $locations, $this->logger),
            self::createStub(TrashFileMover::class),
            $handler,
            $this->logger,
            FileTransferFactory::scriptedSource(new FakeTempFileRegistry()),
        );
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('heldTrashPathKeys')->willReturn(Result::successWithArray([]));

        return new OwedTrashMovesOfFileRecorder($this->records, new OwedTrashRecordOwners(), $settler, $staged, $handler);
    }
}
