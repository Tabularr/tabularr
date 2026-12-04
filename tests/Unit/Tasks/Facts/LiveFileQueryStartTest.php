<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Library\Files\SearchQueryValidator;
use App\Tasks\Facts\LiveFileQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * Runs the start offset conditions of LiveFileQuery against an in-memory library and asserts
 * which files they keep. A file they drop is one the offset tasks never check, so each keep
 * rule is pinned.
 */
final class LiveFileQueryStartTest extends TestCase
{
    private \SQLite3 $database;

    protected function setUp(): void
    {
        $this->database = new \SQLite3(':memory:');
        $this->database->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT)');
        $this->database->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');
        $this->database->exec('CREATE TABLE mediainfo_audio_tracks (media_file_id INTEGER, delay REAL)');
        $this->database->exec('CREATE TABLE mediainfo_video_tracks (media_file_id INTEGER, delay REAL)');
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    /** A delay rounded half a millisecond under the start is kept, and the millisecond under it is not. */
    public function testAnAudioDelayAtTheStartOrWithinTheMarginIsKept(): void
    {
        $this->file(1, '/lib/at.mkv', audio: [0.1], video: [0.0]);
        $this->file(2, '/lib/within-margin.mkv', audio: [0.0995], video: [0.0]);
        $this->file(3, '/lib/under.mkv', audio: [0.099], video: [0.0]);
        $this->file(4, '/lib/zero.mkv', audio: [0.0], video: [0.0]);
        $this->file(5, '/lib/over.mkv', audio: [0.0, 2.5], video: [0.0]);

        self::assertSame(
            ['/lib/at.mkv', '/lib/over.mkv', '/lib/within-margin.mkv'],
            $this->paths($this->audio(0.1)),
        );
    }

    /** A start of 0 keeps any delay over 0, and the margin never turns a zero delay into a start. */
    public function testAStartOfZeroKeepsEveryDelayOverZero(): void
    {
        $this->file(1, '/lib/one-ms.mkv', audio: [0.001], video: [0.0]);
        $this->file(2, '/lib/zero.mkv', audio: [0.0], video: [0.0]);

        self::assertSame(['/lib/one-ms.mkv'], $this->paths($this->audio(0.0)));
    }

    /** MediaInfo reports no delay for an MP3's audio, so only a video's unknown delay is kept. */
    public function testAnUnknownAudioDelayIsKeptOnlyInAVideo(): void
    {
        $this->file(1, '/lib/video.mkv', audio: [null], video: [0.0]);
        $this->file(2, '/lib/song.mp3', audio: [null], video: []);
        $this->file(3, '/lib/late-song.mp3', audio: [0.05], video: []);

        self::assertSame(
            ['/lib/late-song.mp3', '/lib/video.mkv'],
            $this->paths($this->audio(0.0)),
        );
    }

    public function testTheVideoQueryReadsTheVideoDelayAlone(): void
    {
        $this->file(1, '/lib/late-video.mkv', audio: [0.0], video: [0.1]);
        $this->file(2, '/lib/unknown-video.mkv', audio: [0.0], video: [null]);
        $this->file(3, '/lib/late-audio.mkv', audio: [0.5], video: [0.042]);

        self::assertSame(
            ['/lib/late-video.mkv', '/lib/unknown-video.mkv'],
            $this->paths($this->video(0.1)),
        );
    }

    public function testARemovedFileIsNeverKept(): void
    {
        $this->file(1, '/lib/removed.mkv', audio: [0.5], video: [0.5], deleted: '2026-11-01 00:00:00');

        self::assertSame([], $this->paths($this->audio(0.0)));
        self::assertSame([], $this->paths($this->video(0.0)));
    }

    public function testTheRunsFoldersScopeTheQuery(): void
    {
        $this->file(1, '/lib/a/late.mkv', audio: [0.5], video: [0.0]);
        $this->file(2, '/lib/b/late.mkv', audio: [0.5], video: [0.0]);
        $query = $this->audio(0.1, ['directories' => ['/lib/a']]);

        self::assertStringContainsString('INDEXED BY', $query->sql);
        self::assertSame(['/lib/a/late.mkv'], $this->paths($query));
    }

    public function testTheQueryPassesTheSearchQueryValidator(): void
    {
        $query = $this->video(0.1, ['directories' => ['/lib']]);

        self::assertTrue(SearchQueryValidator::validate($query->sql)->isSuccess());
    }

    /** @param array<string, mixed> $run */
    private function audio(float $start, array $run = []): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        $query = LiveFileQueryFactory::create($run);

        return $query->select($query->audioMayStartAt($start, $allocator), $allocator);
    }

    /** @param array<string, mixed> $run */
    private function video(float $start, array $run = []): BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        $query = LiveFileQueryFactory::create($run);

        return $query->select($query->videoMayStartAt($start, $allocator), $allocator);
    }

    /**
     * @param list<float|null> $audio
     * @param list<float|null> $video
     */
    private function file(int $id, string $path, array $audio, array $video, ?string $deleted = null): void
    {
        $file = $this->database->prepare('INSERT INTO media_files VALUES (:id, :path, :deleted)');
        self::assertInstanceOf(\SQLite3Stmt::class, $file);
        $file->bindValue(':id', $id, SQLITE3_INTEGER);
        $file->bindValue(':path', $path);
        $file->bindValue(':deleted', $deleted);
        $file->execute();
        foreach (['mediainfo_audio_tracks' => $audio, 'mediainfo_video_tracks' => $video] as $table => $delays) {
            foreach ($delays as $delay) {
                $track = $this->database->prepare("INSERT INTO {$table} VALUES (:id, :delay)");
                self::assertInstanceOf(\SQLite3Stmt::class, $track);
                $track->bindValue(':id', $id, SQLITE3_INTEGER);
                $track->bindValue(':delay', $delay, $delay === null ? SQLITE3_NULL : SQLITE3_FLOAT);
                $track->execute();
            }
        }
    }

    /** @return list<string> */
    private function paths(BuiltQuery $query): array
    {
        $statement = $this->database->prepare($query->sql);
        self::assertInstanceOf(\SQLite3Stmt::class, $statement);
        foreach ($query->bindings as $key => [$value, $type]) {
            $statement->bindValue($key, $value, $type);
        }
        $result = $statement->execute();
        self::assertInstanceOf(\SQLite3Result::class, $result);
        $paths = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['file_path']);
            $paths[] = $row['file_path'];
        }

        return $paths;
    }
}
