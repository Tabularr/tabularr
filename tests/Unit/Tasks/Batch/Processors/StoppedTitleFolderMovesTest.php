<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswer;
use App\Core\Files\RemoteRenameWait;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Rename\OwedTitleFolderMove;
use App\Library\Rename\OwedTitleFolderMoveRepository;
use App\Library\Rename\StoppedRename;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Processors\StoppedMoveUpdates;
use App\Tasks\Batch\Processors\StoppedRenameFolders;
use App\Tasks\Batch\Processors\StoppedTitleFolderMoves;
use App\Tasks\System\StoppedRenameSentences;
use App\Tasks\User\Rename\MovedTitleFolder;
use Tests\Support\Library\FinishesStoppedRenames;
use Tests\Support\Library\OwedRenameRunsFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run of Rename Title Folders to Match Media Manager that is killed after Sonarr or Radarr moved a
 * folder leaves the title at its old folder in the library. The run wrote the move down before it asked
 * for it, and Finish Stopped Renames has the library follow the folder the disk shows moved, and drops
 * the note of one that did not move. No other app is asked anything.
 */
final class StoppedTitleFolderMovesTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;
    use FinishesStoppedRenames;

    private const int JOB = 41;

    private string $old;

    private string $new;

    private OwedTitleFolderMoveRepository $moves;

    private RuntimeProcessContext $process;

    protected function setUp(): void
    {
        parent::setUp();
        $library = PathNormalizer::normalize($this->createTemporaryDirectory('stopped-title-folders'));
        $this->old = $library . '/Show';
        $this->new = $library . '/Show (2020)';
        mkdir($this->old);
        file_put_contents($this->old . '/Show - S01E01.mkv', 'video one');
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (2, 'Show', '" . \SQLite3::escapeString($this->old) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (20, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, 20, '" . \SQLite3::escapeString($this->old . '/Show - S01E01.mkv') . "', 'Show - S01E01.mkv', 'mkv', 9, 1700000000, '2026-01-01 00:00:00')");
        \Tests\Support\RuntimeAttachment::ensure($this->db);
        (new \App\Core\Database\Schema\RuntimeSchema())->ensure($this->db);
        $this->process = new RuntimeProcessContext();
        $this->moves = OwedRenameRunsFactory::titleFolderMovesOver($this->main, $this->process);
    }

    public function testTheTitleOfAKilledRunFollowsItsFolderWithItsFiles(): void
    {
        $this->killedAfterItAsked();
        rename($this->old, $this->new);

        $renames = $this->finish(time() + 30);

        self::assertSame([['title_path' => $this->new]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));
        self::assertSame([['id' => 7, 'media_item_id' => 20, 'file_path' => $this->new . '/Show - S01E01.mkv', 'deleted_at' => null]], $this->rows('SELECT id, media_item_id, file_path, deleted_at FROM media_files'), 'the file keeps its row, its item, and so its history');
        self::assertEquals([new StoppedRename(self::JOB, [], 0, null, true, false, [], true, [$this->old => $this->new])], $renames);
        self::assertSame(['Rename Title Folders to Match Media Manager #41 ended before the library had the new name of a title folder. The library has it now: Show (2020).'], StoppedRenameSentences::of('Rename Title Folders to Match Media Manager #41', $renames));
        self::assertSame([], $this->moves->all()->getValue());
    }

    /**
     * Sonarr may move the folder minutes after the run was stopped, because the request waits behind its other
     * work, so the note of one that is still at its old path stays for about 45 minutes, and nobody is told.
     */
    public function testAFolderSonarrMovesLateIsFollowedAndTheNoteOfOneThatNeverMovesIsDropped(): void
    {
        $this->killedAfterItAsked();
        self::assertSame([], $this->finish(time()));
        self::assertSame([], $this->finish(time() + 30));
        self::assertSame([''], array_map(static fn(OwedTitleFolderMove $move): string => $move->note->why, $this->owed()), 'Sonarr may still be moving it');
        rename($this->old, $this->new);
        self::assertCount(1, $this->finish(time() + 90));
        self::assertSame([['title_path' => $this->new]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));

        rename($this->new, $this->old);
        $this->exec("UPDATE media_titles SET title_path = '" . \SQLite3::escapeString($this->old) . "' WHERE id = 2");
        $this->killedAfterItAsked();
        $now = time();
        for ($look = 1; $look < SettingsRegistry::STOPPED_FOLDER_MOVE_LOOKS; $look++) {
            $now += SettingsRegistry::STOPPED_RENAME_LONGEST_RETRY_SECONDS;
            self::assertSame([], $this->finish($now));
            self::assertCount(1, $this->owed(), 'after look ' . $look);
        }
        self::assertSame([], $this->finish($now + SettingsRegistry::STOPPED_RENAME_LONGEST_RETRY_SECONDS));
        self::assertSame([], $this->moves->all()->getValue());
        self::assertSame([['title_path' => $this->old]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));
    }

    public function testTheMoveOfARunThatStillWorksIsLeftToTheRun(): void
    {
        $this->process->beginRun(self::JOB, true);
        self::assertGreaterThan(0, $this->stopped()->begin($this->old, $this->new));
        rename($this->old, $this->new);

        self::assertSame([], $this->finish(time() + 30));
        self::assertCount(1, $this->moves->all()->getValue());
        self::assertSame([['title_path' => $this->old]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));
    }

    /** A move the run saw through takes its note away, and one it did not is handed on at once, because the worker may work on other runs. */
    public function testTheRunEndsItsNote(): void
    {
        $stopped = $this->stopped();
        $stopped->end($stopped->begin($this->old, $this->new), true);
        self::assertSame([], $this->moves->all()->getValue());

        $stopped->end($stopped->begin($this->old, $this->new), false);
        self::assertSame([0], array_map(static fn(OwedTitleFolderMove $move): int => $move->writer->pid, $this->owed()));
    }

    public function testTheNoteWaitsWhileTheLibraryFolderDoesNotAnswer(): void
    {
        $this->killedAfterItAsked();
        rename($this->old, $this->new);
        $locations = self::createStub(TrashLocations::class);
        $locations->method('answerOf')->willReturn(PathAnswer::Silent);

        $renames = $this->finish(time() + 30, new StoppedRenameFolders($locations));

        $why = 'the folder ' . \App\Core\Logging\LogText::path(dirname($this->old)) . ' does not answer';
        self::assertSame(['Rename #41 ended before the library had the new name of the title folder Show, because ' . $why . '. Tabularr tries again by itself.'], StoppedRenameSentences::of('Rename #41', $renames));
        self::assertSame([$why], array_map(static fn(OwedTitleFolderMove $move): string => $move->note->why, $this->owed()));
        self::assertCount(1, $this->finish(time() + 120), 'and the next attempt finishes it once the folder answers');
        self::assertSame([['title_path' => $this->new]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));
    }

    /** A busy database takes no write, so the note stays, the run says why, and the next attempt gives the title its new folder. */
    public function testTheNoteStaysWhileTheDatabaseTakesNoWrite(): void
    {
        $this->killedAfterItAsked();
        rename($this->old, $this->new);
        $busy = self::createStub(MediaWriteTransaction::class);
        $busy->method('run')->willReturn(null);

        $renames = $this->finish(time() + 30, transaction: $busy);

        self::assertSame(['Rename #41 ended before the library had the new name of the title folder Show, because the database did not answer. Tabularr tries again by itself.'], StoppedRenameSentences::of('Rename #41', $renames));
        self::assertCount(1, $this->owed());
        self::assertSame([['title_path' => $this->old]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));

        self::assertCount(1, $this->finish(time() + 120));
        self::assertSame([['title_path' => $this->new]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));
        self::assertSame([], $this->owed());
    }

    /**
     * Sonarr copies the folder file by file where it cannot rename it, so a run stopped meanwhile finds both
     * folders. The note waits for the old one to go. Once a library scan holds a title at the new folder, the
     * scan has joined the two, and the note goes.
     */
    public function testTheNoteWaitsWhileBothFoldersAreThere(): void
    {
        $this->killedAfterItAsked();
        mkdir($this->new);
        copy($this->old . '/Show - S01E01.mkv', $this->new . '/Show - S01E01.mkv');

        $renames = $this->finish(time() + 30);
        self::assertSame(['Rename #41 ended before the library had the new name of the title folder Show, because both the old folder and the new one are there. Tabularr tries again by itself.'], StoppedRenameSentences::of('Rename #41', $renames));
        self::assertCount(1, $this->owed());

        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (3, 'Show', '" . \SQLite3::escapeString($this->new) . "', '2026-01-02 00:00:00', '2026-01-02 00:00:00')");
        self::assertSame([], $this->finish(time() + 120));
        self::assertSame([], $this->owed(), 'A library scan was faster.');
    }

    /** A title whose folder was renamed again, moved to another library, or deleted before the runner looks is at neither path, which the next library scan finds. */
    public function testTheNoteOfAFolderAtNeitherPathGoes(): void
    {
        $this->killedAfterItAsked();
        rename($this->old, dirname($this->old) . '/Show (2020) {tvdb-1}');

        self::assertSame([], $this->finish(time() + 30));
        self::assertSame([], $this->owed());
        self::assertSame([['title_path' => $this->old]], $this->rows('SELECT title_path FROM media_titles WHERE id = 2'));
    }

    /** @return list<OwedTitleFolderMove> */
    private function owed(): array
    {
        return $this->moves->all()->getValue();
    }

    /** The run wrote the move down and asked for it, and its worker was killed. */
    private function killedAfterItAsked(): void
    {
        $this->process->beginRun(self::JOB, true);
        self::assertGreaterThan(0, $this->stopped()->begin($this->old, $this->new));
        $this->process->endRun();
        foreach ($this->moves->all()->getValue() as $move) {
            self::assertTrue($this->moves->rows->takeOver($move->id, $move->writer, new ProcessIdentity(0, ''))->getValue());
        }
    }

    /** @return list<StoppedRename> What Finish Stopped Renames finds at `$now`. */
    private function finish(int $now, ?StoppedRenameFolders $folders = null, ?MediaWriteTransaction $transaction = null): array
    {
        $updates = $this->createMock(StoppedMoveUpdates::class);
        $updates->expects(self::never())->method('send');

        return self::stoppedRenames(OwedSidecarMovesFactory::repository(), updates: $updates, now: $now, titleFolderMoves: $this->stopped($folders, $transaction))->finish(7, dueOnly: true);
    }

    private function stopped(?StoppedRenameFolders $folders = null, ?MediaWriteTransaction $transaction = null): StoppedTitleFolderMoves
    {
        $logger = new SpyLogger();
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method(self::anything());

        return new StoppedTitleFolderMoves(
            $this->moves,
            $folders ?? self::stoppedFolders(),
            new MovedTitleFolder(new MediaLocationMoveRepository($this->main, $logger, $this->factory), $transaction ?? $this->transaction, self::createStub(RemoteRenameWait::class), $broadcaster, new ResultHandler($logger), $logger),
            new ResultHandler($logger),
            $logger,
        );
    }
}
