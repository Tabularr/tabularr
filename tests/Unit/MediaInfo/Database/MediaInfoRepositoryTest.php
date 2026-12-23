<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves MediaInfoRepository against a real SQLite schema from {@see SchemaMigrator}.
 *
 * Seed live media_files and identity rows, drive the repo, assert on the physical tables.
 * replaceRecord() is a write-to-read round trip so insert, upsert and hydrate stay pinned
 * together. Replacing an existing record drops stale tracks and preserves the general row's
 * created_at.
 */
final class MediaInfoRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    private string $tempDir;
    private string $now = '2026-07-17T10:00:00Z';
    private MainDatabase $mainDatabase;
    private SqliteConnection $db;
    private MediaInfoRepository $repo;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mediainfo-repo');

        $this->mainDatabase = $this->createMainDatabase();
        $this->db = $this->mainDatabase->getDb();
        $this->runMigration($this->db);

        $logger = self::createStub(LoggerInterface::class);
        $this->repo = new MediaInfoRepository(
            $this->mainDatabase,
            $logger,
            new ResultHandler($logger),
            new SqliteRunnerFactory(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
    }

    /** A rejected replacement must report failure with the normal connection mode. */
    public function testProbeFailedWriteMustNotReportSuccess(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/silent-write.mkv');
        self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Original'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC')],
        )));
        $this->db->exec("CREATE TRIGGER refuse_audio BEFORE INSERT ON mediainfo_audio_tracks "
            . "BEGIN SELECT RAISE(ABORT, 'audio write refused'); END");
        $result = $this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Changed'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
        ));
        $stored = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        self::assertSame([true, 'Original', ['AAC']], [
            $result->isFailure(), $stored?->general?->title,
            array_map(static fn(MediaInfoAudio $audio): ?string => $audio->format, $stored->audioTracks ?? []),
        ]);
    }


    /** A refused writer preserves every stored track and encoder setting. */
    #[DataProvider('refusedReplacementTables')]
    public function testRefusedReplacementWriterRollsBackTheRecord(string $table): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/refused.mkv');
        $original = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Original'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'AVC', encodedLibrarySettings: 'original settings')],
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC')],
            textTracks: [new MediaInfoText(mediaFileId: $id, format: 'UTF-8')],
            music: new MediaInfoMusic(mediaFileId: $id, album: 'Original'),
        );
        self::assertSucceeded($this->repo->replaceRecord($original));
        $before = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        $this->db->exec('CREATE TRIGGER refuse_write BEFORE INSERT ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = $this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Changed'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'HEVC', encodedLibrarySettings: 'changed settings')],
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
            textTracks: [new MediaInfoText(mediaFileId: $id, format: 'ASS')],
            music: new MediaInfoMusic(mediaFileId: $id, album: 'Changed'),
        ));
        self::assertTrue($result->isDatabaseFailure());
        self::assertEquals($before, self::assertSucceeded($this->repo->findRecordByMediaFileId($id)));
    }

    /** @return array<string, array{string}> */
    public static function refusedReplacementTables(): array
    {
        return [
            'general' => ['mediainfo_general_tracks'],
            'video' => ['mediainfo_video_tracks'],
            'shared encoder settings' => ['shared_strings'],
            'text' => ['mediainfo_text_tracks'],
            'music' => ['mediainfo_music_tags'],
        ];
    }

    /** A refused later satellite mutation rolls back every earlier table. */
    #[DataProvider('refusedSatelliteOperations')]
    public function testRefusedSatelliteMutationRollsBackEveryTable(string $operation): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/scope/refused.mkv');
        $newId = $this->seedLiveFile($this->tempDir . '/destination.mkv');
        self::assertSucceeded($this->repo->replaceRecord($this->record($id)));
        if ($operation === 'cleanup') {
            $this->softDelete($id, 'missing');
        }
        $before = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        $verb = $operation === 'relink' ? 'UPDATE' : 'DELETE';
        $this->db->exec('CREATE TRIGGER refuse_write BEFORE ' . $verb . " ON mediainfo_audio_tracks BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $result = match ($operation) {
            'single delete' => $this->repo->deleteByMediaFileId($id),
            'batch delete' => $this->repo->deleteByMediaFileIds([$id]),
            'relink' => $this->repo->relinkMediaFileId($id, $newId),
            'cleanup' => $this->repo->cleanupDeletedRowsInScope([$this->tempDir . '/scope'], []),
            default => self::fail('Unknown satellite operation.'),
        };
        self::assertTrue($result->isDatabaseFailure());
        self::assertEquals($before, self::assertSucceeded($this->repo->findRecordByMediaFileId($id)));
        self::assertNull(self::assertSucceeded($this->repo->findRecordByMediaFileId($newId)));
    }

    /** @return array<string, array{string}> */
    public static function refusedSatelliteOperations(): array
    {
        return [
            'single delete' => ['single delete'],
            'batch delete' => ['batch delete'],
            'relink' => ['relink'],
            'cleanup' => ['cleanup'],
        ];
    }

    /** Replacing a record with no tracks removes every satellite for that file alone. */
    public function testReplacingWithNoTracksRemovesAllSatellitesAndPreservesAnotherFile(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/replace-all.mkv');
        $neighbor = $this->seedLiveFile($this->tempDir . '/neighbor.mkv');
        foreach ([$id, $neighbor] as $fileId) {
            self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $fileId, title: 'Original'),
                videoTracks: [new MediaInfoVideo(mediaFileId: $fileId, encodedLibrarySettings: 'old settings')],
                audioTracks: [new MediaInfoAudio(mediaFileId: $fileId, format: 'AAC')],
                textTracks: [new MediaInfoText(mediaFileId: $fileId, format: 'UTF-8')],
                music: new MediaInfoMusic(mediaFileId: $fileId, album: 'Old album'),
            )));
        }
        self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Replacement'),
        )));

        $record = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        $other = self::assertSucceeded($this->repo->findRecordByMediaFileId($neighbor));
        self::assertSame([
            'Replacement', [], [], [], null, 'Original', 1, 1, 1, 'Old album', 1,
        ], [
            $record?->general?->title, $record?->videoTracks, $record?->audioTracks,
            $record?->textTracks, $record?->music, $other?->general?->title,
            count($other->videoTracks ?? []), count($other->audioTracks ?? []),
            count($other->textTracks ?? []), $other?->music?->album,
            $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_video_tracks WHERE encoded_library_settings_id IS NOT NULL'),
        ]);
    }

    /**
     * 742 1 STATISTICS-WRITER-KEPT: the program that wrote a file's statistics tags is stored on its
     * video tracks with the read, the bitrate stored beside it trusts tags mkvpropedit refreshed, and a
     * read that found no writer stores '', which is an answer the background read does not ask again.
     */
    public function testTheWriterOfTheStatisticsTagsIsStoredWithTheBitrateItGives(): void
    {
        $refreshed = $this->seedLiveFile($this->tempDir . '/pe-of-ff.mkv');
        $unnamed = $this->seedLiveFile($this->tempDir . '/no-writer.mkv');
        $unread = $this->seedLiveFile($this->tempDir . '/unread.mkv');
        foreach ([$refreshed => "mkvpropedit v82.0 ('I'm The President') 64-bit", $unnamed => '', $unread => null] as $fileId => $writer) {
            self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $fileId, format: 'Matroska', overallBitRate: 2_117_488, encodedApplication: 'Lavf60.16.100'),
                videoTracks: [new MediaInfoVideo(mediaFileId: $fileId, bitRate: 1_985_571, width: 1920, height: 1080, streamSize: 14_906_431, statisticsWriter: $writer)],
                audioTracks: [new MediaInfoAudio(mediaFileId: $fileId, format: 'AAC', bitRate: 129_170, streamSize: 969_975)],
            )));
        }

        $stored = [];
        foreach ([$refreshed, $unnamed, $unread] as $fileId) {
            $record = self::assertSucceeded($this->repo->findRecordByMediaFileId($fileId));
            $row = $this->db->querySingle('SELECT bit_rate_figure, bit_rate_figure_source FROM mediainfo_video_tracks WHERE media_file_id = ' . $fileId, true);
            self::assertIsArray($row);
            $stored[] = [$record?->videoTracks[0]->statisticsWriter, $row['bit_rate_figure'], $row['bit_rate_figure_source']];
        }
        self::assertSame([
            ["mkvpropedit v82.0 ('I'm The President') 64-bit", 1_985_571, null],
            ['', 2_117_488, 'file_copied'],
            [null, 2_117_488, 'file_copied'],
        ], $stored);
        $needing = self::assertSucceeded($this->repo->filesNeedingStatisticsWriter(10));
        self::assertSame([$unread], array_column($needing, 'id'));
    }

    /** A live file without a general track returns a successful cache miss. */
    #[DataProvider('unparsedFileLookups')]
    public function testLookupsForAnUnparsedLiveFileReturnSuccessfulNull(bool $fullRecord): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/unparsed-live.mkv');
        $result = $fullRecord ? $this->repo->findRecordByMediaFileId($id) : $this->repo->findGeneralByMediaFileId($id);

        self::assertNull(self::assertSucceeded($result));
    }

    /** @return array<string, array{bool}> */
    public static function unparsedFileLookups(): array
    {
        return ['general' => [false], 'record' => [true]];
    }

    /** General lookup failures propagate through each public Result boundary. */
    #[DataProvider('failedGeneralLookups')]
    public function testAFailedGeneralLookupIsADatabaseFailure(string $method, string $prefix): void
    {
        $this->db->exec('DROP TABLE mediainfo_general_tracks');
        $result = match ($method) {
            'findGeneralByMediaFileId' => $this->repo->findGeneralByMediaFileId(1),
            'findRecordByMediaFileId' => $this->repo->findRecordByMediaFileId(1),
            default => $this->repo->replaceRecord(new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: 1))),
        };

        self::assertSame([true, ResultSubtype::DatabaseFailure, 'MediaInfoRepository', true], [
            $result->isFailure(), $result->getSubtype(), $result->getCategory(),
            str_starts_with($result->getMessage(), $prefix),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function failedGeneralLookups(): array
    {
        return [
            'general' => ['findGeneralByMediaFileId', 'findGeneralByMediaFileId: '],
            'record' => ['findRecordByMediaFileId', 'findStoredRecordByMediaFileId: findGeneral failed: '],
            'replace' => ['replaceRecord', 'replaceRecord: hasGeneral check failed: '],
        ];
    }

    /** A missing track table makes both delete entry points report a database failure. */
    #[DataProvider('failedDeletePrepares')]
    public function testDeletePrepareFailuresIdentifyTheTable(string $table, bool $batch): void
    {
        $this->db->exec('DROP TABLE ' . $table);
        $result = $batch ? $this->repo->deleteByMediaFileIds([1]) : $this->repo->deleteByMediaFileId(1);
        $method = $batch ? 'deleteByMediaFileIds' : 'deleteByMediaFileId';

        self::assertSame([true, ResultSubtype::DatabaseFailure, 'MediaInfoRepository', true], [
            $result->isFailure(), $result->getSubtype(), $result->getCategory(),
            str_starts_with($result->getMessage(), $method . '(' . $table . ')'),
        ]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function failedDeletePrepares(): iterable
    {
        foreach (['video_tracks', 'audio_tracks', 'text_tracks', 'general_tracks', 'music_tags'] as $suffix) {
            yield $suffix . ' single' => ['mediainfo_' . $suffix, false];
            yield $suffix . ' batch' => ['mediainfo_' . $suffix, true];
        }
    }

    /** A failed replacement rolls back deleted tracks and the changed general row. */
    #[DataProvider('failedReplacementWrites')]
    public function testFailedReplacementRollsBackAndBoundsRetries(string $error, int $attempts): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/rollback.mkv');
        self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Original'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC')],
        )));
        $this->db->exec("CREATE TRIGGER refuse_audio BEFORE INSERT ON mediainfo_audio_tracks "
            . "BEGIN SELECT RAISE(ABORT, '" . $error . "'); END");
        $messages = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $repo = new MediaInfoRepository(
            $this->mainDatabase,
            $logger,
            new ResultHandler($logger),
            new SqliteRunnerFactory(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
        $previous = $this->db->enableExceptions(true);
        try {
            $result = $repo->replaceRecord(new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id, title: 'Changed'),
                audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
            ));
        } finally {
            $this->db->enableExceptions($previous);
        }
        $rolledBack = array_filter($messages, static fn(string $message): bool => str_contains($message, 'transaction rolled back'));
        $retries = array_filter($messages, static fn(string $message): bool => str_contains($message, 'busy/locked (attempt'));
        $stored = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));

        self::assertSame([true, 'MediaInfoRepository', true, 1, $attempts - 1, 'Original', 'AAC'], [
            $result->isDatabaseFailure(), $result->getCategory(), str_contains($result->getMessage(), $error),
            count($rolledBack), count($retries), $stored?->general?->title, $stored?->audioTracks[0]->format ?? null,
        ]);
    }

    /** @return array<string, array{string, int}> */
    public static function failedReplacementWrites(): array
    {
        return ['permanent' => ['audio write refused', 1], 'locked' => ['database is locked', 5], 'busy' => ['database is busy', 5]];
    }

    // findLiveMediaFileByPath

    public function testFindLiveMediaFileByPathReturnsTheRowShape(): void
    {
        $path = $this->tempDir . '/Movie/movie.mkv';
        $fileId = $this->seedLiveFile($path, size: 123456, mtime: 1748000001, originalLanguage: 'eng');

        $row = $this->repo->findLiveMediaFileByPath($path);

        self::assertIsArray($row);
        self::assertSame($fileId, $row['id']);
        self::assertSame($path, $row['file_path']);
        self::assertSame(123456, $row['file_size']);
        self::assertSame(1748000001, $row['file_mtime']);
        self::assertSame('eng', $row['original_language']);
    }

    public function testFindLiveMediaFileByPathReturnsNullOnMiss(): void
    {
        self::assertNull($this->repo->findLiveMediaFileByPath($this->tempDir . '/nope.mkv'));
    }

    public function testFindLiveMediaFileByPathIgnoresSoftDeletedRows(): void
    {
        // The `deleted_at IS NULL` guard is what keeps a purged/missing file out
        // of every "live" read; without it a soft-deleted row would resurface.
        $path = $this->tempDir . '/gone.mkv';
        $fileId = $this->seedLiveFile($path);
        $this->softDelete($fileId, 'missing');

        self::assertNull($this->repo->findLiveMediaFileByPath($path));
    }

    // getLiveMediaFilesByIds

    public function testGetLiveMediaFilesByIdsReturnsRowsAndDeduplicatesInput(): void
    {
        $idA = $this->seedLiveFile($this->tempDir . '/a.mkv', size: 10);
        $idB = $this->seedLiveFile($this->tempDir . '/b.mkv', size: 20);

        // Duplicate + unknown ids in the request must not distort the result.
        $rows = $this->repo->getLiveMediaFilesByIds([$idA, $idA, $idB, 999999]);

        $byId = [];
        foreach ($rows as $r) {
            $byId[$r['id']] = $r;
        }
        self::assertCount(2, $byId);
        self::assertSame(10, $byId[$idA]['file_size']);
        self::assertSame(20, $byId[$idB]['file_size']);
    }

    public function testGetLiveMediaFilesByIdsEmptyInputShortCircuits(): void
    {
        self::assertSame([], $this->repo->getLiveMediaFilesByIds([]));
    }

    public function testGetLiveMediaFilesByIdsExcludesSoftDeleted(): void
    {
        $idA = $this->seedLiveFile($this->tempDir . '/live.mkv');
        $idB = $this->seedLiveFile($this->tempDir . '/dead.mkv');
        $this->softDelete($idB, 'missing');

        $rows = $this->repo->getLiveMediaFilesByIds([$idA, $idB]);

        self::assertCount(1, $rows);
        self::assertSame($idA, $rows[0]['id']);
    }

    // filterMediaFileIdsByExtension

    /** Only the asked-about files whose extension is listed are kept, in any letter case. */
    public function testFilterMediaFileIdsByExtensionKeepsTheListedExtensions(): void
    {
        $song = $this->seedLiveFile($this->tempDir . '/a/song.mp3');
        $loud = $this->seedLiveFile($this->tempDir . '/b/LOUD.FLAC');
        $film = $this->seedLiveFile($this->tempDir . '/c/film.mkv');
        $other = $this->seedLiveFile($this->tempDir . '/d/other.mp3');

        self::assertEqualsCanonicalizing([$song, $loud], $this->repo->filterMediaFileIdsByExtension([$song, $loud, $film], ['mp3', 'flac']));
        self::assertNotContains($other, $this->repo->filterMediaFileIdsByExtension([$song], ['mp3']));
        self::assertSame([], $this->repo->filterMediaFileIdsByExtension([], ['mp3']));
        self::assertSame([], $this->repo->filterMediaFileIdsByExtension([$song], []));
    }

    // countFilesWithoutMediaInfoUnder

    /**
     * The count a scan sizes its MediaInfo step by before its walk ends is the files the gap fill
     * lists once the walk is done, by the same rule, with the audio files among them.
     */
    public function testTheCountOfFilesWithoutMediaInfoMatchesTheGapFillAndCountsTheAudio(): void
    {
        $this->seedInfo($this->seedLiveFile($this->tempDir . '/shows/parsed.mkv'));
        $this->seedLiveFile($this->tempDir . '/shows/unparsed.mkv');
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/music/failed.mp3'));
        $this->seedLiveFile($this->tempDir . '/music/song.FLAC');
        $this->softDelete($this->seedLiveFile($this->tempDir . '/music/gone.mp3'), 'missing');

        $everything = $this->repo->countFilesWithoutMediaInfoUnder([]);
        $music = $this->repo->countFilesWithoutMediaInfoUnder([$this->tempDir . '/music']);

        self::assertTrue($everything->isSuccess() && $music->isSuccess());
        self::assertSame(['files' => 3, 'audio' => 2], $everything->getValue());
        self::assertSame(count($this->repo->getLiveMediaFileIdsWithoutMediaInfo([], [])), $everything->getValue()['files']);
        self::assertSame(['files' => 2, 'audio' => 2], $music->getValue());
    }

    // getLiveMediaFileIdsWithoutMediaInfo

    public function testGetLiveMediaFileIdsWithoutMediaInfoReturnsOnlyUnparsedFiles(): void
    {
        $withInfo = $this->seedLiveFile($this->tempDir . '/parsed.mkv');
        $withoutInfo = $this->seedLiveFile($this->tempDir . '/unparsed.mkv');
        $this->seedInfo($withInfo);

        $ids = $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        // Only the file with no usable mediainfo comes back.
        self::assertContains($withoutInfo, $ids);
        self::assertNotContains($withInfo, $ids);
    }

    /**
     *  A probe that produced nothing must be retried, not remembered as a success.
     *
     * This asked only `mg.id IS NULL`, so a file whose probe FAILED. Leaving a row that
     * records a mediainfo version and nothing else. Was indistinguishable from one that
     * had been read. It was never re-queued, and since the row's source_size/source_mtime
     * match the file on disk the refresh check skipped it too: a permanent, silent hole.
     * On a large library a mediainfo bug left 365 such rows (319 of them MP3s, whose
     * huge ID3v2 tags blew the parse deadline), and fixing the underlying bug could not
     * recover them because nothing ever asked for those files again.
     */
    public function testAFileWhoseProbeProducedNothingIsQueuedAgain(): void
    {
        $good = $this->seedLiveFile($this->tempDir . '/good.mkv');
        $failed = $this->seedLiveFile($this->tempDir . '/failed.mp3');
        $this->seedInfo($good);
        $this->seedEmptyInfo($failed);

        $ids = $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($failed, $ids, 'A row with no format, no duration and no streams is a failed read.');
        self::assertNotContains($good, $ids);
    }

    /**
     * Artwork legitimately has no duration and no A/V streams. It must not be dragged
     * back into the populate queue on every single scan. 20,000 JPEGs on a large
     * library would be, if `image_count` were left out of the emptiness test.
     */
    public function testArtworkWithNoDurationIsNotTreatedAsAFailedProbe(): void
    {
        $artwork = $this->seedLiveFile($this->tempDir . '/poster.jpg');
        $this->seedImageInfo($artwork);

        self::assertNotContains($artwork, $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []));
    }

    /**
     *  The stop for the retry loop the staleness fix would otherwise create.
     *
     * Once an unusable row counts as stale, the 45 rows in `media_files` that are not
     * media at all (`.txt`, `.lnk`, `.rar`, `.cue`) would be put through mediainfo AND
     * ffprobe on every scan, forever, for a verdict neither can change. A row both
     * probers failed on carries a marker, and this predicate must honor it.
     */
    public function testARowEveryProberFailedOnIsNotQueuedAgain(): void
    {
        $stillWorthRetrying = $this->seedLiveFile($this->tempDir . '/maybe.mp3');
        $notMedia = $this->seedLiveFile($this->tempDir . '/notes.txt');
        $this->seedEmptyInfo($stillWorthRetrying);
        $this->seedEmptyInfo($notMedia, marked: true);

        $ids = $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($stillWorthRetrying, $ids);
        self::assertNotContains($notMedia, $ids, 'Both probers already failed; asking again is pure waste.');
    }

    /**
     * The marker is matched WITH its quotes, so a mediainfo field whose *value* happens
     * to mention the key does not silently retire a file that should still be retried.
     */
    public function testTheMarkerKeyAppearingInsideAFieldValueDoesNotCount(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/decoy.mp3');
        $now = $this->now;
        self::assertTrue($this->db->exec(
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, mediainfo_version, misc_json, created_at, updated_at)
             VALUES ({$fileId}, 1748000000, 100000, '24.01', '{\"Comment\":\"see _ffprobe notes\"}', '{$now}', '{$now}')",
        ), $this->db->lastErrorMsg());

        self::assertContains($fileId, $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []));
    }

    /**
     *  Tier B has to narrow the QUERY, not the result, and this is the test that says so.
     *
     * "Index it but never enrich it" means the file never gets a mediainfo row. This pass
     * asks "which live files have no mediainfo row?", so a Tier-B file answers yes on every
     * scan, for ever. That is only survivable because the predicate itself excludes them:
     * filter the returned ids instead and the candidates come back every single run, which
     * is exactly the shape docs/LIBRARY_SCAN_CONTRACT.md forbids. Correct results, quietly
     * costing an hour.
     *
     * Mutation check: delete the `lower(...) NOT IN (...)` clause from
     * {@see \App\Library\Exclusions\EnrichmentScopePredicate::covers()} and this fails, because the
     * assertion is on the query's output and nothing downstream is involved.
     */
    public function testATierBExtensionIsNotEvenACANDIDATEForTheGapFill(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], ['nfo'], []));

        $movie = $this->seedLiveFile($this->tempDir . '/Heat/heat.mkv');
        $sidecar = $this->seedLiveFile($this->tempDir . '/Heat/heat.nfo');

        $ids = $repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($movie, $ids);
        self::assertNotContains($sidecar, $ids, 'A Tier-B file must leave the candidate set, not just skip the probe.');
    }

    /**
     * The files Scan & Update reads once more are the live files in scope whose marker says
     * their reads timed out, and no other: not a file no reader could describe, not a read
     * file, not an unread one, not one left out of enrichment, and not one that is gone.
     */
    public function testTheFilesMarkedAfterTimeoutsAreThoseWhoseMarkerSaysSo(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], ['nfo'], []));
        $stalled = $this->seedLiveFile($this->tempDir . '/Show/stalled.mkv');
        $this->seedEmptyInfo($stalled, marked: true, timedOut: true);
        $elsewhere = $this->seedLiveFile($this->tempDir . '/Other/stalled.mkv');
        $this->seedEmptyInfo($elsewhere, marked: true, timedOut: true);
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/Show/notes.txt'), marked: true);
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/Show/empty.mp3'));
        $this->seedInfo($this->seedLiveFile($this->tempDir . '/Show/read.mkv'));
        $this->seedLiveFile($this->tempDir . '/Show/unread.mkv');
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/Show/left-out.nfo'), marked: true, timedOut: true);
        $gone = $this->seedLiveFile($this->tempDir . '/Show/gone.mkv');
        $this->seedEmptyInfo($gone, marked: true, timedOut: true);
        $this->softDelete($gone, 'missing');

        self::assertEqualsCanonicalizing([$stalled, $elsewhere], $repo->getLiveMediaFileIdsMarkedTimedOut([], []));
        self::assertSame([$stalled], $repo->getLiveMediaFileIdsMarkedTimedOut([$this->tempDir . '/Show'], []));
        self::assertSame([$elsewhere], $repo->getLiveMediaFileIdsMarkedTimedOut([], [$this->tempDir . '/Other/stalled.mkv']));
        self::assertNotContains($stalled, $repo->getLiveMediaFileIdsWithoutMediaInfo([], []), 'The gap fill of a plain scan leaves it out.');
    }

    /**
     * A file marked before the marker told timeouts apart from a file no reader could describe
     * carries the old value, which may stand for either, so Scan & Update reads it once more as
     * it reads a file whose reads timed out. The read then stores a marker that says which.
     */
    public function testAMarkerFromBeforeTimeoutsWereToldApartIsReadOnceMore(): void
    {
        $old = $this->seedLiveFile($this->tempDir . '/Show/old-mark.mkv');
        $this->seedEmptyInfo($old, marked: true, beforeTimeoutsWereToldApart: true);
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/Show/notes.txt'), marked: true);

        self::assertSame([$old], $this->repo->getLiveMediaFileIdsMarkedTimedOut([], []));
        self::assertNotContains($old, $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []), 'A plain scan still leaves it out.');
    }

    /** The marker a real write stores is the one the query finds. */
    public function testAStoredTimedOutVerdictIsFoundAgain(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/Show/stalled.mkv');
        $verdict = new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $id, sourceMtime: 1748000000, sourceSize: 100000));
        self::assertTrue($this->repo->replaceRecord($verdict->withUnreadableMarker(timedOut: true))->isSuccess());
        $other = $this->seedLiveFile($this->tempDir . '/Show/notes.txt');
        $undescribed = new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $other, sourceMtime: 1748000000, sourceSize: 100000));
        self::assertTrue($this->repo->replaceRecord($undescribed->withUnreadableMarker())->isSuccess());

        self::assertSame([$id], $this->repo->getLiveMediaFileIdsMarkedTimedOut([], []));
    }

    /**
     * The count the Libraries page shows while Read MediaInfo in Library Scans is off is the
     * number of files the gap fill would read, over every kind of file the gap fill decides
     * about: read, unread, read with nothing, given up on, left out of enrichment, and gone.
     */
    public function testTheWaitingCountIsTheNumberOfFilesTheGapFillWouldRead(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], ['nfo'], []));
        $this->seedInfo($this->seedLiveFile($this->tempDir . '/read.mkv'));
        $this->seedLiveFile($this->tempDir . '/unread.mkv');
        $this->seedLiveFile($this->tempDir . '/unread.flac');
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/empty.mp3'));
        $this->seedEmptyInfo($this->seedLiveFile($this->tempDir . '/notes.txt'), marked: true);
        $this->seedLiveFile($this->tempDir . '/left-out.nfo');
        $this->softDelete($this->seedLiveFile($this->tempDir . '/gone.mkv'), 'missing');

        $count = $repo->countLiveMediaFilesWithoutMediaInfo();

        self::assertTrue($count->isSuccess());
        self::assertSame(count($repo->getLiveMediaFileIdsWithoutMediaInfo([], [])), $count->getValue());
        self::assertSame(3, $count->getValue());
    }

    public function testATierBPathGlobIsAppliedInsideTheQueryToo(): void
    {
        // The half that decides the pattern dialect: SQLite has GLOB and no regex, so the
        // settings field takes a glob and one written rule is enforceable on both sides.
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], [], ['*/extras/*']));

        $feature = $this->seedLiveFile($this->tempDir . '/Heat/heat.mkv');
        $extra = $this->seedLiveFile($this->tempDir . '/Heat/Extras/deleted-scene.mkv');

        $ids = $repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($feature, $ids);
        self::assertNotContains($extra, $ids, 'The glob must be honored by SQLite, case-insensitively.');
    }

    public function testTheExclusionPredicateSurvivesAScopedQuery(): void
    {
        // A scoped run takes a different branch. The one that used to overwrite $params
        // with the scope's bindings. If the exclusion bindings were lost there the
        // statement would fail to bind and the whole gap-fill would silently return [].
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], ['nfo'], ['*/extras/*']));

        $movie = $this->seedLiveFile($this->tempDir . '/Heat/heat.mkv');
        $sidecar = $this->seedLiveFile($this->tempDir . '/Heat/heat.nfo');
        $extra = $this->seedLiveFile($this->tempDir . '/Heat/Extras/deleted.mkv');

        $ids = $repo->getLiveMediaFileIdsWithoutMediaInfo([$this->tempDir . '/Heat'], []);

        self::assertContains($movie, $ids, 'the scoped query still returns real candidates');
        self::assertNotContains($sidecar, $ids);
        self::assertNotContains($extra, $ids);
    }

    /**
     *  The only-list needs the SAME SQL twin, for the same reason and with the polarity
     * flipped: a Tier-B only-list enforced only in memory would leave every non-listed,
     * un-probed file answering this query identically on every scan, for ever.
     *
     * Mutation check: delete the `lower(...) IN (...)` clause from
     * {@see \App\Library\Exclusions\EnrichmentScopePredicate::covers()} and this fails.
     */
    public function testATierBOnlyListNarrowsTheGapFillToTheListedExtensions(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']));

        $movie = $this->seedLiveFile($this->tempDir . '/Heat/heat.mkv');
        $poster = $this->seedLiveFile($this->tempDir . '/Heat/poster.jpg');
        $disc = $this->seedLiveFile($this->tempDir . '/Heat/heat.iso');

        $ids = $repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($movie, $ids);
        self::assertNotContains($poster, $ids);
        self::assertNotContains($disc, $ids, 'the extension nobody listed is what only an only-list catches');
    }

    /**
     * SQL and memory have to agree about a file with no extension, or the two halves of
     * Tier B disagree about the same row. `COALESCE(file_extension, '')` under an `IN`
     * clause never matches, which is exactly what the in-memory policy does with `''`.
     */
    public function testAnExtensionlessRowIsNotACandidateOnceAnOnlyListIsSet(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']);
        $repo = $this->repoWithExclusions($policy);

        $readme = $this->seedLiveFile($this->tempDir . '/Heat/README');

        self::assertNotContains($readme, $repo->getLiveMediaFileIdsWithoutMediaInfo([], []));
        self::assertTrue(
            $policy->suppressesEnrichment($this->tempDir . '/Heat/README'),
            'and the in-memory half says the same thing about the same file',
        );
    }

    public function testAnOnlyListAndAnExcludeListBothNarrowTheSameQuery(): void
    {
        // Both clauses on the extension axis at once. They are ANDed, so `mp4` is listed
        // and still excluded.
        $repo = $this->repoWithExclusions(
            ScanExclusionPolicy::fromLists([], [], ['mp4'], [], [], ['mkv', 'mp4']),
        );

        $movie = $this->seedLiveFile($this->tempDir . '/Heat/heat.mkv');
        $reencode = $this->seedLiveFile($this->tempDir . '/Heat/heat.mp4');
        $poster = $this->seedLiveFile($this->tempDir . '/Heat/poster.jpg');

        $ids = $repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($movie, $ids);
        self::assertNotContains($reencode, $ids, 'excluded wins over listed');
        self::assertNotContains($poster, $ids);
    }

    public function testAnInstallWithNoExclusionRulesIsUnaffected(): void
    {
        $movie = $this->seedLiveFile($this->tempDir . '/Heat/heat.mkv');
        $sidecar = $this->seedLiveFile($this->tempDir . '/Heat/heat.nfo');

        $ids = $this->repoWithExclusions(ScanExclusionPolicy::none())->getLiveMediaFileIdsWithoutMediaInfo([], []);

        self::assertContains($movie, $ids);
        self::assertContains($sidecar, $ids, 'without a rule the sidecar is still probed, exactly as before');
    }

    /** A repository whose exclusion policy is fixed for the test. */
    private function repoWithExclusions(ScanExclusionPolicy $policy): MediaInfoRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = self::createStub(ScanExclusionPolicyFactory::class);
        $factory->method('current')->willReturn($policy);

        return new MediaInfoRepository(
            $this->mainDatabase,
            $logger,
            new ResultHandler($logger),
            new SqliteRunnerFactory(),
            $factory,
        );
    }

    // the video encoder settings, stored once in shared_strings

    /**
     * A saved track's encoder settings come back on the row that reads it.
     *
     * The track holds an id into `shared_strings`, and nothing above the repository can tell.
     * The raw row and the hydrated record both carry the field they always carried.
     */
    public function testAVideoTracksEncoderSettingsSurviveASaveAndReadBack(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/settings.mkv');

        self::assertTrue($this->repo->replaceRecord($this->recordWithVideoSettings($fileId, 'cabac=1 / ref=3 / crf=18.0'))->isSuccess());

        $rows = $this->repo->findVideoTrackRowsByMediaFileId($fileId);
        self::assertCount(2, $rows);
        self::assertSame('cabac=1 / ref=3 / crf=18.0', $rows[0]['encoded_library_settings'] ?? null);
        self::assertArrayHasKey('encoded_library_settings', $rows[1], 'The field is on every row, present or not.');
        self::assertNull($rows[1]['encoded_library_settings'], 'A track with no settings reads back null.');

        // One shared string, which the one track that has a value names.
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM shared_strings WHERE kind = 1'));
        self::assertSame(
            RowCast::int($this->db->querySingle('SELECT id FROM shared_strings WHERE kind = 1')),
            RowCast::int($rows[0]['encoded_library_settings_id'] ?? null),
        );

        $record = $this->repo->findRecordByMediaFileId($fileId);
        self::assertTrue($record->isSuccess());
        $stored = $record->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $stored);
        self::assertSame('cabac=1 / ref=3 / crf=18.0', $stored->videoTracks[0]->encodedLibrarySettings);
    }

    /**
     * A re-probe points the track at the new settings. The old string stays until System
     * Maintenance sweeps it, and a second file with the same settings shares one string.
     */
    public function testAReprobeReferencesTheNewSettingsAndEqualSettingsShareOneString(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/reprobe.mkv');
        $twinId = $this->seedLiveFile($this->tempDir . '/twin.mkv');

        self::assertTrue($this->repo->replaceRecord($this->recordWithVideoSettings($fileId, 'crf=18.0'))->isSuccess());
        self::assertTrue($this->repo->replaceRecord($this->recordWithVideoSettings($fileId, 'crf=22.0'))->isSuccess());
        self::assertTrue($this->repo->replaceRecord($this->recordWithVideoSettings($twinId, 'crf=22.0'))->isSuccess());

        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(DISTINCT encoded_library_settings_id) FROM mediainfo_video_tracks"));
        self::assertSame('crf=22.0', self::assertSucceeded($this->repo->findRecordByMediaFileId($fileId))?->videoTracks[0]->encodedLibrarySettings);
        self::assertSame(['crf=18.0', 'crf=22.0'], $this->column('SELECT value FROM shared_strings WHERE kind = 1 ORDER BY value'));
    }

    /** Two video tracks, the first carrying $settings and the second carrying none. */
    private function recordWithVideoSettings(int $fileId, string $settings): MediaInfoRecord
    {
        $builder = new MediaInfoRecordBuilder();
        $builder->setGeneral(new MediaInfoGeneral(
            mediaFileId: $fileId,
            sourceMtime: 1748000000,
            sourceSize: 100000,
        ));
        $builder->setVideoTracks([
            new MediaInfoVideo(mediaFileId: $fileId, streamOrder: 0, format: 'AVC', encodedLibrarySettings: $settings),
            new MediaInfoVideo(mediaFileId: $fileId, streamOrder: 1, format: 'AVC'),
        ]);

        return $builder->build();
    }

    // the promoted MediaInfo columns and the empty misc map

    /**
     * The promoted video and audio fields survive a save and a read, the audio encoder
     * settings share the video's kind of string, and an empty misc map is stored as NULL.
     */
    public function testPromotedFieldsRoundTripAndAnEmptyMiscIsStoredAsNull(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/promoted.mkv');
        $builder = new MediaInfoRecordBuilder();
        $builder->setGeneral(new MediaInfoGeneral(mediaFileId: $fileId, sourceMtime: 1748000000, sourceSize: 100000, misc: ['Lyrics' => 'Words']));
        $builder->setVideoTracks([new MediaInfoVideo(
            mediaFileId: $fileId,
            streamOrder: 0,
            format: 'AVC',
            bitRateMode: 'VBR',
            bitRateMaximum: 4499968,
            bitRateNominal: 10000000,
            bufferSize: 31250000,
            frameRateModeOriginal: 'VFR',
            frameRateOriginal: 29.97,
            storedWidth: 688,
            storedHeight: 1088,
            formatSettingsGop: 'M=4, N=90',
        )]);
        $builder->setAudioTracks([
            new MediaInfoAudio(mediaFileId: $fileId, streamOrder: 1, format: 'MPEG Audio', bitRateMinimum: 32000, encodedLibrarySettings: '-m j -V 4 -q 3 -lowpass 20.5'),
            new MediaInfoAudio(mediaFileId: $fileId, streamOrder: 2, format: 'MPEG Audio', encodedLibrarySettings: '-m j -V 4 -q 3 -lowpass 20.5'),
        ]);
        $builder->setTextTracks([new MediaInfoText(mediaFileId: $fileId, streamOrder: 3, format: 'UTF-8', misc: ['MuxingMode' => 'zlib'])]);

        self::assertTrue($this->repo->replaceRecord($builder->build())->isSuccess());

        $stored = self::assertSucceeded($this->repo->findRecordByMediaFileId($fileId));
        self::assertInstanceOf(MediaInfoRecord::class, $stored);
        $video = $stored->videoTracks[0];
        self::assertSame(
            ['VBR', 4499968, 10000000, 31250000, 'VFR', 29.97, 688, 1088, 'M=4, N=90'],
            [$video->bitRateMode, $video->bitRateMaximum, $video->bitRateNominal, $video->bufferSize, $video->frameRateModeOriginal, $video->frameRateOriginal, $video->storedWidth, $video->storedHeight, $video->formatSettingsGop],
        );
        self::assertSame(32000, $stored->audioTracks[0]->bitRateMinimum);
        self::assertSame('-m j -V 4 -q 3 -lowpass 20.5', $stored->audioTracks[1]->encodedLibrarySettings);
        self::assertSame('-m j -V 4 -q 3 -lowpass 20.5', $this->repo->findAudioTrackRowsByMediaFileId($fileId)[0]['encoded_library_settings'] ?? null);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(DISTINCT encoded_library_settings_id) FROM mediainfo_audio_tracks'));
        self::assertSame(['-m j -V 4 -q 3 -lowpass 20.5'], $this->column('SELECT value FROM shared_strings WHERE kind = 1'));

        self::assertSame('{"Lyrics":"Words"}', $this->db->querySingle('SELECT misc_json FROM mediainfo_general_tracks'));
        self::assertNull($this->db->querySingle('SELECT misc_json FROM mediainfo_video_tracks'));
        self::assertSame(2, (int) $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_audio_tracks WHERE misc_json IS NULL'));
        self::assertSame('{"MuxingMode":"zlib"}', $this->db->querySingle('SELECT misc_json FROM mediainfo_text_tracks'));
        self::assertSame([], $stored->videoTracks[0]->misc);
    }

    // hasAnyTrackOrMusicRow

    // The PHP-side completion of the emptiness test: General's counters are its own
    // values and can read zero while real track rows exist, so the freshness check in
    // MediaInfoService asks the tables directly, exactly as the SQL's NOT EXISTS pass
    // does. If the two ever disagree, a file is either re-probed forever or never again.

    public function testHasAnyTrackOrMusicRowIsFalseForAFileWithNothingStored(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/bare.mp3');
        $this->seedEmptyInfo($fileId);

        self::assertFalse($this->repo->hasAnyTrackOrMusicRow($fileId));
    }

    public function testHasAnyTrackOrMusicRowSeesEachTrackTableAndTheMusicSatellite(): void
    {
        foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_music_tags'] as $table) {
            $fileId = $this->seedLiveFile($this->tempDir . '/' . $table . '.mkv');
            $this->seedEmptyInfo($fileId);
            self::assertTrue(
                $this->db->exec("INSERT INTO {$table} (media_file_id) VALUES ({$fileId})"),
                $this->db->lastErrorMsg(),
            );

            self::assertTrue($this->repo->hasAnyTrackOrMusicRow($fileId), $table . ' was not seen.');
        }
    }

    /**
     *  SQL and PHP must agree, because they are the same question asked in two places.
     * Seeded rows are classified by the real predicate and by the real repository method,
     * and a row is "usable" to one exactly when it is to the other.
     */
    public function testTheSqlPredicateAndTheTrackProbeAgreeOnEveryRowShape(): void
    {
        $empty = $this->seedLiveFile($this->tempDir . '/empty.mp3');
        $this->seedEmptyInfo($empty);

        $emptyWithTracks = $this->seedLiveFile($this->tempDir . '/counters-lie.mkv');
        $this->seedEmptyInfo($emptyWithTracks);
        self::assertTrue($this->db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id) VALUES ({$emptyWithTracks})"));

        $healthy = $this->seedLiveFile($this->tempDir . '/healthy.mkv');
        $this->seedInfo($healthy);

        $queued = $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []);

        // Queued for re-probe  ⇔  no track rows anywhere.
        self::assertContains($empty, $queued);
        self::assertFalse($this->repo->hasAnyTrackOrMusicRow($empty));

        self::assertNotContains($emptyWithTracks, $queued);
        self::assertTrue($this->repo->hasAnyTrackOrMusicRow($emptyWithTracks));

        self::assertNotContains($healthy, $queued);
        self::assertTrue($this->repo->hasAnyTrackOrMusicRow($healthy));
    }

    public function testGetLiveMediaFileIdsWithoutMediaInfoHonorsDirectoryScope(): void
    {
        $inScope = $this->seedLiveFile($this->tempDir . '/keep/x.mkv');
        $outOfScope = $this->seedLiveFile($this->tempDir . '/other/y.mkv');

        $ids = $this->repo->getLiveMediaFileIdsWithoutMediaInfo([$this->tempDir . '/keep'], []);

        self::assertContains($inScope, $ids);
        self::assertNotContains($outOfScope, $ids);
    }

    // getLiveMediaFileIdsInScope

    // The id-only scope query the library/force populate paths size their work from.
    // It replaced a whole-scope row fetch, so its scoping has to match that query's
    // exactly. A wider result would re-populate files outside the requested scope,
    // a narrower one would silently skip files the caller asked for.

    public function testGetLiveMediaFileIdsInScopeUnscopedReturnsEveryLiveId(): void
    {
        $one = $this->seedLiveFile($this->tempDir . '/one.mkv');
        $two = $this->seedLiveFile($this->tempDir . '/two.mkv');

        $ids = $this->repo->getLiveMediaFileIdsInScope([]);

        self::assertContains($one, $ids);
        self::assertContains($two, $ids);
    }

    public function testGetLiveMediaFileIdsInScopeFiltersByDirectoryPrefix(): void
    {
        $keep = $this->seedLiveFile($this->tempDir . '/keep/x.mkv');
        $drop = $this->seedLiveFile($this->tempDir . '/drop/y.mkv');

        $ids = $this->repo->getLiveMediaFileIdsInScope([$this->tempDir . '/keep']);

        self::assertSame([$keep], $ids);
        self::assertNotContains($drop, $ids);
    }

    public function testGetLiveMediaFileIdsInScopeExcludesSoftDeleted(): void
    {
        $live = $this->seedLiveFile($this->tempDir . '/live.mkv');
        $deleted = $this->seedLiveFile($this->tempDir . '/gone.mkv');
        $this->db->exec('UPDATE media_files SET deleted_at = \'2026-01-01 00:00:00\' WHERE id = ' . $deleted);

        $ids = $this->repo->getLiveMediaFileIdsInScope([]);

        self::assertContains($live, $ids);
        self::assertNotContains($deleted, $ids);
    }

    public function testGetLiveMediaFileIdsInScopeMatchesTheRowQueryItReplaced(): void
    {
        // These two must always agree: populateForLibraryInternal switched from the row
        // query to this one purely to bound memory, never to change which files it covers.
        $this->seedLiveFile($this->tempDir . '/keep/a.mkv');
        $this->seedLiveFile($this->tempDir . '/keep/nested/b.mkv');
        $this->seedLiveFile($this->tempDir . '/other/c.mkv');

        foreach ([[], [$this->tempDir . '/keep']] as $scope) {
            $ids = $this->repo->getLiveMediaFileIdsInScope($scope);
            $rowIds = array_map(static fn(array $row): int => $row['id'], $this->repo->getLiveMediaFiles($scope));

            sort($ids);
            sort($rowIds);
            self::assertSame($rowIds, $ids, 'id scope and row scope must select the same files');
        }
    }

    // getLiveMediaFiles

    public function testGetLiveMediaFilesUnscopedReturnsAllLiveRows(): void
    {
        $this->seedLiveFile($this->tempDir . '/one.mkv');
        $this->seedLiveFile($this->tempDir . '/two.mkv');

        self::assertCount(2, $this->repo->getLiveMediaFiles([]));
    }

    public function testGetLiveMediaFilesFiltersByDirectoryPrefix(): void
    {
        $keep = $this->seedLiveFile($this->tempDir . '/keep/x.mkv');
        $this->seedLiveFile($this->tempDir . '/drop/y.mkv');

        $rows = $this->repo->getLiveMediaFiles([$this->tempDir . '/keep']);

        self::assertCount(1, $rows);
        self::assertSame($keep, $rows[0]['id']);
    }

    // replaceRecord ↔ findRecordByMediaFileId round-trip

    public function testReplaceRecordThenFetchRoundTripsGeneralAndTracks(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/full.mkv');

        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, format: 'Matroska', title: 'Full Title'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $fileId, format: 'AVC')],
            audioTracks: [
                new MediaInfoAudio(mediaFileId: $fileId, format: 'AC-3'),
                new MediaInfoAudio(mediaFileId: $fileId, format: 'AAC'),
            ],
            textTracks: [new MediaInfoText(mediaFileId: $fileId, format: 'UTF-8', language: 'eng')],
        );

        self::assertTrue($this->repo->replaceRecord($record)->isSuccess());

        $fetched = $this->repo->findRecordByMediaFileId($fileId);
        self::assertTrue($fetched->isSuccess());
        $hydrated = $fetched->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $hydrated);
        self::assertNotNull($hydrated->general);
        self::assertSame('Full Title', $hydrated->general->title);
        self::assertSame('Matroska', $hydrated->general->format);
        self::assertCount(1, $hydrated->videoTracks);
        self::assertCount(2, $hydrated->audioTracks);
        self::assertCount(1, $hydrated->textTracks);
        self::assertSame('AVC', $hydrated->videoTracks[0]->format);
        self::assertSame('eng', $hydrated->textTracks[0]->language);
    }

    public function testReplaceRecordReplacesStaleTracksButPreservesGeneralCreatedAt(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/replace.mkv');

        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, title: 'v1'),
            audioTracks: [
                new MediaInfoAudio(mediaFileId: $fileId, format: 'AC-3'),
                new MediaInfoAudio(mediaFileId: $fileId, format: 'DTS'),
            ],
        ))->isSuccess());
        $createdAt = $this->db->querySingle("SELECT created_at FROM mediainfo_general_tracks WHERE media_file_id = {$fileId}");

        // Second write with FEWER audio tracks: the replace branch DELETEs the
        // track tables first, so the stale second audio row must be gone.
        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, title: 'v2'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $fileId, format: 'FLAC')],
        ))->isSuccess());

        $audioRows = $this->repo->findAudioTrackRowsByMediaFileId($fileId);
        self::assertCount(1, $audioRows, 'Stale tracks from the first write must be deleted.');
        self::assertSame('FLAC', $audioRows[0]['format']);

        // General is upserted (not deleted), so created_at survives the replace.
        $general = $this->repo->findGeneralByMediaFileId($fileId)->getValue();
        self::assertInstanceOf(MediaInfoGeneral::class, $general);
        self::assertSame('v2', $general->title);
        self::assertSame($createdAt, $general->createdAt, 'created_at must be preserved across a replace.');
    }

    public function testReplaceRecordWithoutGeneralIsRuntimeFailure(): void
    {
        $result = $this->repo->replaceRecord(new MediaInfoRecord());

        self::assertTrue($result->isRuntimeFailure());
    }

    public function testReplaceRecordRoundTripsMusicSatellite(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/track.flac');

        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, format: 'FLAC'),
            music: new MediaInfoMusic(
                mediaFileId: $fileId,
                album: 'The Big Room',
                albumPerformer: 'M2M',
                trackTitle: 'Everything',
                trackPosition: 3,
                trackPositionTotal: 12,
                performer: 'M2M',
                composer: 'Marion Raven; Marit Larsen',
                producer: 'EastWest Japan; Jimmy Bralower',
                musicbrainzReleaseId: 'rel-1',
                musicbrainzRecordingId: 'rec-1',
                cover: 1,
            ),
        );

        self::assertTrue($this->repo->replaceRecord($record)->isSuccess());

        $hydrated = $this->repo->findRecordByMediaFileId($fileId)->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $hydrated);
        self::assertNotNull($hydrated->music);
        self::assertSame('The Big Room', $hydrated->music->album);
        self::assertSame('M2M', $hydrated->music->albumPerformer);
        self::assertSame(3, $hydrated->music->trackPosition);
        self::assertSame(12, $hydrated->music->trackPositionTotal);
        self::assertSame('Marion Raven; Marit Larsen', $hydrated->music->composer);
        self::assertSame('rec-1', $hydrated->music->musicbrainzRecordingId);
        self::assertSame(1, $hydrated->music->cover);
    }

    public function testReplaceRecordWithoutMusicDeletesStaleMusicRow(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/track2.flac');
        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, format: 'FLAC'),
            music: new MediaInfoMusic(mediaFileId: $fileId, album: 'A'),
        ))->isSuccess());
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM mediainfo_music_tags WHERE media_file_id = {$fileId}"));

        // Re-persist without music (tags stripped): the stale satellite row must be gone.
        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, format: 'FLAC'),
        ))->isSuccess());
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM mediainfo_music_tags WHERE media_file_id = {$fileId}"));

        $hydrated = $this->repo->findRecordByMediaFileId($fileId)->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $hydrated);
        self::assertNull($hydrated->music);
    }

    // findGeneralByMediaFileId / fetch miss

    public function testFindGeneralByMediaFileIdMissReturnsSuccessNull(): void
    {
        $result = $this->repo->findGeneralByMediaFileId(4242);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue());
    }

    public function testFindRecordByMediaFileIdMissReturnsSuccessNull(): void
    {
        $result = $this->repo->findRecordByMediaFileId(4242);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue());
    }

    // deleteByMediaFileId / deleteByMediaFileIds

    public function testDeleteByMediaFileIdRemovesAllMediaInfoRows(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/del.mkv');
        $this->seedInfo($fileId);

        $result = $this->repo->deleteByMediaFileId($fileId);

        self::assertTrue($result->isSuccess());
        self::assertGreaterThan(0, $result->getValue());
        self::assertNull($this->repo->findGeneralByMediaFileId($fileId)->getValue());
        self::assertSame([], $this->repo->findVideoTrackRowsByMediaFileId($fileId));
    }

    public function testDeleteByMediaFileIdsEmptyInputIsZero(): void
    {
        $result = $this->repo->deleteByMediaFileIds([]);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testDeleteByMediaFileIdsBatchRemovesForEveryId(): void
    {
        $idA = $this->seedLiveFile($this->tempDir . '/ba.mkv');
        $idB = $this->seedLiveFile($this->tempDir . '/bb.mkv');
        $this->seedInfo($idA);
        $this->seedInfo($idB);

        $result = $this->repo->deleteByMediaFileIds([$idA, $idB]);

        self::assertTrue($result->isSuccess());
        self::assertGreaterThan(0, $result->getValue());
        self::assertNull($this->repo->findGeneralByMediaFileId($idA)->getValue());
        self::assertNull($this->repo->findGeneralByMediaFileId($idB)->getValue());
    }

    // relinkMediaFileId

    public function testRelinkMediaFileIdMovesRowsToTheNewFileId(): void
    {
        $oldId = $this->seedLiveFile($this->tempDir . '/old.mkv');
        $newId = $this->seedLiveFile($this->tempDir . '/new.mkv');
        $this->seedInfo($oldId);

        $moved = self::assertSucceeded($this->repo->relinkMediaFileId($oldId, $newId));

        self::assertGreaterThan(0, $moved);
        self::assertNull($this->repo->findGeneralByMediaFileId($oldId)->getValue());
        self::assertInstanceOf(MediaInfoGeneral::class, $this->repo->findGeneralByMediaFileId($newId)->getValue());
    }

    public function testRelinkMediaFileIdSameIdIsNoOp(): void
    {
        self::assertSame(0, self::assertSucceeded($this->repo->relinkMediaFileId(7, 7)));
    }

    // cleanupDeletedRowsInScope

    public function testCleanupDeletedRowsInScopeRemovesInfoForSoftDeletedFiles(): void
    {
        $path = $this->tempDir . '/scope/dead.mkv';
        $fileId = $this->seedLiveFile($path);
        $this->seedInfo($fileId);
        $this->softDelete($fileId, 'missing');

        $deleted = self::assertSucceeded($this->repo->cleanupDeletedRowsInScope([$this->tempDir . '/scope'], []));

        self::assertGreaterThan(0, $deleted);
        self::assertNull($this->repo->findGeneralByMediaFileId($fileId)->getValue());
    }

    public function testCleanupDeletedRowsInScopeSpareRestoredFromMissing(): void
    {
        // A row flagged `restored_from_missing` is deleted_at-stamped but must NOT
        // have its mediainfo cleaned. The `deleted_reason != restored` guard.
        $path = $this->tempDir . '/scope/restored.mkv';
        $fileId = $this->seedLiveFile($path);
        $this->seedInfo($fileId);
        $this->softDelete($fileId, 'restored_from_missing');

        $deleted = self::assertSucceeded($this->repo->cleanupDeletedRowsInScope([$this->tempDir . '/scope'], []));

        self::assertSame(0, $deleted);
        self::assertInstanceOf(MediaInfoGeneral::class, $this->repo->findGeneralByMediaFileId($fileId)->getValue());
    }

    public function testCleanupDeletedRowsInScopeEmptyScopeIsNoOp(): void
    {
        self::assertSame(0, self::assertSucceeded($this->repo->cleanupDeletedRowsInScope([], [])));
    }

    // raw row accessors

    public function testRawRowAccessorsReturnStoredRowsAndEmptyOnMiss(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/raw.mkv');
        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, title: 'Raw'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $fileId, format: 'HEVC')],
            audioTracks: [new MediaInfoAudio(mediaFileId: $fileId, format: 'Opus')],
            textTracks: [new MediaInfoText(mediaFileId: $fileId, format: 'ASS')],
        ))->isSuccess());

        $general = $this->repo->findGeneralRowByMediaFileId($fileId);
        self::assertIsArray($general);
        self::assertSame('Raw', $general['title']);
        self::assertSame('HEVC', $this->repo->findVideoTrackRowsByMediaFileId($fileId)[0]['format']);
        self::assertSame('Opus', $this->repo->findAudioTrackRowsByMediaFileId($fileId)[0]['format']);
        self::assertSame('ASS', $this->repo->findTextTrackRowsByMediaFileId($fileId)[0]['format']);

        // Misses: null general row, empty track lists.
        self::assertNull($this->repo->findGeneralRowByMediaFileId(999999));
        self::assertSame([], $this->repo->findVideoTrackRowsByMediaFileId(999999));
    }

    /** A gap fill omits deleted files even when they have no cached record. */
    public function testGapFillDoesNotSelectAnUnparsedDeletedFile(): void
    {
        $live = $this->seedLiveFile($this->tempDir . '/live-unparsed.mkv');
        $deleted = $this->seedLiveFile($this->tempDir . '/deleted-unparsed.mkv');
        $this->softDelete($deleted, 'missing');

        self::assertSame([$live], $this->repo->getLiveMediaFileIdsWithoutMediaInfo([], []));
    }

    /** Every exclusion keeps its own binding when several extensions and globs apply. */
    public function testGapFillCombinesMultipleExclusionBindingsWithAnExactFileScope(): void
    {
        $paths = ['keep.mkv', 'skip.mp3', 'skip.flac', 'sample.mkv', 'trailer.mkv', 'outside.mkv'];
        $ids = [];
        foreach ($paths as $path) {
            $ids[] = $this->seedLiveFile($this->tempDir . '/' . $path);
        }
        $policy = ScanExclusionPolicy::fromLists([], [], ['mp3', 'flac'], ['*sample*', '*trailer*']);
        $repo = $this->repoWithExclusions($policy);
        $scope = array_map(fn(string $path): string => $this->tempDir . '/' . $path, array_slice($paths, 0, 5));

        self::assertSame([$ids[0]], $repo->getLiveMediaFileIdsWithoutMediaInfo([], $scope));
    }

    /** Nested scopes in different chunks select each live file once. */
    public function testRefreshSelectionDeduplicatesAcrossScopeChunks(): void
    {
        $one = $this->seedLiveFile($this->tempDir . '/keep/nested/one.mkv');
        $two = $this->seedLiveFile($this->tempDir . '/keep/two.mkv');
        $this->seedLiveFile($this->tempDir . '/keeper/outside.mkv');
        $deleted = $this->seedLiveFile($this->tempDir . '/keep/deleted.mkv');
        $this->softDelete($deleted, 'missing');
        $scopes = [$this->tempDir . '/keep'];
        for ($i = 0; $i < 199; $i++) {
            $scopes[] = $this->tempDir . '/absent-' . $i;
        }
        $scopes[] = $this->tempDir . '/keep/nested';

        foreach ([$this->repo->getLiveMediaFileIdsInScope($scopes),
            array_column($this->repo->getLiveMediaFiles($scopes), 'id'),
            $this->repo->getLiveMediaFileIdsWithoutMediaInfo($scopes, [])] as $selected) {
            sort($selected);
            self::assertSame([$one, $two], $selected);
        }
    }

    /** A move preserves all tracks, music, and encoder settings under the new file identity. */
    public function testRelinkPreservesEverySatelliteAndItsOrder(): void
    {
        $old = $this->seedLiveFile($this->tempDir . '/move-old.mkv');
        $new = $this->seedLiveFile($this->tempDir . '/move-new.mkv');
        $neighbor = $this->seedLiveFile($this->tempDir . '/move-neighbor.mkv');
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $old, title: 'Moved'),
            videoTracks: [
                new MediaInfoVideo(mediaFileId: $old, format: 'AVC', encodedLibrarySettings: 'first settings'),
                new MediaInfoVideo(mediaFileId: $old, format: 'HEVC', encodedLibrarySettings: 'second settings'),
            ],
            audioTracks: [new MediaInfoAudio(mediaFileId: $old, language: 'eng')],
            textTracks: [new MediaInfoText(mediaFileId: $old, language: 'deu')],
            music: new MediaInfoMusic(mediaFileId: $old, album: 'Moved album'),
        );
        self::assertSucceeded($this->repo->replaceRecord($record));
        self::assertSucceeded($this->repo->replaceRecord($this->record($neighbor)));
        $other = self::assertSucceeded($this->repo->findRecordByMediaFileId($neighbor));

        self::assertSame(7, self::assertSucceeded($this->repo->relinkMediaFileId($old, $new)));
        self::assertNull(self::assertSucceeded($this->repo->findRecordByMediaFileId($old)));
        $moved = self::assertSucceeded($this->repo->findRecordByMediaFileId($new));
        self::assertNotNull($moved);
        self::assertSame(['AVC', 'HEVC'], array_map(static fn(MediaInfoVideo $video): ?string => $video->format, $moved->videoTracks));
        self::assertSame(['first settings', 'second settings'], array_map(static fn(MediaInfoVideo $video): ?string => $video->encodedLibrarySettings, $moved->videoTracks));
        self::assertSame([$new, $new, $new, $new], [
            $moved->general?->mediaFileId, $moved->audioTracks[0]->mediaFileId,
            $moved->textTracks[0]->mediaFileId, $moved->music?->mediaFileId,
        ]);
        self::assertSame(['eng', 'deu', 'Moved album'], [$moved->audioTracks[0]->language, $moved->textTracks[0]->language, $moved->music?->album]);
        self::assertEquals($other, self::assertSucceeded($this->repo->findRecordByMediaFileId($neighbor)));
    }

    /**
     * The stored figures of a file's tracks are what its track rows say after each kind of write of
     * them: a first read, a second one with other tracks, a read no reader could make, the background
     * derivation of a language, the writer of the statistics tags, a file's new row, and every delete.
     */
    public function testEveryWriterOfAFilesTracksKeepsItsStoredFigures(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/figures/a.mkv');
        $neighbor = $this->seedLiveFile($this->tempDir . '/figures/b.mkv');
        $record = static fn(int $file, ?string $language, MediaInfoText ...$text): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $file, videoCount: 1),
            videoTracks: [new MediaInfoVideo(mediaFileId: $file, streamSize: 700)],
            audioTracks: [new MediaInfoAudio(mediaFileId: $file, streamSize: 200, language: $language), new MediaInfoAudio(mediaFileId: $file, title: 'Director Commentary', language: 'fr', forced: true)],
            textTracks: array_values($text),
        );
        $sdh = static fn(int $file): MediaInfoText => new MediaInfoText(mediaFileId: $file, streamSize: 5, title: 'English (SDH)', language: 'de', forced: true);

        self::assertSucceeded($this->repo->replaceRecord($record($id, 'en', $sdh($id))));
        self::assertSucceeded($this->repo->replaceRecords([$record($neighbor, 'en')]));
        self::assertSame([$id => [905, 3, 1, 1, 1, 1], $neighbor => [900, 2, 1, 1, 0, 0]], $this->figures('first reads'));

        self::assertSucceeded($this->repo->replaceRecord($record($id, 'en')));
        self::assertSame([900, 2, 1, 1, 0, 0], $this->figures('a second read without the subtitle')[$id]);

        $stored = self::assertSucceeded($this->repo->findStoredRecordByMediaFileId($id));
        self::assertInstanceOf(MediaInfoRecord::class, $stored);
        $derived = new MediaInfoRecord($stored->general, $stored->videoTracks, [$stored->audioTracks[0]->withDerived(['languageNormalized' => $stored->audioTracks[1]->languageNormalized]), $stored->audioTracks[1]], $stored->textTracks, $stored->music);
        self::assertSucceeded($this->repo->storeDerived([['stored' => $stored, 'derived' => $derived]]));
        self::assertSame([900, 1, 1, 1, 0, 0], $this->figures('a language worked out in the background')[$id]);

        $stored = self::assertSucceeded($this->repo->findStoredRecordByMediaFileId($id));
        self::assertInstanceOf(MediaInfoRecord::class, $stored);
        self::assertSucceeded($this->repo->storeStatisticsWriter($stored, 'mkvmerge v90.0'));
        self::assertSame([900, 1, 1, 1, 0, 0], $this->figures('the writer of the statistics tags')[$id]);

        $moved = $this->seedLiveFile($this->tempDir . '/figures/c.mkv');
        self::assertGreaterThan(0, self::assertSucceeded($this->repo->relinkMediaFileId($id, $moved)));
        self::assertSame([$neighbor => [900, 2, 1, 1, 0, 0], $moved => [900, 1, 1, 1, 0, 0]], $this->figures('a new row of the file'));

        self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $moved))));
        self::assertSame([null, null, null, null, null, null], $this->figures('a file no reader could read')[$moved]);

        self::assertSucceeded($this->repo->deleteByMediaFileId($moved));
        self::assertSame([$neighbor], array_keys($this->figures('the MediaInfo of one file deleted')));
        self::assertSucceeded($this->repo->deleteByMediaFileIds([$neighbor]));
        self::assertSame([], $this->figures('the MediaInfo of several files deleted'));

        self::assertSucceeded($this->repo->replaceRecords([$record($id, 'en'), $record($neighbor, 'en')]));
        $this->softDelete($id, 'missing');
        self::assertSucceeded($this->repo->cleanupDeletedRowsInScope([], [$this->tempDir . '/figures/a.mkv']));
        self::assertSame([$neighbor], array_keys($this->figures('the MediaInfo of deleted files cleaned up')));
        $this->db->exec('DELETE FROM media_files WHERE id = ' . $neighbor);
        self::assertSame([], $this->figures('the file purged'));
    }

    /** Only the repository writes a file's track rows, so no other writer can leave its stored figures behind. */
    public function testNoOtherClassWritesTheTrackRows(): void
    {
        $writers = [];
        $root = dirname(__DIR__, 4) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = str_replace('\\', '/', $file->getPathname());
            if ($file->getExtension() !== 'php' || str_contains($path, '/Core/Database/Migration/') || str_contains($path, '/Core/Database/Schema/')) {
                continue;
            }
            if (preg_match('/(?:INSERT[A-Z ]* INTO|UPDATE|DELETE FROM)\s+"?mediainfo_(?:general|video|audio|text)_tracks/', (string) file_get_contents($path)) === 1) {
                $writers[] = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
            }
        }

        self::assertSame(['MediaInfo/Database/MediaInfoRepository.php'], $writers);
    }

    /**
     * Each file's stored figures, which are held to what its rows say.
     *
     * @return array<int, list<int|null>>
     */
    private function figures(string $after): array
    {
        $columns = array_keys(MediaInfoTrackFigures::FIGURES);
        $worked = $this->figuresOf('SELECT g.media_file_id, ' . implode(', ', array_map(static fn(string $figure): string => MediaInfoTrackFigures::definition($figure, 'g.media_file_id'), $columns)) . ' FROM mediainfo_general_tracks g ORDER BY 1');
        $stored = $this->figuresOf('SELECT media_file_id, ' . implode(', ', $columns) . ' FROM ' . MediaInfoTrackFigures::TABLE . ' ORDER BY 1');
        self::assertSame($worked, $stored, $after);

        return $stored;
    }

    /** @return array<int, list<int|null>> */
    private function figuresOf(string $sql): array
    {
        $figures = [];
        $read = $this->db->query($sql);
        self::assertNotFalse($read, $this->db->lastErrorMsg());
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $figures[RowCast::int($row[0])] = array_map(RowCast::nullableInt(...), array_slice(array_values($row), 1));
        }

        return $figures;
    }

    /** Scoped cleanup removes every satellite and keeps live and out of scope records. */
    public function testCleanupCountsEveryDeletedSatelliteWithoutTouchingNeighbors(): void
    {
        $dead = $this->seedLiveFile($this->tempDir . '/cleanup/dead.mkv');
        $live = $this->seedLiveFile($this->tempDir . '/cleanup/live.mkv');
        $outside = $this->seedLiveFile($this->tempDir . '/outside/dead.mkv');
        foreach ([$dead, $live, $outside] as $id) {
            self::assertSucceeded($this->repo->replaceRecord(new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id),
                videoTracks: [new MediaInfoVideo(mediaFileId: $id, encodedLibrarySettings: 'settings')],
                audioTracks: [new MediaInfoAudio(mediaFileId: $id)],
                textTracks: [new MediaInfoText(mediaFileId: $id)],
                music: new MediaInfoMusic(mediaFileId: $id, album: 'Album'),
            )));
        }
        $this->softDelete($dead, 'missing');
        $this->softDelete($outside, 'missing');
        self::assertSame(6, self::assertSucceeded($this->repo->cleanupDeletedRowsInScope([], [$this->tempDir . '/cleanup/dead.mkv'])));
        self::assertSame([], $this->repo->findVideoTrackRowsByMediaFileId($dead));
        self::assertFalse($this->repo->hasAnyTrackOrMusicRow($dead));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_video_tracks WHERE encoded_library_settings_id IS NOT NULL'));
        self::assertNotNull(self::assertSucceeded($this->repo->findRecordByMediaFileId($live)));
        self::assertNotNull(self::assertSucceeded($this->repo->findRecordByMediaFileId($outside)));
    }

    /** Deleting one record counts its rows and preserves another record. */
    #[DataProvider('deletionKinds')]
    public function testDeletionCountsRowsAndPreservesANeighbor(bool $batch): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/delete-one.mkv');
        $neighbor = $this->seedLiveFile($this->tempDir . '/delete-neighbor.mkv');
        $this->seedInfo($id);
        $this->seedInfo($neighbor);
        $result = $batch ? $this->repo->deleteByMediaFileIds([8 => $id]) : $this->repo->deleteByMediaFileId($id);
        self::assertSame(5, self::assertSucceeded($result));
        self::assertFalse($this->repo->hasAnyTrackOrMusicRow($id));
        self::assertNotNull(self::assertSucceeded($this->repo->findRecordByMediaFileId($neighbor)));
    }

    /** @return array<string, array{bool}> */
    public static function deletionKinds(): array
    {
        return ['single' => [false], 'batch with sparse keys' => [true]];
    }

    /** Replacement preserves JSON fields and the content hash across storage. */
    public function testReplacementPreservesJsonAndHash(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/json.mkv');
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, extra: ['GeneralExtra' => 'one'], misc: ['GeneralMisc' => 'two']),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, extra: ['VideoExtra' => 'three'], misc: ['VideoMisc' => 'four'])],
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, extra: ['AudioExtra' => 'five'], misc: ['AudioMisc' => 'six'])],
            textTracks: [new MediaInfoText(mediaFileId: $id, extra: ['TextExtra' => 'seven'], misc: ['TextMisc' => 'eight'])],
        );
        self::assertSucceeded($this->repo->replaceRecord($record));
        $stored = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        self::assertNotNull($stored);
        self::assertSame($record->computeHash(), $stored->general?->mediainfoHash);
        self::assertSame([
            $record->general?->extra, $record->general?->misc,
            $record->videoTracks[0]->extra, $record->videoTracks[0]->misc,
            $record->audioTracks[0]->extra, $record->audioTracks[0]->misc,
            $record->textTracks[0]->extra, $record->textTracks[0]->misc,
        ], [
            $stored->general->extra, $stored->general->misc,
            $stored->videoTracks[0]->extra, $stored->videoTracks[0]->misc,
            $stored->audioTracks[0]->extra, $stored->audioTracks[0]->misc,
            $stored->textTracks[0]->extra, $stored->textTracks[0]->misc,
        ]);
    }

    /** A busy replacement retries the rejected statement and preserves the original record. */
    #[DataProvider('failedReplacementWrites')]
    public function testReplacementRetryCountsDatabaseAttempts(string $error, int $attempts): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/retry-count.mkv');
        $this->seedInfo($id);
        $before = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        $calls = 0;
        self::assertTrue($this->db->createFunction('count_attempt', static function () use (&$calls): int {
            return ++$calls;
        }, 0));
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_audio BEFORE INSERT ON mediainfo_audio_tracks BEGIN SELECT count_attempt(); SELECT RAISE(ABORT, '" . $error . "'); END"));
        $result = $this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Changed'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
        ));
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame($attempts, $calls);
        self::assertEquals($before, self::assertSucceeded($this->repo->findRecordByMediaFileId($id)));
    }

    /** A replacement succeeds after a competing temporary writer releases its lock. */
    public function testReplacementRecoversAfterTheWriteLockIsReleased(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/contended.mkv');
        $this->seedInfo($id);
        $competitor = new SqliteConnection($this->tempDir . '/tabularr.db');
        $this->db->busyTimeout(1);
        self::assertTrue($competitor->exec('BEGIN IMMEDIATE'));
        $released = false;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string $message) use ($competitor, &$released): void {
            if (!$released && str_contains($message, 'busy/locked (attempt')) {
                self::assertTrue($competitor->exec('ROLLBACK'));
                $released = true;
            }
        });
        $repo = new MediaInfoRepository(
            $this->mainDatabase,
            $logger,
            new ResultHandler($logger),
            new SqliteRunnerFactory(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
        try {
            self::assertSucceeded($repo->replaceRecord(new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id, title: 'After retry'),
                audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
            )));
            self::assertTrue($released);
            $stored = self::assertSucceeded($repo->findRecordByMediaFileId($id));
            self::assertNotNull($stored);
            self::assertSame('After retry', $stored->general?->title);
            self::assertSame(['FLAC'], array_map(static fn(MediaInfoAudio $audio): ?string => $audio->format, $stored->audioTracks));
        } finally {
            if (!$released) {
                $competitor->exec('ROLLBACK');
            }
            $competitor->close();
        }
    }

    /** A failed replacement rolls back its savepoint and preserves the caller's transaction. */
    public function testReplacementFailurePreservesTheEnclosingTransaction(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/nested.mkv');
        $this->seedInfo($id);
        $before = self::assertSucceeded($this->repo->findRecordByMediaFileId($id));
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_audio BEFORE INSERT ON mediainfo_audio_tracks BEGIN SELECT RAISE(ABORT, 'refused'); END"));
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        self::assertTrue($this->db->exec("UPDATE media_files SET file_size = 2468 WHERE id = " . $id));
        $result = $this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, title: 'Changed'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'FLAC')],
        ));
        self::assertTrue($result->isDatabaseFailure());
        self::assertEquals($before, self::assertSucceeded($this->repo->findRecordByMediaFileId($id)));
        self::assertTrue($this->db->exec('COMMIT'));
        self::assertSame(2468, $this->db->querySingle('SELECT file_size FROM media_files WHERE id = ' . $id));
    }

    /** Read Detailed MediaInfo takes the files a fast read wrote, the newest file first. */
    public function testFastReadFilesAreListedNewestFirstAndDetailedOnesAreLeftOut(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], ['nfo'], []));
        $old = $this->seedFastRead($this->tempDir . '/Films/Old (2001)/Old.mkv', 1700000000);
        $new = $this->seedFastRead($this->tempDir . '/Films/New (2024)/New.mkv', 1760000000);
        $middle = $this->seedFastRead($this->tempDir . '/Series/Show/Middle.mkv', 1730000000);
        $detailed = $this->seedLiveFile($this->tempDir . '/Films/Detailed (2020)/Detailed.mkv', mtime: 1770000000);
        $this->seedInfo($detailed);
        $excluded = $this->seedFastRead($this->tempDir . '/Films/New (2024)/New.nfo', 1780000000);
        $deleted = $this->seedFastRead($this->tempDir . '/Films/Gone (2019)/Gone.mkv', 1790000000);
        $this->softDelete($deleted, 'missing');

        self::assertSame([$new, $middle, $old], self::assertSucceeded($repo->fastReadMediaFileIds()));
        self::assertSame([$middle], self::assertSucceeded($repo->fastReadMediaFileIds([$this->tempDir . '/Series'])));
        self::assertTrue(self::assertSucceeded($repo->hasFastReadFiles()));
        self::assertNotContains($excluded, self::assertSucceeded($repo->fastReadMediaFileIds()));
    }

    /**
     * The schedule asks whether a file waits outside the shares recorded as silent, so the files
     * under such a share, its folder itself, and only those, do not count.
     */
    public function testFastReadFilesUnderTheFoldersLeftOutDoNotCount(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], [], []));
        $this->seedFastRead($this->tempDir . '/share/Films/A (2001)/A.mkv', 1700000000);
        $local = $this->seedFastRead($this->tempDir . '/shared/B (2002)/B.mkv', 1700000001);

        self::assertTrue(self::assertSucceeded($repo->hasFastReadFiles([$this->tempDir . '/share'])), 'A file under a folder whose name only begins the same counts.');
        self::assertTrue(self::assertSucceeded($repo->hasFastReadFiles([$this->tempDir . '/shared/C'])));
        $this->softDelete($local, 'missing');
        self::assertFalse(self::assertSucceeded($repo->hasFastReadFiles([$this->tempDir . '/share'])));
        self::assertTrue(self::assertSucceeded($repo->hasFastReadFiles()));
    }

    /**
     * An install that read every file fast holds its whole library in this list, so the rows are
     * taken one at a time and only each file's id and time are kept, rather than every row at once.
     */
    public function testTheListOfFastReadFilesNeverHoldsEveryRowAtOnce(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], [], []));
        $first = $this->seedFastRead($this->tempDir . '/Films/First (2001)/First.mkv', 1700000000);
        $itemId = (int) $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $first);
        $folder = SQLite3::escapeString($this->tempDir . '/Films/First (2001)/');
        self::assertTrue($this->db->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
             INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT {$itemId}, NULL, '{$folder}' || i || '.mkv', i || '.mkv', 'mkv', 1000, 1700000000 + i, '{$this->now}' FROM n",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, parse_speed)
             SELECT id, file_mtime, file_size, 'Matroska', '0' FROM media_files WHERE id <> {$first}",
        ), $this->db->lastErrorMsg());
        self::assertSame([], self::assertSucceeded($repo->fastReadMediaFileIds([$this->tempDir . '/Nowhere'])));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $ids = self::assertSucceeded($repo->fastReadMediaFileIds());
        $peak = memory_get_peak_usage() - $before;

        self::assertCount(20001, $ids);
        self::assertSame($first, $ids[20000]);
        self::assertLessThan(4 * 1024 * 1024, $peak, 'Listing 20,001 files held ' . round($peak / 1048576, 1) . ' MB at its peak.');
    }

    /** A file whose detailed read failed keeps its fast row and is left alone until a person asks for it. */
    public function testAFileWhoseDetailedReadFailedIsMarkedAndLeftOutOfTheBackgroundRead(): void
    {
        $repo = $this->repoWithExclusions(ScanExclusionPolicy::fromLists([], [], [], []));
        $id = $this->seedFastRead($this->tempDir . '/Films/Hard (2020)/Hard.mkv', 1760000000);

        $fast = self::assertSucceeded($repo->findGeneralByMediaFileId($id));
        self::assertInstanceOf(MediaInfoGeneral::class, $fast);
        self::assertSame(1, self::assertSucceeded($repo->markDetailedUnreadable($fast)));

        $stored = self::assertSucceeded($repo->findGeneralByMediaFileId($id));
        self::assertInstanceOf(MediaInfoGeneral::class, $stored);
        self::assertSame([true, true, 'Matroska'], [$stored->isFastRead(), $stored->hasDetailedUnreadableMarker(), $stored->format]);
        self::assertSame([], self::assertSucceeded($repo->fastReadMediaFileIds()));
        self::assertFalse(self::assertSucceeded($repo->hasFastReadFiles()));
        self::assertSame([$id], self::assertSucceeded($repo->fastReadMediaFileIds(withUnreadable: true)));
        self::assertTrue(self::assertSucceeded($repo->fastReadTracks($id))['unreadable'] ?? false);
    }

    /** The mark is only for a fast row, so a row read in detail since then is never marked. */
    public function testADetailedRowIsNeverMarkedUnreadable(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/Films/Fine (2020)/Fine.mkv');
        $this->seedInfo($id);

        $detailed = self::assertSucceeded($this->repo->findGeneralByMediaFileId($id));
        self::assertInstanceOf(MediaInfoGeneral::class, $detailed);
        self::assertSame(0, self::assertSucceeded($this->repo->markDetailedUnreadable($detailed)));
    }

    /**
     * A detailed read is stored over the fast row it began from, and not over a row written
     * since, which a task writes when it installs a new file while the read runs.
     */
    public function testARecordIsStoredOverTheRowItWasReadFromOnly(): void
    {
        $id = $this->seedFastRead($this->tempDir . '/Films/Raced (2020)/Raced.mkv', 1760000000);
        $readFrom = self::assertSucceeded($this->repo->findGeneralByMediaFileId($id));
        self::assertInstanceOf(MediaInfoGeneral::class, $readFrom);
        $detailed = new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $id, sourceMtime: 1760000000, sourceSize: $readFrom->sourceSize, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Standard));
        $taskRow = new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $id, sourceMtime: 1760000100, sourceSize: $readFrom->sourceSize + 10, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast));

        self::assertSucceeded($this->repo->replaceRecord($taskRow));
        $refused = self::assertSucceeded($this->repo->replaceRecordOver($detailed, $readFrom));
        $kept = self::assertSucceeded($this->repo->findGeneralByMediaFileId($id));
        $marked = self::assertSucceeded($this->repo->markDetailedUnreadable($readFrom));
        $current = self::assertSucceeded($this->repo->findGeneralByMediaFileId($id));
        self::assertInstanceOf(MediaInfoGeneral::class, $current);
        $stored = self::assertSucceeded($this->repo->replaceRecordOver($detailed, $current));
        $after = self::assertSucceeded($this->repo->findGeneralByMediaFileId($id));

        self::assertInstanceOf(MediaInfoGeneral::class, $kept);
        self::assertInstanceOf(MediaInfoGeneral::class, $after);
        self::assertSame(
            [false, 1760000100, 0, true, MediaInfoParseSpeed::Standard],
            [$refused, $kept->sourceMtime, $marked, $stored, $after->parseSpeed],
        );
    }

    /** A task judges a fast-read file by what the fast read stored for each track, in track order. */
    public function testAFastReadFilesTracksCarryTheColumnsATaskIsJudgedBy(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/Films/Loud (2020)/Loud.mkv');
        self::assertSucceeded($this->repo->replaceRecord((new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, format: 'Matroska'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, streamOrder: 0, streamKindOrder: 0, format: 'HEVC', hdrFormat: 'Dolby Vision')],
            audioTracks: [
                new MediaInfoAudio(mediaFileId: $id, streamOrder: 1, streamKindOrder: 0, format: 'DTS'),
                new MediaInfoAudio(mediaFileId: $id, streamOrder: 2, streamKindOrder: 1, format: 'AC-3', formatCommercialIfAny: 'Dolby Digital', channelLayout: 'L R C LFE Ls Rs', serviceKind: 'CM'),
            ],
        ))->withParseSpeed(MediaInfoParseSpeed::Fast)));

        self::assertSame([
            'audio' => [
                ['format' => 'DTS', 'format_commercial_if_any' => '', 'channel_layout' => '', 'service_kind' => ''],
                ['format' => 'AC-3', 'format_commercial_if_any' => 'Dolby Digital', 'channel_layout' => 'L R C LFE Ls Rs', 'service_kind' => 'CM'],
            ],
            'video' => [['format' => 'HEVC', 'hdr_format' => 'Dolby Vision', 'frame_count' => '', 'delay' => '']],
            'unreadable' => false,
        ], self::assertSucceeded($this->repo->fastReadTracks($id)));
    }

    /** A file read in detail, and a file with no row, hold no fast read to judge. */
    public function testAFileWithoutAFastReadHasNoTracksToJudge(): void
    {
        $id = $this->seedLiveFile($this->tempDir . '/Films/Fine (2020)/Fine.mkv');
        $this->seedInfo($id);

        self::assertNull(self::assertSucceeded($this->repo->fastReadTracks($id)));
        self::assertNull(self::assertSucceeded($this->repo->fastReadTracks($id + 100)));
    }

    // Helpers

    /** A live file whose stored row a fast read wrote. */
    private function seedFastRead(string $path, int $mtime): int
    {
        $id = $this->seedLiveFile($path, mtime: $mtime);
        self::assertSucceeded($this->repo->replaceRecord((new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, format: 'Matroska'),
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'DTS')],
        ))->withParseSpeed(MediaInfoParseSpeed::Fast)));

        return $id;
    }

    /** Store the minimal seed record and assert the write succeeded. */
    private function seedInfo(int $fileId): void
    {
        self::assertTrue($this->repo->replaceRecord($this->record($fileId))->isSuccess());
    }

    /**
     * What a failed probe leaves behind: mediainfo answered with a version and nothing
     * else. No format, no duration, no tracks of any kind.
     *
     * @param bool $marked Whether every prober already failed on this file. See
     *        {@see MediaInfoGeneral::UNREADABLE_MISC_KEY}.
     */
    private function seedEmptyInfo(int $fileId, bool $marked = false, bool $timedOut = false, bool $beforeTimeoutsWereToldApart = false): void
    {
        $now = $this->now;
        $value = match (true) {
            $timedOut => MediaInfoGeneral::TIMED_OUT_MISC_VALUE,
            $beforeTimeoutsWereToldApart => MediaInfoGeneral::UNREADABLE_MISC_VALUE,
            default => MediaInfoGeneral::NO_MEDIA_MISC_VALUE,
        };
        $misc = $marked ? json_encode([MediaInfoGeneral::UNREADABLE_MISC_KEY => $value]) : '{}';
        self::assertTrue(
            $this->db->exec(
                "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, mediainfo_version, misc_json, created_at, updated_at)
                 VALUES ({$fileId}, 1748000000, 100000, '24.01', '{$misc}', '{$now}', '{$now}')",
            ),
            'seedEmptyInfo insert failed: ' . $this->db->lastErrorMsg(),
        );
    }

    /** Artwork: no duration and no A/V streams, but a real format and an image stream. */
    private function seedImageInfo(int $fileId): void
    {
        $now = $this->now;
        self::assertTrue(
            $this->db->exec(
                "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, mediainfo_version, format, image_count, created_at, updated_at)
                 VALUES ({$fileId}, 1748000000, 100000, '24.01', 'JPEG', 1, '{$now}', '{$now}')",
            ),
            'seedImageInfo insert failed: ' . $this->db->lastErrorMsg(),
        );
    }

    /** A minimal record: general + one of each track, all bound to $fileId. */
    private function record(int $fileId): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, title: 'seed'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $fileId, format: 'AVC')],
            audioTracks: [new MediaInfoAudio(mediaFileId: $fileId, format: 'AAC')],
            textTracks: [new MediaInfoText(mediaFileId: $fileId, format: 'UTF-8')],
        );
    }

    // Column fidelity: every persisted field, not a hand-picked handful

    // `replaceRecord()` binds 200-odd columns across five writers (upsertGeneral,
    // insertVideo, insertAudio, insertText, upsertMusic), one `bindValue()` call each.
    // Before this test EVERY ONE of them could be deleted individually with the whole
    // suite green: the round-trip tests above assert a handful of fields and then only
    // that the row exists, which a writer that silently drops a column satisfies just as
    // well as the real one. The dropped column does not error. It stays NULL, and the
    // /media table simply renders a blank cell for it for ever.

    // Two of those columns are load-bearing well beyond their own display:
    // `mediainfo_music_tags.musicbrainz_artist_id` is tier T2 of `LidarrArtistResolver`, and a
    // T2 that answers nothing pushes every album down to the T3 `GET /trackfile?artistId=`
    // probe. The 500-calls-at-0.4s sweep that docs/LIBRARY_SCAN_CONTRACT.md records as
    // turning a 1-minute scan into a ~50-minute one. A bind that quietly stopped writing
    // it would look exactly like a scan that is merely slow.

    // So the assertion is reflective rather than hand-written: fill every constructor
    // parameter with a distinct, non-default value, write, read back, and compare field
    // by field. A field added later is covered the day it is added, and a field that is
    // deliberately not persisted has to be named in SKIPPED_FIELDS with its reason.

    /**
     * Constructor parameters that cannot round-trip, and why.
     *
     * @var array<string, string>
     */
    private const array SKIPPED_FIELDS = [
        'id'            => 'assigned by SQLite on insert, not supplied by the caller',
        'mediaFileId'   => 'the FK; set to the seeded row, not to a synthetic value',
        'extra'         => 'JSON side-channel with its own tests; not a bound column',
        'misc'          => 'JSON side-channel with its own tests; not a bound column',
        'createdAt'     => 'written by the repository from DbClock, never by the caller',
        'updatedAt'     => 'written by the repository from DbClock, never by the caller',
        'mediainfoHash' => 'upsertGeneral() takes the hash as its own argument, not off the model',
        'given'         => "JSON of MediaInfo's own values with its own tests; not a bound column",
    ];

    /**
     * A stored video track holds the bitrate VideoBitrate works out over the whole record beside
     * MediaInfo's own, so the Bitrate column and Find Low Bitrate for Resolution read one figure.
     */
    public function testAVideoTrackStoresTheBitrateTabularrReads(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/copied-statistics.mkv');
        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $fileId, format: 'Matroska', overallBitRate: 2_117_488, encodedApplication: 'Lavf60.16.100'),
            videoTracks: [new MediaInfoVideo(mediaFileId: $fileId, streamOrder: 0, format: 'AVC', bitRate: 3_071_294, width: 1920, height: 1080, streamSize: 23_057_744)],
            audioTracks: [new MediaInfoAudio(mediaFileId: $fileId, streamOrder: 1, format: 'AAC', bitRate: 448_000, streamSize: 3_363_584)],
        ))->isSuccess());

        $video = $this->repo->findRecordByMediaFileId($fileId)->getValue()?->videoTracks[0] ?? null;
        self::assertSame(3_071_294, $video?->bitRate, "MediaInfo's own figure stays");
        self::assertSame(2_117_488, $video->bitRateFigure);
        self::assertSame('file_copied', $video->bitRateFigureSource);
    }

    public function testEveryPersistedMediaInfoColumnSurvivesTheWriteReadRoundTrip(): void
    {
        $fileId = $this->seedLiveFile($this->tempDir . '/every-column.mkv');

        $general = $this->fillEveryPersistedField(MediaInfoGeneral::class, $fileId);
        $video = $this->fillEveryPersistedField(MediaInfoVideo::class, $fileId);
        $audio = $this->fillEveryPersistedField(MediaInfoAudio::class, $fileId);
        $text = $this->fillEveryPersistedField(MediaInfoText::class, $fileId);
        $music = $this->fillEveryPersistedField(MediaInfoMusic::class, $fileId);

        self::assertTrue($this->repo->replaceRecord(new MediaInfoRecord(
            general: $general,
            videoTracks: [$video],
            audioTracks: [$audio],
            textTracks: [$text],
            music: $music,
        ))->isSuccess());

        $fetched = $this->repo->findRecordByMediaFileId($fileId);
        self::assertTrue($fetched->isSuccess());
        $hydrated = $fetched->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $hydrated);

        self::assertCount(1, $hydrated->videoTracks);
        self::assertCount(1, $hydrated->audioTracks);
        self::assertCount(1, $hydrated->textTracks);

        $this->assertEveryPersistedFieldRoundTripped($general, $hydrated->general, 'mediainfo_general_tracks');
        $this->assertEveryPersistedFieldRoundTripped($video, $hydrated->videoTracks[0], 'mediainfo_video_tracks');
        $this->assertEveryPersistedFieldRoundTripped($audio, $hydrated->audioTracks[0], 'mediainfo_audio_tracks');
        $this->assertEveryPersistedFieldRoundTripped($text, $hydrated->textTracks[0], 'mediainfo_text_tracks');
        $this->assertEveryPersistedFieldRoundTripped($music, $hydrated->music, 'mediainfo_music_tags');
    }

    /**
     * A model whose every persisted field carries a distinct, non-default value.
     *
     * Distinctness is what makes the assertion mean something: two columns bound in the
     * wrong order, or one bound twice, would both pass against a record whose fields all
     * held the same value.
     *
     * @template T of object
     * @param class-string<T> $modelClass
     * @return T
     */
    private function fillEveryPersistedField(string $modelClass, int $mediaFileId): object
    {
        $reflection = new \ReflectionClass($modelClass);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor, $modelClass . ' must have a constructor.');

        $arguments = ['mediaFileId' => $mediaFileId];
        $seed = 0;

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (isset(self::SKIPPED_FIELDS[$name])) {
                continue;
            }

            $seed++;
            $type = $parameter->getType();
            self::assertInstanceOf(
                \ReflectionNamedType::class,
                $type,
                $modelClass . '::$' . $name . ' has no simple type; teach this filler about it.',
            );

            $typeName = $type->getName();
            $arguments[$name] = match (true) {
                $typeName === 'int' => 1_000 + $seed,
                $typeName === 'float' => $seed + 0.5,
                $typeName === 'bool' => true,
                $typeName === 'string' => $name . '-' . $seed,
                // The last case, which no column defaults to.
                is_subclass_of($typeName, \BackedEnum::class) => array_last($typeName::cases()),
                default => self::fail($modelClass . '::$' . $name . ' is a ' . $type->getName()
                    . '; teach this filler about it or add it to SKIPPED_FIELDS.'),
            };
        }

        return $reflection->newInstanceArgs($arguments);
    }

    /**
     * Compare a written model with the one read back, field by field.
     */
    private function assertEveryPersistedFieldRoundTripped(object $written, ?object $read, string $table): void
    {
        self::assertNotNull($read, $table . ': nothing was stored at all.');
        self::assertInstanceOf($written::class, $read);

        $constructor = (new \ReflectionClass($written))->getConstructor();
        self::assertNotNull($constructor);

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (isset(self::SKIPPED_FIELDS[$name])) {
                continue;
            }

            self::assertSame(
                (new \ReflectionProperty($written, $name))->getValue($written),
                (new \ReflectionProperty($read, $name))->getValue($read),
                $table . '.' . $name . ' did not survive the write/read round trip —'
                . ' its bind or its hydration is missing.',
            );
        }
    }

    private function seedLiveFile(string $filePath, int $size = 100000, int $mtime = 1748000000, ?string $originalLanguage = null): int
    {
        $now = $this->now;
        $titlePath = dirname($filePath);
        $escapedTitlePath = SQLite3::escapeString($titlePath);
        $lang = $originalLanguage === null ? 'NULL' : "'" . SQLite3::escapeString($originalLanguage) . "'";

        // title_path is UNIQUE, so siblings in one directory share a media_title.
        $this->db->exec(
            "INSERT OR IGNORE INTO media_titles (title, title_path, created_at, updated_at)
             VALUES ('Seed', '{$escapedTitlePath}', '{$now}', '{$now}')",
        );
        $titleId = (int) $this->db->querySingle("SELECT id FROM media_titles WHERE title_path = '{$escapedTitlePath}'");
        $this->db->exec(
            "INSERT OR IGNORE INTO media_title_details (media_title_id, original_language) VALUES ({$titleId}, {$lang})",
        );

        $this->db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$now}', '{$now}')",
        );
        $itemId = (int) $this->db->lastInsertRowID();

        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $this->db->exec(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$itemId}, NULL, '" . SQLite3::escapeString($filePath) . "', '" . SQLite3::escapeString($filename) . "',
                     '{$ext}', {$size}, {$mtime}, '{$now}')",
        );

        return (int) $this->db->lastInsertRowID();
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        $values = [];
        while ($result !== false && is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $values[] = RowCast::string($row[0] ?? null);
        }

        return $values;
    }

    private function softDelete(int $fileId, string $reason): void
    {
        $this->db->exec(
            "UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = '{$reason}' WHERE id = {$fileId}",
        );
    }

    private function runMigration(SqliteConnection $db): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $migrator = new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
        $migrator->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
