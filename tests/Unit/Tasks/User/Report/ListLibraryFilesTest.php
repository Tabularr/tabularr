<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Report;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Library\History\LibraryHistoryRepository;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Report\ListLibraryFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * List Library File History reads the history over the current schema and settles every path it
 * provides as the library file the history names, a removed one with when and why it went.
 */
#[AllowMockObjectsWithoutExpectations]
final class ListLibraryFilesTest extends TestCase
{
    private SqliteConnection $db;
    private LibraryHistoryRepository $history;
    private int $library;
    private int $workFolder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->history = new LibraryHistoryRepository($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
        $this->library = $this->library('Movies', 'library');
        $this->workFolder = $this->library('detect', 'work_folder');
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A run that sets no listing lists current and removed files, and a file still in the
     * library reads Current, the word Files to List uses for it.
     */
    public function testARunListsCurrentAndRemovedFilesByDefaultAndCallsAFileStillThereCurrent(): void
    {
        $definition = (new TaskRegistry())->forClass(ListLibraryFiles::class);

        self::assertNotNull($definition);
        self::assertSame(ListLibraryFiles::FILES_BOTH, $definition->getDefaultOptions()[ListLibraryFiles::OPTION_LISTING] ?? null);
        $words = $definition->toArray()['result_words'] ?? null;
        self::assertIsArray($words);
        self::assertSame('Current', $words['not_match'] ?? null);
        $description = null;
        foreach ($definition->getOptionsSchema() as $field) {
            if (is_array($field) && ($field['key'] ?? '') === ListLibraryFiles::OPTION_LISTING) {
                $description = Cast::toString($field['description'] ?? '');
            }
        }
        self::assertIsString($description);
        self::assertStringNotContainsString('Here', $description);
    }

    public function testRemovedFilesListEveryRemovalInPathOrder(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '');

        self::assertSame(['/movies/Gone/Gone.mkv', '/movies/Lost/Lost.mkv', '/movies/Twice/Twice.mkv'], $this->provide($task));
    }

    public function testRemovedFilesAfterADayLeaveOutWhatWentThatDayOrBefore(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '2026-10-05');

