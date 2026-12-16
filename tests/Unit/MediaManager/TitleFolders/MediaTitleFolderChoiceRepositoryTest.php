<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\TitleFolders;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** A kept folder name is found by its title's folder, replaced by a later mark and removed by Stop Keeping. */
final class MediaTitleFolderChoiceRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private MediaTitleFolderChoiceRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER)');
        $this->db->exec(CurrentSchema::mediaTitleFolderChoicesDdl());
        $this->db->exec('ALTER TABLE media_title_folder_choices ADD COLUMN reason ' . CurrentSchema::FOLDER_CHOICE_REASON);
        // The Title History a shortened name is recorded in, without its triggers, which read tables this schema leaves out.
        $this->db->exec(CurrentSchema::titleHistoryStatements()[0]);
        $this->db->exec("INSERT INTO media_titles VALUES (1, '/media/Series/Law Order SVU (1999) {tvdb-75692}'), (2, '/media/Series/Other')");
        $this->db->exec('INSERT INTO media_items VALUES (10, 1), (20, 2), (30, NULL)');
        $this->db->exec('INSERT INTO media_files VALUES (100, 10), (101, 10), (200, 20), (300, 30), (400, NULL)');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $this->repository = new MediaTitleFolderChoiceRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAMarkIsFoundByItsTitleFolderAndALaterMarkReplacesIt(): void
    {
        self::assertSucceeded($this->repository->keep(1, 'Law Order SVU (1999) {tvdb-75692}', 'tvdb-75692', '2026-11-13 10:00:00'));
        self::assertSucceeded($this->repository->keep(1, 'Law Order SVU (1999) {tvdb-75692}', 'tvdb-75693', '2026-11-13 11:00:00'));

        $keep = self::assertSucceeded($this->repository->findForTitlePath('/media/Series/Law Order SVU (1999) {tvdb-75692}'));

        self::assertEquals(new MediaTitleFolderChoice(1, 'Law Order SVU (1999) {tvdb-75692}', 'tvdb-75693', '2026-11-13 11:00:00'), $keep);
        self::assertNull(self::assertSucceeded($this->repository->findForTitlePath('/media/Series/Other')));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_title_folder_choices'));
    }

    /**
     * A folder Shorten Long Paths for Windows shortened is kept for that reason, found by its new
     * folder, and replaces a name the user kept before; a folder no title holds gets no mark.
     */
    public function testAShortenedFolderIsKeptWithItsReason(): void
    {
        self::assertSucceeded($this->repository->keep(2, 'Other', 'tvdb-2', '2026-12-05 09:00:00'));
        $this->db->exec("UPDATE media_titles SET title_path = '/media/Series/Oth... (2024)' WHERE id = 2");

        self::assertSucceeded($this->repository->keepGivenName('/media/Series/Oth... (2024)', 'Oth... (2024)', 'tvdb-2', MediaTitleFolderChoice::REASON_SHORTENED, '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->keepGivenName('/media/Series/Nowhere (2024)', 'Nowhere (2024)', 'tvdb-9', MediaTitleFolderChoice::REASON_SHORTENED, '2026-12-05 10:00:00'));

        $keep = self::assertSucceeded($this->repository->findForTitlePath('/media/Series/Oth... (2024)'));
        self::assertEquals(new MediaTitleFolderChoice(2, 'Oth... (2024)', 'tvdb-2', '2026-12-05 10:00:00', MediaTitleFolderChoice::REASON_SHORTENED), $keep);
        self::assertTrue($keep?->isShortened());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_title_folder_choices'));

        self::assertSucceeded($this->repository->keep(2, 'Oth... (2024)', 'tvdb-2', '2026-12-05 11:00:00'));
        self::assertFalse(self::assertSucceeded($this->repository->findForTitlePath('/media/Series/Oth... (2024)'))?->isShortened(), 'a name the user keeps later is kept for no reason of the task');
    }

    /** Taking back a shortened name removes only that mark, and leaves one a person gave since. */
    public function testForgettingAShortenedNameRemovesOnlyThatMark(): void
    {
        $this->db->exec("UPDATE media_titles SET title_path = '/media/Series/Other (2024)' WHERE id = 2");
        self::assertSucceeded($this->repository->keepGivenName('/media/Series/Other (2024)', 'Oth... (2024)', '', MediaTitleFolderChoice::REASON_SHORTENED, '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->keep(1, 'A', 'tvdb-1', '2026-11-13 10:00:00'));

        self::assertSame(1, self::assertSucceeded($this->repository->forgetGivenName('/media/Series/Other (2024)', 'Oth... (2024)', MediaTitleFolderChoice::REASON_SHORTENED)));
        self::assertSame(1, $this->db->querySingle('SELECT media_title_id FROM media_title_folder_choices'), 'the other title keeps its mark');

        self::assertSucceeded($this->repository->keep(2, 'Other (2024)', 'tvdb-2', '2026-12-05 11:00:00'));
        self::assertSame(0, self::assertSucceeded($this->repository->forgetGivenName('/media/Series/Other (2024)', 'Oth... (2024)', MediaTitleFolderChoice::REASON_SHORTENED)), 'a name a person kept since stays');
    }

    /** A name an option gave says which option, and taking one option's name back leaves a name another gave. */
    public function testANameAnOptionGaveSaysWhichOption(): void
    {
        foreach ([
            MediaTitleFolderChoice::REASON_CHARACTERS            => 'Replace Special Characters',
            MediaTitleFolderChoice::REASON_TITLE_LENGTH          => 'Shorten Long Titles',
            MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH => 'Replace Special Characters and Shorten Long Titles',
        ] as $reason => $options) {
            self::assertSucceeded($this->repository->keepGivenName('/media/Series/Other', 'Other', 'tvdb-2', $reason, '2026-12-15 10:00:00'));
            $keep = self::assertSucceeded($this->repository->findForTitlePath('/media/Series/Other'));
            self::assertSame($options, $keep?->givenByOptions());
            self::assertFalse($keep->isShortened());
        }
        self::assertSame(0, self::assertSucceeded($this->repository->forgetGivenName('/media/Series/Other', 'Other', MediaTitleFolderChoice::REASON_CHARACTERS)));
        self::assertSame(1, self::assertSucceeded($this->repository->forgetGivenName('/media/Series/Other', 'Other', MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH)));
    }

    public function testStopKeepingRemovesOnlyThatTitlesMark(): void
    {
        self::assertSucceeded($this->repository->keep(1, 'A', 'tvdb-1', '2026-11-13 10:00:00'));
        self::assertSucceeded($this->repository->keep(2, 'B', 'tvdb-2', '2026-11-13 10:00:00'));

        self::assertSucceeded($this->repository->forget(1));

        self::assertSame(2, $this->db->querySingle('SELECT media_title_id FROM media_title_folder_choices'));
    }

    public function testEachFileNamesItsTitleAndAFileWithNoneIsLeftOut(): void
    {
        self::assertSame([100 => 1, 101 => 1, 200 => 2], self::assertSucceeded($this->repository->titleIdsForFiles([100, 101, 200, 300, 400, 999, 100])));
        self::assertSame([], self::assertSucceeded($this->repository->titleIdsForFiles([])));
    }

    /** The years of a title are its own and each media manager's, once each, and a title at no folder has none. */
    public function testTheYearsOfATitleAreItsOwnAndItsManagers(): void
    {
        $this->db->exec('ALTER TABLE media_titles ADD COLUMN release_year INTEGER');
        $this->db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, year INTEGER)');
        $this->db->exec('UPDATE media_titles SET release_year = 1999 WHERE id = 1');
        $this->db->exec('INSERT INTO mediamanager_titles VALUES (1, 1, 1, 1999), (2, 1, 2, 2000), (3, 2, 1, NULL)');

        $years = self::assertSucceeded($this->repository->yearsOfTitleAt('/media/Series/Law Order SVU (1999) {tvdb-75692}'));
        sort($years);

        self::assertSame([1999, 2000], $years);
        self::assertSame([], self::assertSucceeded($this->repository->yearsOfTitleAt('/media/Series/Other')));
        self::assertSame([], self::assertSucceeded($this->repository->yearsOfTitleAt('/media/Series/Nowhere')));
    }
}
