<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Presenters;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\Library\TitleHistory\TitleHistoryRepository;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\TitleHistoryPresenter;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Web/Presenters/TitleHistoryPresenter.php
 *
 * The Title History dialog's lines say what changed and who changed it, read from the rows the
 * triggers wrote. See docs/MEDIA_IDENTITY.md "Title History".
 */
final class TitleHistoryPresenterTest extends LibraryMutationDatabaseTest
{
    /**
     * A folder name Shorten Long Paths for Windows kept is Tabularr's, so its line says the task
     * shortened it rather than that the name was kept on purpose, which reads as a person's choice.
     */
    public function testAShortenedFolderNameSaysWhoShortenedIt(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A Long Name', 'movie', 'now', 'now')");
        $choices = new MediaTitleFolderChoiceRepository($this->main, $this->logger, new SqliteRunnerFactory());
        self::assertTrue($choices->keepGivenName('/m/A Long Name', 'A', '', MediaTitleFolderChoice::REASON_SHORTENED, '2026-12-14 10:00:00')->isSuccess());
        self::assertTrue($choices->keep(1, 'A Kept', '', '2026-12-14 10:00:00')->isSuccess());

        $model = $this->presenter()->model(1);

        self::assertTrue($model->isSuccess());
        self::assertSame(
            ['Folder name “A Kept” kept on purpose. By you', 'Folder name shortened to “A” by Shorten Long Paths for Windows, which keeps it. By Tabularr'],
            array_map(static fn(array $line): string => $line['sentence'] . ' ' . $line['who'], $model->getValue()['lines']),
        );
    }

    /** A folder name an option of a rename task gave names the option, so it does not read as a person's choice. */
    public function testAFolderNameAnOptionGaveNamesTheOption(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A ★', 'movie', 'now', 'now')");
        $choices = new MediaTitleFolderChoiceRepository($this->main, $this->logger, new SqliteRunnerFactory());
        self::assertTrue($choices->keepGivenName('/m/A ★', 'A _', '', MediaTitleFolderChoice::REASON_CHARACTERS, '2026-12-15 10:00:00')->isSuccess());

        $model = $this->presenter()->model(1);

        self::assertTrue($model->isSuccess());
        self::assertSame(
            ['Folder name “A _” given by Replace Special Characters, which keeps it. By Tabularr'],
            array_map(static fn(array $line): string => $line['sentence'] . ' ' . $line['who'], $model->getValue()['lines']),
        );
    }

    /**
     * A folder a library scan found already renamed or moved says the scan found it and opens that
     * run's log, and names the app that lists the title at the new folder when one does, so the
     * row claims nothing Tabularr did not do. A folder Tabularr moved itself still says Tabularr.
     */
    public function testAFolderAScanFoundMovedSaysTheScanFoundIt(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A (2005)', 'series', 'now', 'now')");
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (9, 'scan', 'completed', 'now')");
        $this->moveFolder(1, '/m/A (2005) {tvdb-1}', null);
        $this->moveFolder(1, '/n/A (2005) {tvdb-1}', TitleChangeCause::found(9, true));
        $this->moveFolder(1, '/o/A (2005) {tvdb-1}', TitleChangeCause::found(9));

        $registry = self::createStub(TaskRegistry::class);
        $registry->method('labelFor')->willReturn('Library Scan');
        $model = $this->presenter($registry)->model(1);

        self::assertTrue($model->isSuccess());
        self::assertSame(
            [
                ['Folder moved from “/n/A (2005) {tvdb-1}” to “/o/A (2005) {tvdb-1}”. Found by Library Scan', 9],
                ['Folder moved from “/m/A (2005) {tvdb-1}” to “/n/A (2005) {tvdb-1}”. Sonarr lists the title at this folder. Found by Library Scan', 9],
                ['Folder renamed from “A (2005)” to “A (2005) {tvdb-1}”. By Tabularr', 0],
            ],
            array_map(static fn(array $line): array => [$line['sentence'] . ' ' . $line['who'], $line['log']], $model->getValue()['lines']),
        );
    }

    /**
     * A merge a library scan made says the scan found the move and opens that run's log, and a
     * folder a task renamed names the task and opens its log, so every row a run wrote leads to the
     * run. Once the runs are deleted, the rows keep their words and open no log.
     */
    public function testAMergeAScanMadeAndAFolderATaskRenamedLeadToTheirRuns(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'A', '/music/10cc (UK)/A (1973)', 'album', 'now', 'now'), (2, 'A', '/music/10cc/A (1973)', 'album', 'now', 'now')");
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (9, 'scan', 'completed', 'now'), (12, 'sync_title_folder_name', 'completed', 'now')");
        $history = new TitleHistory($this->main, $this->logger, new SqliteRunnerFactory());
        $runner = (new SqliteRunnerFactory())->createStatementRunner($this->main->getDb(), $this->logger);
        self::assertTrue($history->record(TitleChangeCause::found(9), static fn(): Result => $runner->execute('UPDATE media_titles SET merged_into_id = 1 WHERE id = 2', [], 'merge'))->isSuccess());
        $this->moveFolder(1, '/music/10cc (UK)/A', TitleChangeCause::task(12));

        $registry = self::createStub(TaskRegistry::class);
        $registry->method('labelFor')->willReturnCallback(static fn(string $key): string => $key === 'scan' ? 'Library Scan' : 'Rename Title Folders to Match Media Manager');
        $lines = fn(): array => array_map(static fn(array $line): array => [$line['sentence'] . ' ' . $line['who'], $line['log']], $this->presenter($registry)->model(1)->getValue()['lines']);

        self::assertSame(
            [
                ['Folder renamed from “A (1973)” to “A”. By Rename Title Folders to Match Media Manager', 12],
                ['Merged with the title that was at “/music/10cc/A (1973)”, because every file it still had moved here. Found by Library Scan', 9],
            ],
            $lines(),
        );

        $this->exec('DELETE FROM jobs');

        self::assertSame(
            [
                ['Folder renamed from “A (1973)” to “A”. By Tabularr', 0],
                ['Merged with the title that was at “/music/10cc/A (1973)”, because every file it still had moved here. Found by Tabularr', 0],
            ],
            $lines(),
        );
    }

    private function moveFolder(int $titleId, string $folder, ?TitleChangeCause $cause): void
    {
        $runner = (new SqliteRunnerFactory())->createStatementRunner($this->main->getDb(), $this->logger);
        $move = static fn(): Result => $runner->execute(
            'UPDATE media_titles SET title_path = :path WHERE id = :id',
            [':path' => [$folder, SQLITE3_TEXT], ':id' => [$titleId, SQLITE3_INTEGER]],
            'move',
        );
        self::assertTrue(($cause === null ? $move() : (new TitleHistory($this->main, $this->logger, new SqliteRunnerFactory()))->record($cause, $move))->isSuccess());
    }

    private function presenter(?TaskRegistry $registry = null): TitleHistoryPresenter
    {
        return new TitleHistoryPresenter(
            new TitleHistoryRepository($this->main, $this->logger, new SqliteRunnerFactory()),
            $registry ?? self::createStub(TaskRegistry::class),
            self::createStub(DateFormatter::class),
            new ResultHandler($this->logger),
        );
    }
}
