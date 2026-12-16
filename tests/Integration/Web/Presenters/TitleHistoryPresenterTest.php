<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Presenters;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ResultHandler;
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

    private function presenter(): TitleHistoryPresenter
    {
        return new TitleHistoryPresenter(
            new TitleHistoryRepository($this->main, $this->logger, new SqliteRunnerFactory()),
            self::createStub(TaskRegistry::class),
            self::createStub(DateFormatter::class),
            new ResultHandler($this->logger),
        );
    }
}
