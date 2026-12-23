<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Library\Identity\MediaItemKind;
use App\MetadataProvider\Matching\MatchDetail;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchLookup;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Matching\MatchVerdict;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** What the matcher and the comparisons with a provider's record read of a title and its files. */
final class MatchEvidenceRepositoryTest extends LibraryMutationDatabaseTest
{
    /**
     * OWNER-IN-TABULARR-NAMES-SOURCE: each title's sources come back the most first, keyed by
     * title, and a title whose sources were never counted comes back with none.
     */
    public function testTheMetadataSourcesOfEachTitleComeBackTheMostFirst(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES (1, 'One', 'one', '/tv/One', 'series', '2026-12-06', '2026-12-06'), (2, 'Two', 'two', '/tv/Two', 'series', '2026-12-06', '2026-12-06'), (3, 'Three', 'three', '/tv/Three', 'series', '2026-12-06', '2026-12-06')");
        $this->exec("INSERT INTO media_title_details (media_title_id, metadata_sources_json) VALUES (1, '{\"sonarr\":14,\"themoviedb\":6}'), (2, NULL)");

        $read = (new MatchEvidenceRepository($this->main, $this->logger, $this->factory))->metadataSources([1, 2, 3]);

        self::assertTrue($read->isSuccess());
        self::assertSame([1 => ['sonarr' => 14, 'themoviedb' => 6]], $read->getValue());
        self::assertSame([], (new MatchEvidenceRepository($this->main, $this->logger, $this->factory))->metadataSources([])->getValue());
    }

    /**
     * A film's runtime is its longest video file, and a series' runtime is the median of the files
     * that hold an episode. An extra, a side file, a file nothing identified, and a deleted file
     * never move either one, and each is long enough here to change the answer if it counted.
     */
    public function testTheRuntimeComesFromAFilmsVideosAndTheFilesThatHoldAnEpisode(): void
    {
        $this->seedFilmAndSeries();

        $evidence = $this->evidence([1 => MediaKind::Movie, 2 => MediaKind::Series, 3 => MediaKind::Series]);

        self::assertSame(7200.0, $evidence[1]->runtimeSeconds, 'The longer of the film\'s two video files.');
        self::assertSame(2700.0, $evidence[2]->runtimeSeconds, 'The median of the three episode files.');
        self::assertNull($evidence[3]->runtimeSeconds, 'A series whose one video holds no episode has no runtime.');
    }

    /** A candidate whose runtime is far from the files' waits for a person, and one whose runtime fits is accepted. */
    public function testACandidateWhoseRuntimeIsFarOffIsNotAcceptedByItself(): void
    {
        $this->seedFilmAndSeries();
        $evidence = $this->evidence([2 => MediaKind::Series])[2];

        $far = self::verdict($evidence, 1320.0);
        self::assertSame(0.0, $far->top()?->signal(MatchSignal::Runtime));
        self::assertFalse(self::accepted($far), 'An episode of 22 minutes is not one of 45.');

        $near = self::verdict($evidence, 2700.0);
        self::assertSame(1.0, $near->top()?->signal(MatchSignal::Runtime));
        self::assertTrue(self::accepted($near), 'The same candidate with the files\' runtime is accepted.');
    }

