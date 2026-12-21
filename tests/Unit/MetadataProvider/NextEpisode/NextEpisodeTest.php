<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\NextEpisode;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\MetadataProvider\NextEpisode\NextEpisodeFit;
use App\MetadataProvider\NextEpisode\NextEpisodeRepository;
use App\MetadataProvider\NextEpisode\NextEpisodeUpkeep;
use App\Web\Services\NextEpisodeWarning;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/** A series' next episode, held against the order Tabularr numbers the series by, and the warning of it. */
#[CoversClass(NextEpisodeUpkeep::class)]
#[CoversClass(NextEpisodeRepository::class)]
#[CoversClass(NextEpisode::class)]
#[CoversClass(NextEpisodeFit::class)]
#[CoversClass(NextEpisodeWarning::class)]
final class NextEpisodeTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-25 12:00:00';
    private const string TODAY = '2026-11-25';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-1', 'Plex', 'plex'), (3, 'tmdb-1', 'TMDB', 'themoviedb'), (4, 'sonarr-1', 'Sonarr', 'sonarr'), (5, 'tvdb-1', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_details (media_title_id, status) VALUES (1, 'continuing')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "'), (12, 1, 2, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * The day the warning names follows the date format of Settings, as every date Tabularr
     * shows does, and the stored text the Next Episode column sorts and filters by stays the
     * provider's `YYYY-MM-DD`.
     */
    public function testTheWarningNamesTheDayInTheDateFormatOfSettings(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-05']]);

        $this->refresh();

        self::assertSame('S02E13 on 2026-12-05', $this->stored()[0]);
        if (class_exists(\IntlDateFormatter::class)) {
            self::assertSame(
                'The next episode airs on Dec 5, 2026 as S02E13. TMDB Aired has it at S01E25.',
                $this->warning(dates: new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'en_US')),
            );
        }
        $relative = $this->warning(dates: new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC'));
        self::assertMatchesRegularExpression('/^The next episode airs (today|tomorrow|yesterday|in \d+ \w+|\d+ \w+ ago) as S02E13\. /', $relative);
    }

    public function testTheManagersNumberIsHeldAgainstTmdbsPlaceOfTheSameEpisode(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->managed(12, 14, '2026-12-12');
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-05'], [1, 26, '2026-12-12']]);

        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'other', 'S01E25', 'TMDB Aired'], $this->stored());
        self::assertSame('The next episode airs on 2026-12-05 as S02E13. TMDB Aired has it at S01E25.', $this->warning());
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '9', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame('The next episode airs on 2026-12-05 as S02E13. TMDB Aired has it at S01E25, so Plex will not match it by that number.', $this->warning());
    }

    public function testTheSameNumberWarnsOfNothing(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->list(3, 'themoviedb', [[2, 13, '2026-12-05']]);

        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'same', 'S02E13', 'TMDB Aired'], $this->stored());
        self::assertSame('', $this->warning());
    }

    public function testAnEpisodeTmdbDoesNotListSaysSo(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->list(3, 'themoviedb', [[2, 13, '2026-12-20']], 'absolute');

        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'missing', null, 'TMDB Absolute'], $this->stored());
        self::assertSame('The next episode airs on 2026-12-05 as S02E13. TMDB Absolute does not list it.', $this->warning());
    }

    public function testTheMapTellsTwoEpisodesOfOneDayApart(): void
    {
        $entry = $this->managed(12, 13, '2026-12-05');
        $this->managed(12, 14, '2026-12-05');
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-05'], [1, 26, '2026-12-05']]);
        $this->refresh();
        self::assertSame('missing', $this->stored()[1], 'Neither has the number, and the date says nothing.');

        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES ({$entry}, 'themoviedb', 'sure', '126', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->refresh();
        self::assertSame(['other', 'S01E26'], array_slice($this->stored(), 1, 2));
    }

    public function testWithoutAManagerTheTvdbNumbersTheFilesWhereTheyFitIt(): void
    {
        $this->list(5, 'thetvdb', [[2, 13, '2026-12-05']], fits: 1);
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-05']]);

        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'other', 'S01E25', 'TMDB Aired'], $this->stored());
    }

    /**
     * Sonarr numbers the files in TheTVDB's order, so a series whose order comes from Sonarr is
     * numbered by TheTVDB's order of that kind, and its next episode is held against TheTVDB's
     * place of it, through TheTVDB's row of the map. A person's TMDB order keeps it on TMDB's.
     */
    public function testASeriesOnSonarrsOrderIsHeldAgainstTheTvdbsOrder(): void
    {
        $entry = $this->managed(12, 13, '2026-12-05');
        $this->list(5, 'thetvdb', [[2, 13, '2026-12-05']], source: 'media_manager');
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-05']], source: 'media_manager');
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES ({$entry}, 'thetvdb', 'sure', '113', 1, '" . self::NOW . "', '" . self::NOW . "')");

        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'same', 'S02E13', 'TVDB Aired'], $this->stored());
        self::assertSame('', $this->warning());

        $this->exec("UPDATE metadataprovider_titles SET episode_order_source = 'user' WHERE service = 'themoviedb'");
        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'other', 'S01E25', 'TMDB Aired'], $this->stored(), "A person's TMDB order keeps the series on TMDB's.");
    }

    /** A series with TheTVDB's episodes and none of TMDB's is held against TheTVDB's order. */
    public function testASeriesWithoutTmdbsEpisodesIsHeldAgainstTheTvdbsOrder(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->list(5, 'thetvdb', [[1, 25, '2026-12-05']]);

        $this->refresh();

        self::assertSame(['S02E13 on 2026-12-05', 'other', 'S01E25', 'TVDB Aired'], $this->stored());
    }

    public function testWithoutEitherTmdbsNumberCountsOnlyWhereTheNewestFileStandsAtIt(): void
    {
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-05']]);
        $this->refresh();
        self::assertSame([null, null, null, null], $this->stored());

        $this->exec(EpisodeMapRows::set(['newest_episode_fits' => 1]));
        $this->refresh();
        self::assertSame(['S01E25 on 2026-12-05', 'same', 'S01E25', 'TMDB Aired'], $this->stored());
    }

    public function testASpecialIsNoNextEpisode(): void
    {
        $this->managed(10, 5, '2026-12-01');
        $this->managed(12, 13, '2026-12-05');
        $this->list(3, 'themoviedb', [[0, 5, '2026-12-01'], [2, 13, '2026-12-05']]);

        $this->refresh();

        self::assertSame('S02E13 on 2026-12-05', $this->stored()[0]);
    }

    public function testAnEpisodeThatAiredIsTakenUpWithoutItsTitleBeingMerged(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->managed(12, 14, '2026-12-12');
        $this->list(3, 'themoviedb', [[2, 13, '2026-12-05'], [2, 14, '2026-12-12']]);
        $this->refresh();

        self::assertTrue($this->upkeep()->refresh([], '2026-12-06')->isSuccess());

        self::assertSame('S02E14 on 2026-12-12', $this->stored()[0]);
        self::assertTrue($this->upkeep()->refresh([], '2026-12-13')->isSuccess());
        self::assertSame([null, null, null, null], $this->stored(), 'None is announced.');
    }

    public function testNothingIsWrittenWhereNothingChanged(): void
    {
        $this->managed(12, 13, '2026-12-05');
        $this->list(3, 'themoviedb', [[2, 13, '2026-12-05']]);
        self::assertSame(1, $this->upkeep()->refresh([1], self::TODAY)->getValue());

        self::assertSame(0, $this->upkeep()->refresh([1], self::TODAY)->getValue());
    }

    public function testTheWarningComesThirtyDaysBeforeForAContinuingSeriesUntilAPersonHidesIt(): void
    {
        $this->managed(12, 13, '2026-12-25');
        $this->list(3, 'themoviedb', [[1, 25, '2026-12-25']]);
        $this->refresh();

        self::assertNotSame('', $this->warning('2026-11-25'));
        self::assertSame('', $this->warning('2026-11-24'), 'Thirty-one days before.');
        self::assertSame('', $this->warning('2026-12-26'), 'It aired.');
        $this->exec("UPDATE media_title_details SET status = 'ended'");
        self::assertSame('', $this->warning());
        $this->exec("UPDATE media_title_details SET status = 'continuing'");
        self::assertTrue($this->warnings()->hide(1)->isSuccess());
        self::assertSame('', $this->warning());
    }

    public function testEachFitHasAName(): void
    {
        self::assertSame(['same' => 'Same Number', 'other' => 'Another Number', 'missing' => 'Not in the Order'], NextEpisodeFit::labels());
    }

    private function managed(int $volumeId, int $number, string $date): int
    {
        $id = 100 * $volumeId + $number;
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$volumeId}, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, remote_id, release_date, created_at, updated_at) VALUES ({$id}, 4, 'sonarr', '{$id}', '{$date}', '" . self::NOW . "', '" . self::NOW . "')");

        return $id;
    }

    /** @param list<array{0: int, 1: int, 2: string}> $episodes Season, number, and date. The id is 100 and the number. */
    private function list(int $connectionId, string $service, array $episodes, string $order = 'aired', int $fits = 0, string $source = 'default'): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_fetched_at, episode_order, episode_order_source, created_at, updated_at)
            VALUES (1, {$connectionId}, '{$service}', '9', 'search', '" . self::NOW . "', '{$order}', '{$source}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => $fits], "media_title_id = 1 AND connection_id = {$connectionId}"));
        foreach ($episodes as [$season, $number, $date]) {
            $id = 100 + $number;
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, provider_id, air_date, fetched_at, created_at, updated_at)
                VALUES (1, {$connectionId}, '{$service}', {$season}, {$number}, 1, '{$id}', '{$date}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    private function refresh(): void
    {
        $refreshed = $this->upkeep()->refresh([1], self::TODAY);
        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
    }

    /** @return list<mixed> */
    private function stored(): array
    {
        return array_values($this->rows('SELECT next_episode, next_episode_fit, next_episode_place, next_episode_order FROM media_title_details')[0]);
    }

    private function warning(string $today = self::TODAY, ?DateFormatter $dates = null): string
    {
        $warning = $this->warnings()->for(1, $dates ?? new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'), new DateTimeImmutable($today));
        self::assertTrue($warning->isSuccess(), $warning->getMessage());

        return $warning->getValue();
    }

    private function warnings(): NextEpisodeWarning
    {
        return new NextEpisodeWarning($this->repository(), $this->upkeep(), new EpisodeRenameRepository($this->main, $this->factory, $this->logger));
    }

    private function upkeep(): NextEpisodeUpkeep
    {
        $titles = [];
        foreach (['themoviedb' => ExternalIdScheme::Tmdb, 'thetvdb' => ExternalIdScheme::Tvdb] as $type => $scheme) {
            $titles[$type] = self::createStub(MetadataProviderTitles::class);
            $titles[$type]->method('idScheme')->willReturn($scheme);
        }

        return new NextEpisodeUpkeep($this->repository(), new MetadataProviderTitlesRegistry($titles));
    }

    private function repository(): NextEpisodeRepository
    {
        return new NextEpisodeRepository($this->main, $this->logger, $this->factory);
    }
}
