<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\History;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaInfo\History\MediaInfoSnapshot;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaInfo\History\MediaInfoSnapshotStorage;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The snapshot repository against the fresh schema: what a capture keeps, the guard against
 * MediaInfo of other bytes, the round trip into a record, and the deletes.
 */
final class MediaInfoSnapshotRepositoryTest extends LibraryMutationDatabaseTest
{
    private MediaInfoSnapshotRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new MediaInfoSnapshotRepository($this->main, $this->factory, $this->logger);
    }

    public function testACaptureKeepsTheCuratedFieldsAndTheTrackLabelsAndReadsBackAsARecord(): void
    {
        $id = $this->seedVersion('/tv/Show/S01E01.mkv', 4_200_000_000, 1_760_000_000);
        $this->seedMediaInfo($id, 4_200_000_000, 1_760_000_000);

        $captured = $this->repository->capture($id, '2026-10-12 08:00:00');
        self::assertTrue($captured->isSuccess(), $captured->getMessage());
        self::assertTrue($captured->getValue());

        $found = $this->repository->find($id);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $snapshot = $found->getValue();
        self::assertInstanceOf(MediaInfoSnapshot::class, $snapshot);
        self::assertSame('2026-10-12 08:00:00', $snapshot->capturedAt);

        $record = $snapshot->record;
        self::assertNotNull($record->general);
        self::assertSame($id, $record->general->mediaFileId);
        self::assertSame('Matroska', $record->general->format);
        self::assertSame(1421.355, $record->general->duration);
        self::assertSame(4_200_000_000, $record->general->fileSize);
        self::assertSame('mkvmerge v80.0', $record->general->encodedApplication);
        self::assertSame(1, $record->general->menuCount);
        // A column outside the curated set reads as null, which is why a compare built on a
        // snapshot offers no "All fields".
        self::assertNull($record->general->encodedLibrary);
        self::assertNull($record->general->codecId);

        self::assertCount(1, $record->videoTracks);
        $video = $record->videoTracks[0];
        self::assertSame('HEVC', $video->format);
        self::assertSame(1920, $video->width);
        self::assertSame(10, $video->bitDepth);
        self::assertSame('BT.2020', $video->colourPrimaries);
        self::assertNull($video->chromaSubsampling);

        self::assertCount(2, $record->audioTracks);
        self::assertSame('Dolby Digital Plus', $record->audioTracks[0]->formatCommercialIfAny);
        self::assertSame('jpn', $record->audioTracks[0]->languageNormalized);
        self::assertTrue($record->audioTracks[0]->default);
        self::assertSame('Commentary', $record->audioTracks[1]->title);
        self::assertSame(1, $record->audioTracks[1]->streamKindOrder);

        self::assertCount(1, $record->textTracks);
        self::assertSame('HI', $record->textTracks[0]->serviceKind);
        self::assertTrue($record->textTracks[0]->forced);
        self::assertSame(812, $record->textTracks[0]->elementCount);
        self::assertNull($record->music);
    }

    public function testASnapshotStaysSmallBecauseItKeepsOnlyNonNullCuratedColumns(): void
    {
        $id = $this->seedVersion('/tv/Show/S01E02.mkv', 100, 200);
        $this->seedMediaInfo($id, 100, 200);
        self::assertTrue($this->repository->capture($id, '2026-10-12 08:00:00')->isSuccess());

        $json = $this->scalar('SELECT snapshot_json FROM media_file_snapshots WHERE media_file_id = ' . $id);
        $decoded = Json::decodeValue($json, $error);
        self::assertNull($error);
        self::assertIsArray($decoded);
        self::assertSame(['general', 'video', 'audio', 'text'], array_keys($decoded));
        self::assertStringNotContainsString('null', $json);
        self::assertStringNotContainsString('encoded_library', $json);
        self::assertLessThan(1200, strlen($json));
    }

    public function testAnAudioFileKeepsItsMusicTags(): void
    {
        $id = $this->seedVersion('/music/Artist/Album/01.flac', 100, 200);
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration) VALUES ($id, 200, 100, 'FLAC', 241.5)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, format, channels, sampling_rate) VALUES ($id, 0, 'FLAC', 2, 44100)");
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album, album_performer, performer, track_title, track_position, track_position_total, part_position, genre, original_year, composer)
                     VALUES ($id, 'Album', 'Artist', 'Artist feat. Guest', 'Song', 1, 12, 1, 'Rock', 1994, 'Writer')");

        self::assertTrue($this->repository->capture($id, '2026-10-12 08:00:00')->getValue());
        $snapshot = $this->repository->find($id)->getValue();

        self::assertInstanceOf(MediaInfoSnapshot::class, $snapshot);
        $music = $snapshot->record->music;
        self::assertNotNull($music);
        self::assertSame('Album', $music->album);
        self::assertSame('Artist feat. Guest', $music->performer);
        self::assertSame('Song', $music->trackTitle);
        self::assertSame(12, $music->trackPositionTotal);
        self::assertSame(1994, $music->originalYear);
        self::assertNull($music->composer);
    }

    public function testMediaInfoProbedFromOtherBytesIsNotKept(): void
    {
        // The row records one size and mtime, and the General row was probed from a file
        // with another, as a refresh after the file changed at its path leaves it.
        $id = $this->seedVersion('/tv/Show/S01E03.mkv', 100, 200);
        $this->seedMediaInfo($id, 999, 200);

        $captured = $this->repository->capture($id, '2026-10-12 08:00:00');

        self::assertTrue($captured->isSuccess());
        self::assertFalse($captured->getValue());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM media_file_snapshots'));
    }

    public function testAVersionWithNoMediaInfoKeepsNothing(): void
    {
        $id = $this->seedVersion('/tv/Show/S01E04.mkv', 100, 200);

        self::assertFalse($this->repository->capture($id, '2026-10-12 08:00:00')->getValue());
        self::assertNull($this->repository->find($id)->getValue());
    }

    public function testACaptureReplacesTheOlderSnapshotOfTheSameVersion(): void
    {
        $id = $this->seedVersion('/tv/Show/S01E05.mkv', 100, 200);
        $this->seedMediaInfo($id, 100, 200);
        self::assertTrue($this->repository->capture($id, '2026-10-01 08:00:00')->isSuccess());
        $this->exec("UPDATE mediainfo_general_tracks SET title = 'Retitled' WHERE media_file_id = $id");

        self::assertTrue($this->repository->capture($id, '2026-10-02 08:00:00')->isSuccess());

        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM media_file_snapshots'));
        $snapshot = $this->repository->find($id)->getValue();
        self::assertInstanceOf(MediaInfoSnapshot::class, $snapshot);
        self::assertSame('2026-10-02 08:00:00', $snapshot->capturedAt);
        self::assertSame('Retitled', $snapshot->record->general?->title);
    }

    public function testAnUnreadableSnapshotIsAFailureRatherThanAnEmptyRecord(): void
    {
        $id = $this->seedVersion('/tv/Show/S01E06.mkv', 100, 200);
        $this->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($id, '2026-10-01 08:00:00', '{\"video\":[]}')");

        self::assertTrue($this->repository->find($id)->isInvalidJsonFailure());
    }

    public function testTheSweepDeletesTheOldestSnapshotsInBatchesUpToTheCutoff(): void
    {
        $ids = [];
        foreach (['2026-08-01 00:00:00', '2026-08-02 00:00:00', '2026-08-03 00:00:00', '2026-11-01 00:00:00'] as $index => $capturedAt) {
            $ids[] = $id = $this->seedVersion('/tv/Show/S02E0' . $index . '.mkv', 100, 200);
            $this->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($id, '$capturedAt', '{\"general\":{}}')");
        }

        self::assertSame(2, $this->repository->deleteCapturedBy('2026-08-03 00:00:00', 2)->getValue());
        self::assertSame([$ids[2], $ids[3]], $this->snapshotIds());
        self::assertSame(1, $this->repository->deleteCapturedBy('2026-08-03 00:00:00', 2)->getValue());
        self::assertSame([$ids[3]], $this->snapshotIds());
    }

    public function testDeletingByVersionTouchesOnlyThoseVersions(): void
    {
        $first = $this->seedVersion('/tv/Show/S03E01.mkv', 100, 200);
        $second = $this->seedVersion('/tv/Show/S03E02.mkv', 100, 200);
        foreach ([$first, $second] as $id) {
            $this->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($id, '2026-10-01 00:00:00', '{\"general\":{}}')");
        }

        self::assertSame(1, $this->repository->deleteByMediaFileIds([$first])->getValue());
        self::assertSame([$second], $this->snapshotIds());
        self::assertSame(0, $this->repository->deleteByMediaFileIds([])->getValue());
    }

    public function testTheMeasurementCountsTheSnapshotsTheirBytesAndTheOldest(): void
    {
        $empty = $this->repository->measure()->getValue();
        self::assertInstanceOf(MediaInfoSnapshotStorage::class, $empty);
        self::assertSame(0, $empty->count);
        self::assertSame(0, $empty->estimatedBytes());
        self::assertNull($empty->oldestCapturedAt);

        foreach (['2026-09-01 00:00:00', '2026-08-11 00:00:00'] as $index => $capturedAt) {
            $id = $this->seedVersion('/tv/Show/S04E0' . $index . '.mkv', 100, 200);
            $this->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($id, '$capturedAt', '" . str_repeat('x', 800) . "')");
        }

        $measured = $this->repository->measure()->getValue();
        self::assertInstanceOf(MediaInfoSnapshotStorage::class, $measured);
        self::assertSame(2, $measured->count);
        // Two 800-byte snapshots, each with its 19-byte timestamp in the row and the index.
        self::assertSame(2 * (800 + 38), $measured->valueBytes);
        self::assertGreaterThan($measured->valueBytes, $measured->estimatedBytes());
        self::assertSame('2026-08-11 00:00:00', $measured->oldestCapturedAt);
    }

    public function testASnapshotKeepsItsVersionFromBeingDeletedWithoutThePurgeDeletingItFirst(): void
    {
        $this->exec('PRAGMA foreign_keys = ON');
        $id = $this->seedVersion('/tv/Show/S05E01.mkv', 100, 200);
        $this->exec("INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json) VALUES ($id, '2026-10-01 00:00:00', '{\"general\":{}}')");

        self::assertFalse($this->db->exec("DELETE FROM media_files WHERE id = $id"));
        self::assertTrue($this->repository->deleteByMediaFileIds([$id])->isSuccess());
        self::assertTrue($this->db->exec("DELETE FROM media_files WHERE id = $id"));
    }

    private function seedVersion(string $path, int $size, int $mtime): int
    {
        $this->exec(sprintf(
            "INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES ('%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00', '2026-10-12 08:00:00', 'processed')",
            $path,
            basename($path),
            pathinfo($path, PATHINFO_EXTENSION),
            $size,
            $mtime,
        ));

        return (int) $this->scalar('SELECT last_insert_rowid()');
    }

    private function seedMediaInfo(int $id, int $sourceSize, int $sourceMtime): void
    {
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration, file_size, overall_bit_rate, title, encoded_application, encoded_library, codec_id, video_count, audio_count, text_count, menu_count)
                     VALUES ($id, $sourceMtime, $sourceSize, 'Matroska', 1421.355, 4200000000, 23000000, 'Show S01E01', 'mkvmerge v80.0', 'libebml v1.4.5', 'V_MPEGH', 1, 2, 1, 1)");
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, format, format_profile, width, height, bit_depth, hdr_format, frame_rate, bit_rate, colour_primaries, chroma_subsampling, scan_type, language, \"default\", \"forced\")
                     VALUES ($id, 0, 0, 'HEVC', 'Main 10', 1920, 1080, 10, 'SMPTE ST 2086', 23.976, 6100000, 'BT.2020', '4:2:0', 'Progressive', 'ja', 1, 0)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, format_commercial_if_any, channels, channel_layout, sampling_rate, bit_rate, language, language_normalized, \"default\", \"forced\", delay)
                     VALUES ($id, 1, 0, 'E-AC-3', 'Dolby Digital Plus', 6, 'L R C LFE Ls Rs', 48000, 640000, 'ja', 'jpn', 1, 0, 0.0)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, channels, title, language, \"default\")
                     VALUES ($id, 2, 1, 'AAC', 2, 'Commentary', 'en', 0)");
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, stream_kind_order, format, language, service_kind, \"default\", \"forced\", element_count, compression_mode)
                     VALUES ($id, 3, 0, 'UTF-8', 'en', 'HI', 0, 1, 812, 'Lossless')");
    }

    /** @return list<int> */
    private function snapshotIds(): array
    {
        return array_map(
            static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null),
            $this->rows('SELECT media_file_id FROM media_file_snapshots ORDER BY media_file_id'),
        );
    }

    private function scalar(string $sql): string
    {
        return RowCast::string($this->db->querySingle($sql));
    }
}