    /**
     * @param array<int, MediaKind> $kinds
     * @return array<int, MatchEvidence>
     */
    private function evidence(array $kinds): array
    {
        $read = (new MatchEvidenceRepository($this->main, $this->logger, $this->factory))->evidence($kinds);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /** The matcher's verdict on a series found one year off, whose one candidate has the runtime given. */
    private static function verdict(MatchEvidence $evidence, float $runtime): MatchVerdict
    {
        $lookup = self::createStub(MatchLookup::class);
        $lookup->method('retries')->willReturn([]);
        $lookup->method('search')->willReturn([[new MetadataProviderCandidate('9', MediaKind::Series, 'Harbor Lights', 'Harbor Lights', 2011, 'en')]]);
        $lookup->method('details')->willReturn([new MatchDetail('9', 'Harbor Lights', 'Harbor Lights', 2011, 'en', [], $runtime, [1 => 3])]);

        return (new MetadataProviderMatcher())->matchMany([MatchQuery::fromFolder(MediaKind::Series, '/tv/Harbor Lights (2010)', $evidence)], $lookup)[0];
    }

    private static function accepted(MatchVerdict $verdict): bool
    {
        return $verdict->accepts(
            SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE,
            SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN,
            SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR,
        );
    }

    /**
     * A film of two video files, a series of three episodes, and a series whose one video nothing
     * identified. The film and the first series each hold files that must not count as well.
     */
    private function seedFilmAndSeries(): void
    {
        $now = '2026-12-22 00:00:00';
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES
            (1, 'Film', 'film', '/movies/Film (2010)', 'movie', '{$now}', '{$now}'),
            (2, 'Harbor Lights', 'harbor lights', '/tv/Harbor Lights (2010)', 'series', '{$now}', '{$now}'),
            (3, 'Unplaced', 'unplaced', '/tv/Unplaced', 'series', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_extras (id, media_title_id, extra_key, created_at, updated_at) VALUES (1, 1, 'trailers/making of', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 2, 1, '{$now}', '{$now}')");
        foreach ([1, 2, 3] as $episode) {
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$episode}, 1, 2, {$episode}, '{$now}', '{$now}')");
        }

        $this->seedFile(1, 1, 5400.0);
        $this->seedFile(2, 1, 7200.0);
        $this->seedFile(3, 1, 9000.0, kind: MediaItemKind::EXTRA, extra: 1);
        $this->seedFile(4, 1, 9000.0, kind: MediaItemKind::COMPANION, video: 2);
        $this->seedFile(5, 1, 9000.0, deleted: true);

        $this->seedFile(11, 2, 2640.0, episode: 1);
        $this->seedFile(12, 2, 2700.0, episode: 2);
        $this->seedFile(13, 2, 2760.0, episode: 3);
        // Two of each, because one short file more leaves the median of three where it is.
        $this->seedFile(14, 2, 60.0);
        $this->seedFile(15, 2, 60.0);
        $this->seedFile(16, 2, 60.0, episode: 1, kind: MediaItemKind::COMPANION, video: 11);
        $this->seedFile(17, 2, 60.0, episode: 2, kind: MediaItemKind::COMPANION, video: 12);
        $this->seedFile(18, 2, 60.0, episode: 1, deleted: true);
        $this->seedFile(19, 2, 60.0, episode: 2, deleted: true);

        $this->seedFile(21, 3, 60.0);
    }

    /** One file on a line of its own, read as a video of the length given. */
    private function seedFile(int $id, int $title, float $duration, ?int $episode = null, string $kind = MediaItemKind::MEDIA, ?int $extra = null, ?int $video = null, bool $deleted = false): void
    {
        $now = '2026-12-22 00:00:00';
        $extraKey = $extra === null ? 'NULL' : "'trailers/making of'";
        $extraId = $extra ?? 'NULL';
        $deletedAt = $deleted ? "'{$now}'" : 'NULL';
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, extra_key, media_title_extra_id, created_at, updated_at) VALUES ({$id}, {$title}, '{$kind}', {$extraKey}, {$extraId}, '{$now}', '{$now}')");
        if ($episode !== null) {
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$episode}, {$id}, {$title}, 1, '{$now}')");
        }
        if ($video !== null) {
            $this->exec("UPDATE media_items SET video_item_id = {$video} WHERE id = {$id}");
        }
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES ({$id}, {$id}, '/seed/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 1, '{$now}', {$deletedAt})");
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration, video_count) VALUES ({$id}, 1, 1, 'Matroska', {$duration}, 1)");
    }
}
