<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TrashCopyAdopter;
use App\Library\Files\TrashCopyRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * Adoption records a copy only the events name, once, when it has one exact path and is on disk.
 * It reads the event JSON as stored, so these tests write events the way a task run writes them.
 */
final class TrashCopyAdopterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $trashDir;
    /** @var array<string, string> */
    private array $settings = [];

    protected function setUp(): void
    {
        $this->trashDir = PathNormalizer::normalize($this->createTemporaryDirectory('trash-adopt'));
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
            CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT);
            CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT);
            CREATE TABLE media_file_events (
                id INTEGER PRIMARY KEY, media_file_id INTEGER, job_id INTEGER, task_key TEXT, details_json TEXT, created_at TEXT
            );
            INSERT INTO media_files VALUES (5, '/tv/Show/a.mkv');
            INSERT INTO libraries VALUES (1, NULL);
            INSERT INTO library_paths VALUES (1, 1, '/tv', NULL);
            INSERT INTO jobs VALUES (9, 'job-key');
            SQL);
        $this->db->exec(CurrentSchema::mediaFileTrashEntriesDdl());
        $this->db->exec(CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(CurrentSchema::stagedOutputRejectionsDdl());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testACopyOnlyAnEventNamesIsRecordedWithTheEventsRunDateAndSize(): void
    {
        $this->onDisk('ConvertVtt/Show/a.en.ORIGINAL.srt', 'twelve bytes');
        $this->event(1, [['role' => 'extracted_subtitle', 'filename' => 'ConvertVtt/Show/a.en.ORIGINAL.srt', 'track' => 2]]);

        $counts = $this->adopter()->run()->getValue();

        self::assertSame(['adopted' => 1, 'recorded' => 0, 'unnamed' => 0, 'missing' => 0, 'unreachable' => 0], $counts);
        self::assertSame(
            [5, '/tv/Show/a.mkv', '/tv', 9, 'job-key', 'extracted_subtitle', $this->trashDir . '/ConvertVtt/Show/a.en.ORIGINAL.srt', null, 2, 12, '2026-08-25 10:00:00'],
            $this->copyRow(),
        );
        self::assertSame('1', $this->settings[TrashCopyAdopter::DONE_SETTING]);
    }

    public function testEachKindOfEntryIsCountedAsWhatItIs(): void
    {
        $this->onDisk('Task/recorded.mkv.trashed', 'x');
        $this->onDisk('Task/ledgered.srt', 'x');
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (5, '{$this->trashDir}/Task/recorded.mkv.trashed')");
        $this->event(1, [
            ['role' => 'original', 'filename' => 'Task/recorded.mkv.trashed'],
            ['role' => 'extracted_subtitle', 'filename' => 'bare-name.srt'],
            ['role' => 'extracted_subtitle', 'filename' => 'Task/gone.srt'],
            ['role' => 'extracted_subtitle', 'filename' => '   '],
            'not an entry',
            ['role' => 'extracted_subtitle', 'filename' => 'Task/ledgered.srt'],
            ['role' => 'extracted_subtitle', 'filename' => 'Task/ledgered.srt'],
        ]);

        $counts = $this->adopter()->run()->getValue();

        self::assertSame(['adopted' => 1, 'recorded' => 2, 'unnamed' => 3, 'missing' => 1, 'unreachable' => 0], $counts);
    }

    public function testAnOlderSidecarBackupTakesTheEventsFileAsItsPath(): void
    {
        $this->onDisk('Task/a.en.ORIGINAL.srt', 'x');
        $this->onDisk('Task/b.en.ORIGINAL.srt', 'x');
        $this->onDisk('Task/c.en.ORIGINAL.srt', 'x');
        $this->event(1, [
            ['role' => 'original_subtitle', 'filename' => 'Task/a.en.ORIGINAL.srt'],
            ['role' => 'original_subtitle', 'filename' => 'Task/b.en.ORIGINAL.srt', 'track' => 3],
            ['role' => 'original_subtitle', 'filename' => 'Task/c.en.ORIGINAL.srt', 'original_path' => '/tv/Show/recorded.srt'],
        ]);

        self::assertSame(3, $this->adopter()->run()->getValue()['adopted']);

        self::assertSame(
            ['/tv/Show/a.mkv', null, '/tv/Show/recorded.srt'],
            array_map(fn(string $name): mixed => $this->db->querySingle(
                "SELECT original_path FROM task_trash_copies WHERE trash_path LIKE '%/{$name}.en.ORIGINAL.srt'",
            ), ['a', 'b', 'c']),
        );
    }

    public function testAPurgedFilesEventStillAdoptsItsCopy(): void
    {
        $this->onDisk('Task/x.srt', 'x');
        $this->event(1, [['role' => 'cleaned_subtitle', 'filename' => 'Task/x.srt']], fileId: 404);

        self::assertSame(1, $this->adopter()->run()->getValue()['adopted']);
        self::assertSame(404, $this->db->querySingle('SELECT media_file_id FROM task_trash_copies'));
    }

    public function testAnUnreachableRootLeavesThePassOwed(): void
    {
        $this->event(1, [['role' => 'extracted_subtitle', 'filename' => '/elsewhere/.trash/Task/x.srt']]);

        $counts = $this->adopter()->run()->getValue();

        self::assertSame(1, $counts['unreachable']);
        self::assertArrayNotHasKey(TrashCopyAdopter::DONE_SETTING, $this->settings);
    }

    public function testAFinishedPassDoesNotRunAgain(): void
    {
        $this->onDisk('Task/x.srt', 'x');
        $this->settings[TrashCopyAdopter::DONE_SETTING] = '1';
        $this->event(1, [['role' => 'extracted_subtitle', 'filename' => 'Task/x.srt']]);

        self::assertSame(0, $this->adopter()->run()->getValue()['adopted']);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
    }

    public function testASecondPassFindsTheFirstPassesRows(): void
    {
        $this->onDisk('Task/x.srt', 'x');
        $this->event(1, [['role' => 'extracted_subtitle', 'filename' => 'Task/x.srt']]);
        self::assertSame(1, $this->adopter()->run()->getValue()['adopted']);
        unset($this->settings[TrashCopyAdopter::DONE_SETTING]);

        $counts = $this->adopter()->run()->getValue();

        self::assertSame([0, 1], [$counts['adopted'], $counts['recorded']]);
    }

    public function testEventsPastOneReadAreWalked(): void
    {
        for ($i = 1; $i <= 501; $i++) {
            $this->event($i, [['role' => 'extracted_subtitle', 'filename' => 'bare-' . $i . '.srt']]);
        }

        self::assertSame(501, $this->adopter()->run()->getValue()['unnamed']);
    }

    private function onDisk(string $relative, string $content): void
    {
        $path = $this->trashDir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }

    /** @param list<mixed> $entries */
    private function event(int $id, array $entries, int $fileId = 5): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_file_events VALUES (:id, :file, 9, :task, :details, :at)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':file', $fileId, SQLITE3_INTEGER);
        $stmt->bindValue(':task', 'event-key', SQLITE3_TEXT);
        $stmt->bindValue(':details', json_encode(['trash_files' => $entries, 'summary' => 'Ran'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $stmt->bindValue(':at', '2026-08-25 10:00:00', SQLITE3_TEXT);
        $stmt->execute();
    }

    /** @return list<mixed> */
    private function copyRow(): array
    {
        $result = $this->db->query(
            'SELECT media_file_id, source_path, library_root, job_id, task_key, role, trash_path, original_path, track, file_size, created_at FROM task_trash_copies',
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertIsArray($row);

        return array_values($row);
    }

    private function adopter(): TrashCopyAdopter
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $locations = TrashLocationsFactory::forConfig($config);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(fn(string $key): Result => Result::successWithArray(
            isset($this->settings[$key]) ? ['key' => $key, 'value' => true] : [],
        ));
        $settings->method('upsertRaw')->willReturnCallback(function (string $key, string $value): Result {
            $this->settings[$key] = $value;

            return Result::success();
        });

        return new TrashCopyAdopter(
            $main,
            new SqliteRunnerFactory(),
            new TrashCopyRepository($main, new SqliteRunnerFactory(), $locations, $logger),
            $locations,
            $settings,
            new ResultHandler($logger),
            $logger,
        );
    }
}
