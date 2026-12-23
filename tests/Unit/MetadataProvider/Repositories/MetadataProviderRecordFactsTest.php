<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * What the comparison of a Matched view of Metadata Matches reads of each provider's record: the
 * title, the year, the runtime, the original language, the IDs the record links, and the episodes
 * of each season. When two connections of one provider hold a title, the first that is on answers,
 * as on every other page of the title, and a record with no provider ID is not a match.
 */
final class MetadataProviderRecordFactsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-02 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (3, 'tvdb-3', 'TheTVDB', 'thetvdb', 0), (4, 'tvdb-4', 'TheTVDB 2', 'thetvdb', 1), (5, 'tmdb-5', 'TMDB', 'themoviedb', 1)");
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/Show {$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->record(1, 3, 'thetvdb', '111', 'Dark (off)', 2016, 3000.0, 'eng', ['tvdb_id' => '111']);
        $this->record(1, 4, 'thetvdb', '334824', 'Dark', 2017, 3360.0, 'deu', ['tvdb_id' => '334824', 'tmdb_id' => '70523', 'imdb_id' => 'tt5753856']);
        $this->record(1, 5, 'themoviedb', '70523', 'Dark', 2017, null, 'de', ['tmdb_id' => '70523', 'tvdb_id' => '0']);
        $this->record(2, 5, 'themoviedb', '', 'Not matched', null, null, '', []);
        foreach ([[1, 10], [2, 8], [3, 8]] as [$season, $episodes]) {
            $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, episode_count, fetched_at, created_at, updated_at)
                         VALUES (1, 4, 'thetvdb', {$season}, {$episodes}, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testEachMatchedRecordAnswersFromTheFirstConnectionThatIsOn(): void
    {
        $facts = $this->repository()->recordFacts([1, 2, 1]);

        self::assertTrue($facts->isSuccess(), $facts->getMessage());
        self::assertEquals(
            [
                1 => [
                    'thetvdb' => new ProviderRecordFacts('334824', 'Dark', 2017, 3360.0, 'deu', ['tvdb_id' => '334824', 'tmdb_id' => '70523', 'imdb_id' => 'tt5753856'], [1 => 10, 2 => 8, 3 => 8]),
                    'themoviedb' => new ProviderRecordFacts('70523', 'Dark', 2017, null, 'de', ['tmdb_id' => '70523'], []),
                ],
            ],
            $facts->getValue(),
            'Connection 3 is off, so connection 4 answers for TVDB; an ID of 0 is no ID; title 2 holds no match.',
        );
    }

    /**
     * A record's runtime is the median runtime of its episodes on the same connection, specials and
     * episodes with no runtime left out, and the record says so. A record none of whose episodes has a
     * runtime keeps its own.
     */
    public function testARecordTakesTheMedianRuntimeOfItsEpisodes(): void
    {
        foreach ([[0, 1, 600.0], [1, 1, 3000.0], [1, 2, 3600.0], [1, 3, 3360.0], [2, 1, null], [2, 2, 2400.0]] as [$season, $episode, $duration]) {
            $this->exec(sprintf(
                "INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, duration, fetched_at, created_at, updated_at)
                 VALUES (1, 5, 'themoviedb', %d, %d, '%d', %s, '%s', '%s', '%s')",
                $season,
                $episode,
                $season * 100 + $episode,
                $duration === null ? 'NULL' : (string) $duration,
                self::NOW,
                self::NOW,
                self::NOW,
            ));
        }
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, duration, fetched_at, created_at, updated_at)
                     VALUES (1, 4, 'thetvdb', 1, 1, '9', 9000.0, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        $facts = $this->repository()->recordFacts([1])->getValue()[1] ?? [];
        $tmdb = $facts['themoviedb'] ?? null;
        $tvdb = $facts['thetvdb'] ?? null;

        self::assertSame([3360.0, true], [$tmdb?->runtimeSeconds, $tmdb?->runtimeOfEpisodes], 'Of 2400, 3000, 3360, and 3600 seconds, the longer of the two in the middle, because an episode has that length.');
        self::assertSame([9000.0, true], [$tvdb?->runtimeSeconds, $tvdb?->runtimeOfEpisodes], 'The episodes stand before a runtime of its own.');
        $this->exec('DELETE FROM metadataprovider_entries WHERE connection_id = 4');
        $own = $this->repository()->recordFacts([1])->getValue()[1]['thetvdb'] ?? null;
        self::assertSame([3360.0, false], [$own?->runtimeSeconds, $own?->runtimeOfEpisodes]);
    }

    public function testNoTitleReadsNothing(): void
    {
        self::assertSame([], $this->repository()->recordFacts([])->getValue());
    }

    /** @param array<string, string> $ids */
    private function record(int $titleId, int $connectionId, string $service, string $providerId, string $title, ?int $year, ?float $duration, string $language, array $ids): void
    {
        $value = static fn(string|int|float|null $v): string => $v === null ? 'NULL' : (is_string($v) ? "'" . str_replace("'", "''", $v) . "'" : (string) $v);
        $this->exec(sprintf(
            "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, duration, original_language_code, tvdb_id, tmdb_id, imdb_id, created_at, updated_at)
             VALUES (%d, %d, %s, %s, 'search', %s, %s, %s, %s, %s, %s, %s, '%s', '%s')",
            $titleId,
            $connectionId,
            $value($service),
            $value($providerId),
            $value($title),
            $value($year),
            $value($duration),
            $value($language),
            $value($ids['tvdb_id'] ?? null),
            $value($ids['tmdb_id'] ?? null),
            $value($ids['imdb_id'] ?? null),
            self::NOW,
            self::NOW,
        ));
    }

    private function repository(): MetadataProviderTitleRepository
    {
        return new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
    }
}