        self::assertSame(['/movies/Gone/Gone.mkv', '/movies/Twice/Twice.mkv'], $this->provide($task));
    }

    public function testCurrentFilesListOnlyWhatIsHereUnderItsLiveId(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_CURRENT, '2026-01-01');

        self::assertSame(['/movies/Kept/Kept.mkv', '/movies/Replaced/Replaced.mkv'], $this->provide($task));
        self::assertSame($this->ids['replaced-live'], $task->settledFile('/movies/Replaced/Replaced.mkv')?->mediaFileId);
        self::assertSame([], $task->settledFile('/movies/Kept/Kept.mkv')->values ?? null);
        self::assertFalse($this->matched($task->settledOutcome('/movies/Kept/Kept.mkv')));
    }

    public function testCurrentAndRemovedOnADayListTheLibraryAsItWasThen(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_BOTH, '2026-10-05');

        self::assertSame([
            '/movies/Gone/Gone.mkv',
            '/movies/Kept/Kept.mkv',
            '/movies/Replaced/Replaced.mkv',
            '/movies/Twice/Twice.mkv',
        ], $this->provide($task), 'Lost went before the end of that day.');
        self::assertTrue($this->matched($task->settledOutcome('/movies/Gone/Gone.mkv')), 'Gone was here that day and has gone since.');
        self::assertFalse($this->matched($task->settledOutcome('/movies/Kept/Kept.mkv')));
        self::assertSame($this->ids['twice-older'], $task->settledFile('/movies/Twice/Twice.mkv')?->mediaFileId, 'The copy present that day is listed.');
    }

    public function testCurrentAndRemovedWithNoDateListEveryFileAndEveryRemoval(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_BOTH, '');

        self::assertSame([
            '/movies/Gone/Gone.mkv',
            '/movies/Kept/Kept.mkv',
            '/movies/Lost/Lost.mkv',
            '/movies/Replaced/Replaced.mkv',
            '/movies/Twice/Twice.mkv',
        ], $this->provide($task));
        self::assertTrue($this->matched($task->settledOutcome('/movies/Gone/Gone.mkv')));
    }

    public function testARemovedFileKeepsItsOwnIdAndSaysWhenAndWhyItWent(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '');
        $this->provide($task);

        $gone = $task->settledFile('/movies/Gone/Gone.mkv');
        self::assertNotNull($gone);
        self::assertSame($this->ids['gone'], $gone->mediaFileId);
        self::assertSame([
            ListLibraryFiles::RESULT_REMOVED => '2026-10-20 04:00',
            ListLibraryFiles::RESULT_WHY     => 'Trashed by Move to Trash, still in the trash',
        ], $gone->values);

        $lost = $task->settledFile('/movies/Lost/Lost.mkv');
        self::assertNotNull($lost);
        self::assertSame('Gone from disk', $lost->values[ListLibraryFiles::RESULT_WHY] ?? null);

        $outcome = $task->settledOutcome('/movies/Gone/Gone.mkv');
        self::assertNotNull($outcome);
        self::assertFalse($outcome->writeRunHistory);
        self::assertSame('Removed 2026-10-20 04:00. Trashed by Move to Trash, still in the trash.', $outcome->report?->summary);
    }

    public function testAPathTwoRemovedFilesShareIsListedOnceAsTheNewer(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '');
        $this->provide($task);

        self::assertSame($this->ids['twice-newer'], $task->settledFile('/movies/Twice/Twice.mkv')?->mediaFileId);
    }

    public function testAFolderScopeListsOnlyWhatIsUnderIt(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_BOTH, '', ['/movies/Lost']);

        self::assertSame(['/movies/Lost/Lost.mkv'], $this->provide($task));
    }

    public function testAFolderGoneFromDiskArrivingAsAFileStillListsWhatWasUnderIt(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '', [], ['/movies/Gone', '/movies/Lost/Lost.mkv']);

        self::assertSame(['/movies/Gone/Gone.mkv', '/movies/Lost/Lost.mkv'], $this->provide($task));
    }

    public function testARunOverEveryLibraryListsTheFilesOfARemovedLibraryToo(): void
    {
        $this->db->exec("INSERT INTO libraries (name, kind, deleted_at) VALUES ('Old', 'library', '2026-11-07 17:14:15')");
        $old = $this->db->lastInsertRowID();
        $this->file('old', '/old/Old/Old.mkv', $old, '2026-09-01 00:00:00', '2026-11-07 17:14:15', 'library_deleted');
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '', ['/movies'], [], runAll: true);

        self::assertContains('/old/Old/Old.mkv', $this->provide($task), 'A run over every library ignores the roots it was handed.');
    }

    public function testIncludeRemovedLibrariesAddsTheirFilesToTheChosenFolders(): void
    {
        $this->seedRemovedLibraries();

        self::assertSame(['/movies/Lost/Lost.mkv'], $this->provide($this->task(ListLibraryFiles::FILES_REMOVED, '', ['/movies/Lost'])), 'Off, the folder alone.');
        self::assertSame(
            ['/movies/Lost/Lost.mkv', '/old/Old/Old.mkv', '/shelf/Shelved/Shelved.mkv'],
            $this->provide($this->task(ListLibraryFiles::FILES_REMOVED, '', ['/movies/Lost'], removedLibraries: true)),
        );
    }

    public function testIncludeRemovedLibrariesListsTheRemovedLibraryAsItWasOnADay(): void
    {
        $this->seedRemovedLibraries();
        $task = $this->task(ListLibraryFiles::FILES_BOTH, '2026-10-15', ['/movies/Kept'], removedLibraries: true);

        self::assertSame(['/movies/Kept/Kept.mkv', '/old/Old/Old.mkv', '/shelf/Shelved/Shelved.mkv'], $this->provide($task));
        self::assertTrue(self::matched($task->settledOutcome('/old/Old/Old.mkv')), 'A file of the removed library is listed Removed.');
        self::assertSame([], $this->provide($this->task(ListLibraryFiles::FILES_CURRENT, '', ['/nowhere'], removedLibraries: true)), 'A removed library holds no current file.');
    }

    public function testTheDateEndsOnItsLastSecondAsTheExportReadsIt(): void
    {
        // Midnight after October 15 in New York is 04:00 UTC.
        $this->file('next-day', '/movies/NextDay/NextDay.mkv', $this->library, '2026-10-16 04:00:00', null, null);
        $this->file('at-midnight', '/movies/Midnight/Midnight.mkv', $this->library, '2026-09-01 00:00:00', '2026-10-16 04:00:00', 'missing');

        self::assertNotContains('/movies/NextDay/NextDay.mkv', $this->provide($this->task(ListLibraryFiles::FILES_BOTH, '2026-10-15')), 'A file indexed at the next midnight was not there on the day.');
        self::assertContains('/movies/Midnight/Midnight.mkv', $this->provide($this->task(ListLibraryFiles::FILES_REMOVED, '2026-10-15')), 'A removal at the next midnight happened after the day.');
    }

    public function testAPathTheHistoryDidNotListIsNotSettled(): void
    {
        $task = $this->task(ListLibraryFiles::FILES_REMOVED, '');
        $this->provide($task);

        self::assertNull($task->settledOutcome('/movies/Kept/Kept.mkv'));
        self::assertNull($task->settledFile('/movies/Kept/Kept.mkv'));
        self::assertNotNull($task->settledFile('/movies/Gone/Gone.mkv'), 'A lookup out of order still finds the path.');
    }

    /** @var array<string, int> */
    private array $ids = [];

    private int $titles = 0;

    /**
     * Kept stays. Replaced was replaced in place, so its live copy has a newer id. Lost went
     * missing on October 3. Gone was trashed by a task on October 20. Twice is two removed
     * items at one path, the newer gone on October 25. The work folder's file is never listed.
     */
    private function seed(): void
    {
        $this->file('kept', '/movies/Kept/Kept.mkv', $this->library, '2026-09-01 00:00:00', null, null);
        $replaced = $this->item();
        $this->file('replaced-old', '/movies/Replaced/Replaced.mkv', $this->library, '2026-09-01 00:00:00', '2026-10-01 00:00:00', 'processed', $replaced);
        $this->file('replaced-live', '/movies/Replaced/Replaced.mkv', $this->library, '2026-10-01 00:00:00', null, null, $replaced);
        $this->file('lost', '/movies/Lost/Lost.mkv', $this->library, '2026-09-01 00:00:00', '2026-10-03 12:00:00', 'missing');
        $this->file('gone', '/movies/Gone/Gone.mkv', $this->library, '2026-09-01 00:00:00', '2026-10-20 08:00:00', 'trashed');
        $gone = $this->ids['gone'];
        $renameFiles = (new TaskRegistry())->keyFor(MoveToTrash::class);
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trashed_reason, task_key) VALUES ($gone, '/trash/Gone.mkv', 'trashed', '$renameFiles')");
        $this->file('twice-older', '/movies/Twice/Twice.mkv', $this->library, '2026-09-01 00:00:00', '2026-10-24 00:00:00', 'missing');
        $this->file('twice-newer', '/movies/Twice/Twice.mkv', $this->library, '2026-10-24 00:00:00', '2026-10-25 00:00:00', 'missing');
        $this->file('work', '/work/Work.mkv', $this->workFolder, '2026-09-01 00:00:00', '2026-10-21 00:00:00', 'missing');
    }

    /**
     * Old is a library removed from the app on November 7. Shelved sat in a folder removed
     * from the movies library on November 1.
     */
    private function seedRemovedLibraries(): void
    {
        $this->db->exec("INSERT INTO libraries (name, kind, deleted_at) VALUES ('Old', 'library', '2026-11-07 17:14:15')");
        $old = $this->db->lastInsertRowID();
        $this->file('old', '/old/Old/Old.mkv', $old, '2026-09-01 00:00:00', '2026-11-07 17:14:15', 'library_deleted');
        $this->file('shelved', '/shelf/Shelved/Shelved.mkv', $this->library, '2026-09-01 00:00:00', '2026-11-01 00:00:00', 'library_path_deleted');
    }

    /**
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function task(string $listing, string $date, array $directories = [], array $files = [], bool $runAll = false, bool $removedLibraries = false): ListLibraryFiles
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('isRunAll')->willReturn($runAll);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('settingString')->willReturnMap([
            ['general.date_format', 'Y-m-d'],
            ['general.timezone', 'America/New_York'],
        ]);
        $options = new TaskRunOptions();
        $options->initialize([
            ListLibraryFiles::OPTION_LISTING           => $listing,
            ListLibraryFiles::OPTION_DATE              => $date,
            ListLibraryFiles::OPTION_REMOVED_LIBRARIES => $removedLibraries,
        ]);
        $logger = self::createStub(LoggerInterface::class);

        return new ListLibraryFiles(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->history,
            $options,
            new TaskRegistry(),
            new DateFormatterFactory($config, new AutomaticSettings()),
        );
    }

    /** @return list<string> */
    private function provide(ListLibraryFiles $task): array
    {
        return array_values($task->provideFiles(self::createStub(BatchProgressListener::class), null));
    }

    private static function matched(?ProcessOutcome $outcome): bool
    {
        self::assertNotNull($outcome);

        return $outcome->matched;
    }

    private function library(string $name, string $kind): int
    {
        $this->db->exec("INSERT INTO libraries (name, kind) VALUES ('$name', '$kind')");

        return $this->db->lastInsertRowID();
    }

    private function item(): int
    {
        $stmt = $this->db->prepare("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('T', :path, 'movie', '2026-08-13', '2026-08-13')");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', '/titles/' . ++$this->titles, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $titleId = $this->db->lastInsertRowID();
        $this->db->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($titleId, 'media', '2026-08-13', '2026-08-13')");

        return $this->db->lastInsertRowID();
    }

    private function file(string $name, string $path, int $libraryId, string $createdAt, ?string $deletedAt, ?string $reason, ?int $itemId = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :library, :path, :filename, :extension, 10, 1790000000, :created_at, :deleted_at, :reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId ?? $this->item(), SQLITE3_INTEGER);
        $stmt->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':filename', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':extension', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':created_at', $createdAt, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $this->ids[$name] = $this->db->lastInsertRowID();
    }

    /** Current Files is a choice of Files to List, so the removed libraries option names it as one. */
    public function testIncludeRemovedLibrariesNamesTheChoiceItAddsNothingTo(): void
    {
        $definition = (new \App\Tasks\Execution\TaskRegistry())->get(\Tests\Support\Tasks\TaskKeys::of(ListLibraryFiles::class));
        self::assertNotNull($definition);
        $fields = array_column($definition->getOptionsSchema(), null, 'key');
        self::assertIsArray($fields[ListLibraryFiles::OPTION_REMOVED_LIBRARIES]);
        self::assertStringContainsString(
            'When Files to List is Current Files, it adds nothing',
            \App\Core\Utils\Cast::toString($fields[ListLibraryFiles::OPTION_REMOVED_LIBRARIES]['description']),
        );
    }
}
