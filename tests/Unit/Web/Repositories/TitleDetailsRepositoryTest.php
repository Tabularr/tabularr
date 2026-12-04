<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\TitleDetailsRepository;
use App\Web\Repositories\TitleDetailsSummary;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The reads behind the detail panel's title panel, against a database the real
 * {@see CurrentSchema} builds, so every total and count travels through the actual SQL.
 */
final class TitleDetailsRepositoryTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private TitleDetailsRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach (RuntimeSchema::mediaManagerOwedReadStatements() as $statement) {
            self::assertTrue($this->db->exec($statement));
        }

        $this->repository = new TitleDetailsRepository($mainDatabase, $logger, new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAMissingTitleIsAFailureRatherThanAnEmptySummary(): void
    {
        $result = $this->repository->fetchSummary(4242);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('4242', $result->getMessage());
        self::assertTrue($this->repository->fetchSummary(0)->isFailure());
    }

    public function testTheSummaryCarriesTheTitleFactsAndTheTotalsOfItsLiveFiles(): void
    {
        $this->seedSeries();

        $summary = $this->summary(1);

        self::assertSame('series', $summary->kind);
        self::assertSame('2021', $summary->releaseYear);
        self::assertSame('ended', $summary->status);
        self::assertSame('Netflix', $summary->studio);
        self::assertSame('2021-06-10', $summary->releaseDate);
        self::assertSame(1740.0, $summary->runtime);
        // The deleted third file counts toward nothing.
        self::assertSame(2, $summary->fileCount);
        self::assertSame(2048, $summary->totalSize);
        self::assertSame(3600.0, $summary->totalDuration);
        self::assertSame(1, $summary->groupCount);
        self::assertSame(2, $summary->memberCount);
    }

    /** The original title is left out where it is the title. */
    public function testTheSummaryCarriesTheMergedTexts(): void
    {
        $this->seedTitle(1, 'Film', '/m/Film', ['kind' => 'movie', 'original_title' => 'Le Film', 'tagline' => 'One night.', 'countries_json' => '["FR","BE"]', 'collection' => 'Night']);
        $this->seedTitle(2, 'Film', '/m/Film 2', ['kind' => 'movie', 'original_title' => 'Film']);

        $summary = $this->summary(1);

        self::assertSame(['Le Film', 'One night.', ['FR', 'BE'], 'Night'], [$summary->originalTitle, $summary->tagline, $summary->countries, $summary->collection]);
        self::assertSame(['', '', [], ''], [$this->summary(2)->originalTitle, $this->summary(2)->tagline, $this->summary(2)->countries, $this->summary(2)->collection]);
    }

    /**
     * Each breakdown counts files rather than tracks and reads its labels through
     * MediaTrackLabels, so two English tracks in one file count once and the codec id names
     * the subtitle format.
     */
    public function testTheBreakdownsCountFilesPerFormatAndLanguage(): void
    {
        $this->seedSeries();

        $summary = $this->summary(1);

        // A tie sorts by label.
        self::assertSame(['AVC 720p' => 1, 'HEVC 1080p' => 1], $summary->videoFormats);
        self::assertSame(['EAC3' => 2, 'AAC' => 1], $summary->audioFormats);
        self::assertSame(['SRT' => 2, 'PGS' => 1], $summary->subtitleFormats);
        self::assertSame(['EN' => 2, 'TL' => 1], $summary->audioLanguages);
        self::assertSame(['EN' => 2], $summary->subtitleLanguages);
    }

    /** One live and one deleted file: two seasons' worth of entries, two tracks each. */
    private function seedSeries(): void
    {
        $this->seedTitle(1, 'Trese', '/media/tv/Trese (2021)', [
            'kind' => 'series',
            'release_year' => 2021,
            'status' => 'ended',
            'studio' => 'Netflix',
            'release_date' => '2021-06-10',
            'duration' => 1740.0,
        ]);
        foreach ([100, 101, 102] as $fileId) {
            $this->seedFile($fileId, 1, '/media/tv/Trese (2021)/e' . $fileId . '.mkv', $fileId === 102 ? '2026-09-01 00:00:00' : null);
            $this->seedGeneral($fileId, 'Matroska', 1800.0);
        }

        $now = '2026-08-31 00:00:00';
        $this->insert('media_volumes', ['id' => 1, 'media_title_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([1, 2] as $number) {
            $this->insert('media_entries', [
                'id' => $number, 'media_volume_id' => 1, 'media_title_id' => 1, 'number' => $number,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->insert('media_entry_items', ['media_entry_id' => $number, 'media_item_id' => 10, 'media_title_id' => 1, 'position' => $number, 'created_at' => $now]);
        }

        $this->insert('mediainfo_video_tracks', ['media_file_id' => 100, 'format' => 'HEVC', 'width' => 1920, 'height' => 1080]);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 101, 'format' => 'AVC', 'width' => 1280, 'height' => 720]);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 102, 'format' => 'AV1', 'width' => 3840, 'height' => 2160]);

        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 100, 'format' => 'E-AC-3', 'language_normalized' => 'EN']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 100, 'format' => 'E-AC-3', 'language_normalized' => 'TL']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 101, 'format' => 'E-AC-3', 'language_normalized' => 'EN']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 101, 'format' => 'AAC', 'language_normalized' => 'EN']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 102, 'format' => 'FLAC', 'language_normalized' => 'JA']);

        $this->insert('mediainfo_text_tracks', ['media_file_id' => 100, 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'language_normalized' => 'EN']);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 100, 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'language_normalized' => 'EN']);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 101, 'format' => 'PGS', 'codec_id' => 'S_HDMV/PGS', 'language_normalized' => 'EN']);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 101, 'format' => 'SubRip', 'codec_id' => null, 'language_normalized' => 'EN']);
    }

    private function summary(int $titleId): TitleDetailsSummary
    {
        $result = $this->repository->fetchSummary($titleId);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $summary = $result->getValue();
        self::assertInstanceOf(TitleDetailsSummary::class, $summary);

        return $summary;
    }

    /**
     * A title held at another title names that folder and its media manager, and the holder
     * counts the files the media manager does not list by reason.
     */
    public function testAHeldTitleNamesTheHolderAndTheHolderCountsItsUnlistedFiles(): void
    {
        $now = '2026-11-17 00:00:00';
        $this->seedTitle(1, 'Alive', '/music/BigBang/Alive', ['kind' => 'album']);
        $this->seedTitle(2, 'Alive', '/music/BigBang/Alive (Deluxe)', ['kind' => 'album']);
        $this->seedFile(100, 1, '/music/BigBang/Alive/01.flac');
        $this->seedFile(101, 1, '/music/BigBang/Alive/02.flac');
        $this->seedFile(102, 1, '/music/BigBang/Alive/cover.jpg');
        $this->insert('connections', ['id' => 1, 'config_key' => 'lidarr-1', 'name' => 'Lidarr', 'type' => 'lidarr']);
        $this->insert('mediamanager_titles', ['media_title_id' => 1, 'connection_id' => 1, 'service' => 'lidarr', 'remote_id' => '7', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('mediamanager_files', ['media_file_id' => 100, 'connection_id' => 1, 'service' => 'lidarr', 'remote_file_id' => '70', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('mediamanager_title_absences', ['media_title_id' => 2, 'probed_at' => $now, 'held_by_media_title_id' => 1]);

        $holder = $this->summary(1);
        self::assertSame(['', '', ['Lidarr' => ['held_here' => 1]]], [$holder->heldAt, $holder->heldBy, $holder->unlisted]);

        $held = $this->summary(2);
        self::assertSame(['/music/BigBang/Alive', 'Lidarr', []], [$held->heldAt, $held->heldBy, $held->unlisted]);
    }

    /** A file with no reason counts as owed while the owed reads still read its title. */
    public function testAnUnlistedFileIsOwedOnlyWhileTheTitleIsOwedARead(): void
    {
        $now = '2026-11-17 00:00:00';
        $this->seedTitle(1, 'Show', '/tv/Show', ['kind' => 'series']);
        $this->seedFile(100, 1, '/tv/Show/Show S01E01.mkv');
        $this->insert('media_volumes', ['id' => 5, 'media_title_id' => 1, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 10, 'media_volume_id' => 5, 'media_title_id' => 1, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entry_items', ['media_entry_id' => 10, 'media_item_id' => 10, 'media_title_id' => 1, 'position' => 1, 'created_at' => $now]);
        $this->insert('connections', ['id' => 1, 'config_key' => 'sonarr-1', 'name' => 'Sonarr', 'type' => 'sonarr']);
        $this->insert('mediamanager_titles', ['media_title_id' => 1, 'connection_id' => 1, 'service' => 'sonarr', 'remote_id' => '7', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('mediamanager_entries', ['media_entry_id' => 10, 'connection_id' => 1, 'service' => 'sonarr', 'created_at' => $now, 'updated_at' => $now]);

        self::assertSame([['Sonarr' => ['' => 1]], false], [$this->summary(1)->unlisted, $this->summary(1)->owedRead]);

        self::assertTrue($this->db->exec("INSERT INTO runtime.mediamanager_owed_reads (title_path, owed_at, reads) VALUES ('/tv/Show', '$now', 1)"));
        self::assertTrue($this->summary(1)->owedRead);
    }

    /** Album labels count live files and break ties by label. */
    public function testAlbumLabelsAndTitleFactsReachTheSummary(): void
    {
        $this->seedTitle(1, 'Album', '/music/Album', [
            'kind' => 'album', 'release_year' => 2020, 'status' => 'released',
            'release_date' => '2020-02-03', 'original_language' => 'en',
            'certification' => 'PG', 'duration' => 120.5,
        ]);
        foreach ([100 => 'Zulu', 101 => 'Alpha', 102 => 'Alpha', 103 => 'Zulu', 104 => 'Deleted', 105 => 'Deleted', 106 => 'Deleted'] as $id => $label) {
            $this->seedFile($id, 1, '/music/Album/' . $id . '.flac', $id >= 104 ? '2026-10-01 00:00:00' : null);
            $this->insert('mediainfo_music_tags', ['media_file_id' => $id, 'label' => $label]);
        }
        $summary = $this->summary(1);
        self::assertSame('Alpha', $summary->musicLabel);
        self::assertSame([1, 'album', '2020', '2026-08-31 00:00:00', 'released', '2020-02-03', 'en', 'PG', 120.5], [
            $summary->id, $summary->kind, $summary->releaseYear, $summary->createdAt, $summary->status,
            $summary->releaseDate, $summary->originalLanguage, $summary->certification, $summary->runtime,
        ]);
        self::assertSame([4, 4096, 0.0, 0, 0, [], [], [], [], []], [
            $summary->fileCount, $summary->totalSize, $summary->totalDuration, $summary->groupCount, $summary->memberCount,
            $summary->videoFormats, $summary->audioFormats, $summary->subtitleFormats, $summary->audioLanguages, $summary->subtitleLanguages,
        ]);
        self::assertTrue($this->db->exec("UPDATE mediainfo_music_tags SET label = ''"));
        self::assertSame('', $this->summary(1)->musicLabel);
        self::assertTrue($this->repository->fetchSummary(0)->isInvalidArgumentFailure());
        self::assertTrue($this->repository->fetchSummary(99)->isFileNotFoundFailure());
    }

}
