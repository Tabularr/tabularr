<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyTrack;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * The backup copy ledger stores each copy once with an absolute path, the source file's path
 * and its library root, and leaves out a copy the media ledger already records.
 */
final class TrashCopyRepositoryTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $trashDir;

    protected function setUp(): void
    {
        $this->trashDir = PathNormalizer::normalize($this->createTemporaryDirectory('trash-copies'));
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
            CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT);
            CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE media_file_trash_entries (media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE jobs (id INTEGER PRIMARY KEY);
            INSERT INTO media_files VALUES (5, '/tv/Show/a.mkv');
            INSERT INTO libraries VALUES (1, NULL);
            INSERT INTO library_paths VALUES (1, 1, '/tv', NULL);
            SQL);
        $this->db->exec(CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(CurrentSchema::stagedOutputRejectionsDdl());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testARunsEntriesAreRecordedOnceEachWithAbsolutePaths(): void
    {
        $ledgered = $this->trashDir . '/Task/Show/a.mkv.trashed';
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (5, '$ledgered')");
        $track = new TrashCopyTrack('eng', 'srt', true, false);
        $entries = [
            ['role' => 'extracted_subtitle', 'filename' => 'Task/Show/a.en.srt', 'track' => 2, 'original_path' => null, 'track_info' => $track->toArray()],
            ['role' => 'original', 'filename' => $ledgered, 'track' => null],
            ['role' => 'extracted_subtitle', 'filename' => 'Task/Show/a.en.srt', 'track' => 2],
            ['role' => 'cleaned_subtitle', 'filename' => 'Task/Show/a.en.clean.srt', 'track' => '3', 'original_path' => '/tv/Show/a.en.srt'],
            ['role' => 'blank', 'filename' => '   '],
            'not an entry',
        ];

        self::assertSame(2, self::assertSucceeded($this->repository()->record(5, 9, 'subtitles', '/ignored/a.mkv', $entries, '2026-11-05 10:00:00')));
        $copies = $this->repository()->createdBefore('2999-01-01 00:00:00')->getValue();
        self::assertSame([
            [5, '/tv/Show/a.mkv', '/tv', 9, 'subtitles', 'extracted_subtitle', $this->trashDir . '/Task/Show/a.en.srt', null, 2, $track->toJson()],
            [5, '/tv/Show/a.mkv', '/tv', 9, 'subtitles', 'cleaned_subtitle', $this->trashDir . '/Task/Show/a.en.clean.srt', '/tv/Show/a.en.srt', null, null],
        ], array_map(static fn(TrashCopy $copy): array => [
            $copy->mediaFileId, $copy->sourcePath, $copy->libraryRoot, $copy->jobId, $copy->taskKey, $copy->role,
            $copy->trashPath, $copy->originalPath, $copy->track, $copy->trackJson,
        ], $copies));
        self::assertSame(0, $this->repository()->record(5, 9, 'subtitles', '', $entries, '2026-11-05 10:00:00')->getValue(), 'A run recorded twice adds nothing.');
    }

    /** Each copy records the volume its folder is on when the run records it. */
    public function testEachCopyRecordsTheVolumeItsFolderIsOn(): void
    {
        mkdir($this->trashDir . '/Task', 0777, true);
        file_put_contents($this->trashDir . '/Task/b.srt', 'x');

        self::assertSucceeded($this->repository()->record(5, 9, 'task', '', [['role' => 'original_subtitle', 'filename' => 'Task/b.srt']], '2026-11-05 10:00:00'));

        self::assertSame((new VolumeIdentity())->of($this->trashDir . '/Task'), $this->db->querySingle('SELECT trash_volume FROM task_trash_copies'));
    }

    /** A file with no row keeps the path the run read, and a path under no library has no root. */
    public function testAFileWithNoRowKeepsTheRunsPath(): void
    {
        self::assertSucceeded($this->repository()->record(77, 9, 'task', 'D:\\Elsewhere\\b.mkv', [['role' => 'original_subtitle', 'filename' => 'Task/b.srt']], '2026-11-05 10:00:00'));

        $copy = $this->repository()->createdBefore('2999-01-01 00:00:00')->getValue()[0];

        self::assertSame(['D:/Elsewhere/b.mkv', null], [$copy->sourcePath, $copy->libraryRoot]);
        self::assertSame(0, $this->repository()->record(77, 9, 'task', '', [], '2026-11-05 10:00:00')->getValue());
    }

    public function testReadsByIdAgeAndOriginal(): void
    {
        $this->insert(1, 'original', 'old/a.mkv', '2026-01-01 00:00:00');
        $this->insert(1, 'original', 'new/a.mkv', '2026-03-01 00:00:00');
        $this->insert(1, 'extracted_subtitle', 'new/a.srt', 'not a date');

        $first = $this->repository()->find(1)->getValue();
        self::assertInstanceOf(TrashCopy::class, $first);
        self::assertSame('old/a.mkv', $first->trashPath);
        self::assertNull($this->repository()->find(99)->getValue());
        self::assertSame([1], array_map(static fn(TrashCopy $copy): int => $copy->id, $this->repository()->createdBefore('2026-02-01 00:00:00')->getValue()));
        self::assertSame('new/a.mkv', $this->repository()->originalCopyOf(1)->getValue());
        self::assertSame('', $this->repository()->originalCopyOf(2)->getValue());
    }

    /** Ids past one statement's bound-parameter limit are deleted in chunks. */
    public function testDeletesAcrossChunks(): void
    {
        for ($i = 1; $i <= 1201; $i++) {
            $this->insert($i, 'original_subtitle', 'Task/' . $i . '.srt', '2026-01-01 00:00:00');
        }

        self::assertSame(1200, $this->repository()->delete([...range(1, 1200), 1, 5000])->getValue());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
        self::assertSame(0, $this->repository()->delete([])->getValue());
    }

    /**
     * Deleting copies releases only the snapshots of the outputs those copies belonged to. A
     * Reject writes its snapshot before it moves the output into the trash, so a snapshot with
     * no copy yet belongs to a Reject still moving files, and an unrelated delete must leave it.
     */
    public function testADeleteReleasesOnlyTheSnapshotsOfItsOwnRejectedOutputs(): void
    {
        $this->db->exec('INSERT INTO jobs VALUES (1)');
        foreach ([7, 8] as $file) {
            $this->db->exec("INSERT INTO staged_output_rejections (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at, rejected_at)
                VALUES (1, 'task', {$file}, '/tv/{$file}.mkv', 1, 1, '[]', '2026-01-01 00:00:00', '2026-01-02 00:00:00')");
        }
        $this->insert(7, 'rejected', $this->trashDir . '/Task/7.REJECTED.mkv', '2026-01-02 00:00:00');
        $this->insert(9, 'original_subtitle', $this->trashDir . '/Task/9.srt', '2026-01-02 00:00:00');
        $id = fn(int $file): int => (int) $this->db->querySingle('SELECT id FROM task_trash_copies WHERE media_file_id = ' . $file);
        $snapshots = fn(): array => array_map(static fn(mixed $id): int => Cast::toInt($id), array_column($this->rows('SELECT media_file_id FROM staged_output_rejections ORDER BY media_file_id'), 'media_file_id'));

        self::assertSame(1, $this->repository()->delete([$id(9)])->getValue());
        self::assertSame([7, 8], $snapshots(), 'An unrelated copy releases no snapshot.');

        self::assertSame(1, $this->repository()->delete([$id(7)])->getValue());
        self::assertSame([8], $snapshots(), 'The last copy of an output releases its snapshot, and only its own.');
    }

    /**
     * A path R38 copied relative to the trash directory becomes the absolute path it names
     * under the directory configured now. A bare file name and an absolute path stay.
     */
    public function testRelativePathsAreRewrittenAbsolute(): void
    {
        $this->insert(1, 'original_subtitle', 'Task/Show/a.srt', '2026-01-01 00:00:00');
        $this->insert(2, 'original_subtitle', 'legacy.srt', '2026-01-01 00:00:00');
        $this->insert(3, 'original_subtitle', $this->trashDir . '/Task/c.srt', '2026-01-01 00:00:00');

        self::assertSame(0, $this->repository('')->absolutizeRecordedPaths()->getValue(), 'With no trash directory there is nothing to resolve against.');
        self::assertSame(1, $this->repository()->absolutizeRecordedPaths()->getValue());
        self::assertSame(0, $this->repository()->absolutizeRecordedPaths()->getValue());
        self::assertSame(
            [$this->trashDir . '/Task/Show/a.srt', 'legacy.srt', $this->trashDir . '/Task/c.srt'],
            array_map(static fn(TrashCopy $copy): string => $copy->trashPath, $this->repository()->createdBefore('2999-01-01 00:00:00')->getValue()),
        );
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function repository(?string $trashDir = null): TrashCopyRepository
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($trashDir ?? $this->trashDir);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new TrashCopyRepository($main, new SqliteRunnerFactory(), TrashLocationsFactory::forConfig($config), self::createStub(LoggerInterface::class));
    }

    private function insert(int $mediaFileId, string $role, string $path, string $createdAt): void
    {
        $stmt = $this->db->prepare("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
            VALUES (:file, '/tv/a.mkv', 1, 'task', :role, :path, :created)");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':file', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':role', $role, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':created', $createdAt, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
    }
}
