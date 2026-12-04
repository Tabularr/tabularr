<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\MediaFileEventRepository;
use PHPUnit\Framework\TestCase;

final class MediaFileEventRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private MediaFileEventRepository $repo;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec(
            'CREATE TABLE media_file_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                new_media_file_id INTEGER,
                job_id INTEGER,
                task_key TEXT,
                kind TEXT NOT NULL,
                details_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        $this->repo = new MediaFileEventRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function insertEvent(int $mediaFileId, ?int $newId, string $type): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_file_events (media_file_id, new_media_file_id, kind)
             VALUES (:m, :n, :t)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':m', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':n', $newId, $newId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':t', $type, SQLITE3_TEXT);
        /** @var SqliteResultSet $r */
        $r = $stmt->execute();
        $r->finalize();
    }

    /**
     * A written sidecar is found only by its own event of its own run, with the path the run
     * recorded, and an event of another run, of another kind, or without a path finds nothing.
     */
    public function testAWrittenSidecarIsFoundOnlyByItsOwnRunsEvent(): void
    {
        $this->db->exec("INSERT INTO media_file_events (id, media_file_id, job_id, kind, details_json, created_at) VALUES
            (71, 4, 9, 'sidecar_written', '{\"detail\":\"tvshow.nfo\",\"path\":\"/tv/A/tvshow.nfo\"}', '2026-11-30 10:00:00'),
            (72, 4, 9, 'sidecar_written', '{\"detail\":\"mediainfo\"}', '2026-11-30 10:00:00'),
            (73, 4, 9, 'tag_added', '{\"detail\":\"x\",\"path\":\"/tv/A/x\"}', '2026-11-30 10:00:00')");

        $found = $this->repo->findWrittenSidecar(71, 9)->getValue();
        self::assertInstanceOf(\App\Library\Files\WrittenSidecar::class, $found);
        self::assertSame(['tvshow.nfo', '/tv/A/tvshow.nfo', '2026-11-30 10:00:00'], [$found->name, $found->path, $found->createdAt]);
        foreach ([[71, 8], [72, 9], [73, 9], [74, 9], [0, 9], [71, 0]] as [$event, $job]) {
            self::assertNull($this->repo->findWrittenSidecar($event, $job)->getValue(), 'event ' . $event . ' of run ' . $job);
        }
        self::assertSame(\App\Tasks\Batch\Results\MetadataChangeKind::SidecarWritten->value, MediaFileEventRepository::KIND_SIDECAR_WRITTEN);
    }

    /** The time and size the run read from the file right after it wrote it come back with the event, and an older event has none. */
    public function testAWrittenSidecarCarriesTheTimeAndSizeTheRunRead(): void
    {
        $this->db->exec("INSERT INTO media_file_events (id, media_file_id, job_id, kind, details_json, created_at) VALUES
            (81, 4, 9, 'sidecar_written', '{\"detail\":\"tvshow.nfo\",\"path\":\"/tv/A/tvshow.nfo\",\"written\":{\"mtime\":1764500000,\"size\":412}}', '2026-11-30 10:00:00'),
            (82, 4, 9, 'sidecar_written', '{\"detail\":\"tvshow.nfo\",\"path\":\"/tv/B/tvshow.nfo\"}', '2026-11-30 10:00:00')");

        $stamped = $this->repo->findWrittenSidecar(81, 9)->getValue();
        $older = $this->repo->findWrittenSidecar(82, 9)->getValue();

        self::assertInstanceOf(\App\Library\Files\WrittenSidecar::class, $stamped);
        self::assertEquals(new \App\Library\Files\WrittenStamp(1764500000, 412), $stamped->stamp);
        self::assertInstanceOf(\App\Library\Files\WrittenSidecar::class, $older);
        self::assertNull($older->stamp);
    }

    /** The split originals among a page of files, read in one query, and none for an empty page. */
    public function testSplitOriginalsNamesTheFilesThatWereSplit(): void
    {
        $this->insertEvent(4, null, MediaFileEventRepository::KIND_SPLIT);
        $this->insertEvent(4, null, MediaFileEventRepository::KIND_SPLIT);
        $this->insertEvent(5, 6, 'success');
        $this->insertEvent(9, null, MediaFileEventRepository::KIND_SPLIT);

        self::assertSame([4 => true, 9 => true], $this->repo->splitOriginals([4, 5, 9, 12])->getValue());
        self::assertSame([], $this->repo->splitOriginals([5, 12])->getValue());
        self::assertSame([], $this->repo->splitOriginals([])->getValue());
    }

    public function testReturnsNewestForwardReplacement(): void
    {
        $this->insertEvent(1, 2, 'success'); // 1 to 2
        $this->insertEvent(1, 3, 'success'); // then 1 to 3 (newer)

        $this->assertSame(3, $this->repo->findForwardReplacement(1)->getValue());
    }

    public function testInPlaceEditIsNotAForwardHop(): void
    {
        // new_media_file_id == media_file_id (in-place edit) must not count.
        $this->insertEvent(5, 5, 'changed');

        $this->assertNull($this->repo->findForwardReplacement(5)->getValue());
    }

    public function testTrashEventWithNullReplacementIsNotAForwardHop(): void
    {
        $this->insertEvent(8, null, 'trash');

        $this->assertNull($this->repo->findForwardReplacement(8)->getValue());
    }

    public function testNoEventReturnsNull(): void
    {
        $this->assertNull($this->repo->findForwardReplacement(999)->getValue());
    }

    public function testChainCanBeWalked(): void
    {
        // 1 to 2  to  3: walking forward from 1 lands on 2, then from 2 on 3.
        $this->insertEvent(1, 2, 'success');
        $this->insertEvent(2, 3, 'success');

        $this->assertSame(2, $this->repo->findForwardReplacement(1)->getValue());
        $this->assertSame(3, $this->repo->findForwardReplacement(2)->getValue());
        $this->assertNull($this->repo->findForwardReplacement(3)->getValue());
    }

    /** A replacement the database did not answer about is a failure, never "nothing replaced it". */
    public function testAFailedReplacementReadIsAFailureAndNotNoReplacement(): void
    {
        self::assertTrue($this->db->exec('ALTER TABLE media_file_events RENAME TO unreadable_events'));
        // The app's connections report a failed statement rather than throw.
        $this->db->enableExceptions(false);

        self::assertTrue($this->repo->findForwardReplacement(1)->isDatabaseFailure());
    }
}
