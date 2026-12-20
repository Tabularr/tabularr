<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\User;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Files that Move Files took out of every library come back as the files they were, with the real
 * task, reconciler, and database, and real files on disk. See docs/FILE_TRANSFER.md.
 */
final class UndoOfAMoveOutOfEveryLibraryTest extends ControllerDatabaseTest
{
    private const string ADDED = '2026-01-02 03:04:05';

    private string $video;
    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        $this->video = $this->libraryPath . '/Example/episode.mkv';
        $this->outside = $this->root . '/Elsewhere/Example';
        touch($this->video, 1700000000);
        clearstatcache();
        $hash = $this->service(EdgeHashReader::class)->forFile($this->video);
        self::assertNotNull($hash);
        $this->db->exec("UPDATE media_files SET file_size = 7, file_mtime = 1700000000, created_at = '" . self::ADDED . "', edge_hash = X'" . bin2hex($hash) . "' WHERE id = 1");
    }

    /** The same row, with its line, its MediaInfo, and its File Added date, several times in a row. */
    public function testAFileComesBackUnderItsOwnRecordEveryTime(): void
    {
        $line = $this->value('SELECT media_item_id FROM media_files WHERE id = 1');
        for ($round = 0; $round < 3; $round++) {
            self::assertSame([MediaMutationKind::Moved, 1, []], $this->move($this->video, $this->outside . '/episode.mkv'));
            self::assertFileDoesNotExist($this->video);
            self::assertSame(0, $this->value('SELECT count(*) FROM media_files WHERE id = 1 AND deleted_at IS NULL'));

            self::assertSame([MediaMutationKind::IndependentAdded, null, [1]], $this->move($this->outside . '/episode.mkv', $this->video, returning: true));
            self::assertSame('fixture', file_get_contents($this->video));
            self::assertFileDoesNotExist($this->outside . '/episode.mkv');
        }

        self::assertSame(1, $this->value("SELECT count(*) FROM media_files WHERE id = 1 AND deleted_at IS NULL AND created_at = '" . self::ADDED . "' AND media_item_id = {$line}"));
        self::assertSame(1, $this->value("SELECT count(*) FROM media_files WHERE file_path LIKE '%episode.mkv'"));
        self::assertSame(1, $this->value('SELECT count(*) FROM mediainfo_general_tracks WHERE media_file_id = 1'));
    }

    /** An exFAT disk keeps times to two seconds, and the file is still the one that left. */
    public function testAFileWhoseTimeTheOtherDiskRoundedComesBackWithTheTimeItHad(): void
    {
        $this->move($this->video, $this->outside . '/episode.mkv');
        touch($this->outside . '/episode.mkv', 1700000001);

        self::assertSame([MediaMutationKind::IndependentAdded, null, [1]], $this->move($this->outside . '/episode.mkv', $this->video, returning: true));
        clearstatcache();
        self::assertSame(1700000000, filemtime($this->video));
    }

    #[DataProvider('filesThatAreNotTheMovedOne')]
    public function testAnotherFileUnderTheNameStaysWhereItIs(string $bytes): void
    {
        $this->move($this->video, $this->outside . '/episode.mkv');
        file_put_contents($this->outside . '/episode.mkv', $bytes);

        self::assertSame('Skipped: This is not the file that was moved, or it was changed since.', $this->refused($this->outside . '/episode.mkv', $this->video));
        self::assertSame($bytes, file_get_contents($this->outside . '/episode.mkv'));
        self::assertFileDoesNotExist($this->video);
    }

    /** @return iterable<string, array{string}> */
    public static function filesThatAreNotTheMovedOne(): iterable
    {
        yield 'another size' => ['another file'];
        yield 'the same size' => ['Fixture'];
    }

    public function testAFileWhoseOldNameIsTakenStaysAndNothingIsOverwritten(): void
    {
        $this->move($this->video, $this->outside . '/episode.mkv');
        file_put_contents($this->video, 'a newer release');

        self::assertSame('Skipped: A file with the same name already exists at the destination.', $this->refused($this->outside . '/episode.mkv', $this->video));
        self::assertSame('a newer release', file_get_contents($this->video));
        self::assertSame('fixture', file_get_contents($this->outside . '/episode.mkv'));
    }

    /** A subtitle the library lists leaves with its video and comes back with it, under its own record. */
    public function testASubtitleThatFollowsItsVideoLeavesAndComesBackWithIt(): void
    {
        $subtitle = $this->libraryPath . '/Example/episode.en.srt';
        file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
        $id = Cast::toInt($this->service(LiveFileRegistrar::class)->register($subtitle, $this->libraryPath . '/Example')['media_file_id'] ?? 0);
        self::assertGreaterThan(0, $id);

        $this->move($this->video, $this->outside . '/episode.mkv');
        self::assertFileExists($this->outside . '/episode.en.srt');
        self::assertSame(0, $this->value("SELECT count(*) FROM media_files WHERE deleted_at IS NULL AND file_path LIKE '%episode%'"), 'No library holds the folder, so neither file is listed.');

        $this->move($this->outside . '/episode.mkv', $this->video, returning: true);
        self::assertFileExists($subtitle);
        self::assertSame(1, $this->value("SELECT count(*) FROM media_files WHERE id = {$id} AND deleted_at IS NULL"));
    }

    /** A newer file took the line and left for another name, and each of the two has its own line after. */
    public function testAFileWhoseLineANewerFileContinuedHasItsLineAgain(): void
    {
        $line = $this->value('SELECT media_item_id FROM media_files WHERE id = 1');
        $this->move($this->video, $this->outside . '/episode.mkv');
        $newer = dirname($this->video) . '/newer.mkv';
        file_put_contents($newer, 'a newer release');
        $id = Cast::toInt($this->service(LiveFileRegistrar::class)->register($newer, dirname($this->video))['media_file_id'] ?? 0);
        $this->db->exec("UPDATE media_files SET media_item_id = {$line} WHERE id = {$id}");

        $this->move($this->outside . '/episode.mkv', $this->video, returning: true);

        self::assertSame(1, $this->value("SELECT count(*) FROM media_files WHERE id = 1 AND deleted_at IS NULL AND media_item_id = {$line}"));
        self::assertSame(1, $this->value("SELECT count(*) FROM media_files WHERE id = {$id} AND deleted_at IS NULL AND media_item_id <> {$line} AND media_item_id > 0"));
        self::assertSame(1, $this->value('SELECT count(DISTINCT media_title_id) FROM media_items WHERE id IN (SELECT media_item_id FROM media_files WHERE deleted_at IS NULL)'));
    }

    /** A person deleted the title while its file was outside, so the file gets the title its folder gives. */
    public function testAFileWhoseTitleWasDeletedMeanwhileGetsATitleAgain(): void
    {
        $this->move($this->video, $this->outside . '/episode.mkv');
        // What deleting a title leaves: the removed rows of its files, with no line.
        $this->db->exec('UPDATE media_files SET media_item_id = NULL');
        $this->db->exec('DELETE FROM media_items');
        $this->db->exec('DELETE FROM media_titles');
        self::assertSame(0, $this->value('SELECT media_item_id FROM media_files WHERE id = 1'));

        $this->move($this->outside . '/episode.mkv', $this->video, returning: true);

        self::assertSame(1, $this->value("SELECT count(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id JOIN media_titles t ON t.id = i.media_title_id WHERE f.id = 1 AND f.deleted_at IS NULL AND t.title_path = '" . dirname($this->video) . "'"));
    }

    /**
     * A run that stopped after it moved the file and before it told the library: the next run settles
     * the row, so the file is in the library or out of it as it is on the disk.
     */
    public function testAStoppedMoveAndAStoppedUndoLeaveTheRowWhereTheFileIs(): void
    {
        $rows = $this->service(StoppedMoveLibraryRows::class);
        $elsewhere = $this->outside . '/episode.mkv';
        mkdir($this->outside, 0777, true);

        rename($this->video, $elsewhere);
        self::assertSame(MediaMutationKind::Moved, $rows->follow($this->video, $elsewhere)?->kind);
        self::assertSame(0, $this->value("SELECT count(*) FROM media_files WHERE deleted_at IS NULL AND file_path LIKE '%/episode.mkv'"), 'No library holds the folder the file went to.');

        rename($elsewhere, $this->video);
        self::assertSame(MediaMutationKind::IndependentAdded, $rows->follow($elsewhere, $this->video)?->kind);
        self::assertSame(1, $this->value("SELECT count(*) FROM media_files WHERE id = 1 AND deleted_at IS NULL AND created_at = '" . self::ADDED . "'"));
    }

    /** @return array{MediaMutationKind|null, int|null, array<int>} what the open pages are told of the file */
    private function move(string $from, string $to, bool $returning = false): array
    {
        [$result, $facts] = $this->runMove($from, $to, $returning);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $fact = $facts[0] ?? null;
        self::assertNotNull($fact);

        return [$fact->kind, $fact->sourceMediaFileId, $fact->newMediaFileIds];
    }

    /** What the run says of the file it left where it is. */
    private function refused(string $from, string $to): string
    {
        [$result, $facts] = $this->runMove($from, $to, true);
        self::assertSame([], $facts);

        return $result->getMessage();
    }

    /** @return array{Result<ProcessOutcome>, list<\App\Tasks\Batch\Results\MediaMutationFact>} */
    private function runMove(string $from, string $to, bool $returning): array
    {
        $plan = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => dirname($to), 'take_sidecars' => true, 'undo_of' => $returning ? 3 : 0,
            'entries' => [['media_file_id' => 1, 'path' => $from, 'new_path' => $to, 'returning' => $returning]],
        ])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->service(TaskPlanRegistry::class)->initialize($plan, [$from => $plan->entries()[0]]);
        $task = $this->service(MoveFiles::class);
        self::assertSame($returning, $task->takesFileOutsideLibraries($from));
        $file = new TaskRunFile($from);
        $file->setDbIdentityResolver(static fn(): ?array => $returning ? null : ['media_file_id' => 1, 'media_entry_ids' => [], 'library_id' => 1, 'title_path' => null]);
        $batch = new BatchContext([$file]);
        $result = $task->processItem($file);
        $facts = [];
        $history = [];
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        if ($outcome instanceof ProcessOutcome && $outcome->changed) {
            $file->setItemDataValue('__originalPath', $from);
            $batch->setOutcome($file, $outcome);
            $this->service(OutputFileReconciler::class)->reconcile([$file], $batch, $history, $facts);
        }

        return [$result, array_values($facts)];
    }

    private function value(string $sql): int
    {
        return Cast::toInt($this->db->querySingle($sql));
    }
}
