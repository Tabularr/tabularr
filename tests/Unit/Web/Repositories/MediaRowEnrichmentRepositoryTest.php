<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use PHPUnit\Framework\TestCase;

/** The multi-track batch fetch of {@see MediaRowEnrichmentRepository}, one table per track kind. */
final class MediaRowEnrichmentRepositoryTest extends TestCase
{
    private function makeRepo(SqliteConnection $db): MediaRowEnrichmentRepository
    {
        $libraryDb = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $d) {}

            public function getDb(): SqliteConnection
            {
                return $this->d;
            }
        };

        return new MediaRowEnrichmentRepository(
            $libraryDb,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE mediainfo_audio_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                format TEXT
            )',
        );
        // The video table, because one of its columns holds a shared string id. Its format and its
        // extra fields tell a cover image from the video, which a video read leaves out.
        $db->exec(
            'CREATE TABLE mediainfo_video_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                format TEXT,
                encoded_library_settings_id INTEGER,
                extra_json TEXT,
                frame_count INTEGER
            )',
        );
        $db->exec('CREATE TABLE shared_strings (id INTEGER PRIMARY KEY, kind INTEGER NOT NULL, hash INTEGER NOT NULL, value TEXT NOT NULL)');

        return $db;
    }

    public function testFetchMultiTrackColumnsReturnsEmptyMapForFileWithNoTracks(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->makeRepo($db);

        $result = $repo->fetchMultiTrackColumns('audio', 'mediainfo_audio_tracks', ['format'], [1]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testFetchMultiTrackColumnsReturnsSingleTrackForFile(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (1, 0, 'AAC')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchMultiTrackColumns('audio', 'mediainfo_audio_tracks', ['format'], [1]);

        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(1, $rows[1]);
        self::assertSame('AAC', $rows[1][0]['format']);
    }

    public function testFetchMultiTrackColumnsOrdersTracksByStreamOrderThenId(): void
    {
        $db = $this->createInMemoryDb();
        // Insert out of order; stream_order should win, id breaks the NULL tie.
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (1, 2, 'DTS')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (1, NULL, 'FLAC')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (1, 0, 'AAC')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchMultiTrackColumns('audio', 'mediainfo_audio_tracks', ['format'], [1]);

        self::assertTrue($result->isSuccess());
        $formats = array_map(static fn(array $row): string => RowCast::string($row['format'] ?? null), $result->getValue()[1]);
        // AAC (stream_order 0), DTS (stream_order 2), FLAC (NULL stream_order falls back to id, which is largest)
        self::assertSame(['AAC', 'DTS', 'FLAC'], $formats);
    }

    /**
     * A shared string column projects the string, per track and in track order, and a
     * track without one still appears.
     */
    public function testFetchMultiTrackColumnsReadsASharedStringPerTrack(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES (9, 1, 0, 'crf=22.0')");
        $db->exec("INSERT INTO mediainfo_video_tracks (id, media_file_id, stream_order, format) VALUES (1, 1, 0, 'AVC')");
        $db->exec("INSERT INTO mediainfo_video_tracks (id, media_file_id, stream_order, format, encoded_library_settings_id) VALUES (2, 1, 1, 'HEVC', 9)");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchMultiTrackColumns('video', 'mediainfo_video_tracks', ['format', 'encoded_library_settings'], [1]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rows = $result->getValue()[1];
        self::assertCount(2, $rows);
        self::assertSame('AVC', $rows[0]['format']);
        self::assertNull($rows[0]['encoded_library_settings']);
        self::assertSame('HEVC', $rows[1]['format']);
        self::assertSame('crf=22.0', $rows[1]['encoded_library_settings']);
    }

    public function testFetchMultiTrackColumnsGroupsByFileWithoutCrossFileLeakage(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (1, 0, 'AAC')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (2, 0, 'Opus')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) VALUES (2, 1, 'DTS')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchMultiTrackColumns('audio', 'mediainfo_audio_tracks', ['format'], [1, 2, 3]);

        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(1, $rows[1]);
        self::assertCount(2, $rows[2]);
        self::assertArrayNotHasKey(3, $rows);
    }

    /** The ids go as one bound list, so a batch past SQLite's 32,766 placeholders reads whole. */
    public function testFetchMultiTrackColumnsReadsABatchPastThePlaceholderLimit(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 40000)
             INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, format) SELECT i, 0, 'AAC ' || i FROM n WHERE i % 2 = 0",
        );
        $repo = $this->makeRepo($db);

        $result = $repo->fetchMultiTrackColumns('audio', 'mediainfo_audio_tracks', ['format'], range(40000, 1));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rows = $result->getValue();
        self::assertCount(20000, $rows);
        self::assertSame(['AAC 2', 'AAC 40000'], [$rows[2][0]['format'], $rows[40000][0]['format']]);
        self::assertArrayNotHasKey(1, $rows);
    }

    /** An empty column or id scope needs no track table. */
    public function testEitherEmptyMultiTrackScopeSucceeds(): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $repo = new MediaRowEnrichmentRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
            foreach ([[[], [1]], [['format'], []]] as [$columns, $ids]) {
                $result = $repo->fetchMultiTrackColumns('video', 'mediainfo_video_tracks', $columns, $ids);
                self::assertTrue($result->isSuccess());
                self::assertSame([], $result->getValue());
            }
        } finally {
            $db->close();
        }
    }

}
