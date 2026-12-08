<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\Core\Utils\RowCast;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Tabularr numbers a series by TheTVDB's stored order where Sonarr's order answered the chain, where a
 * person chose one of TheTVDB's orders and none of TMDB's, and where TMDB holds no episodes, and by
 * TMDB's stored order otherwise.
 */
final class MetadataProviderNumberingRowTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-07 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return iterable<string, array{0: string|null, 1: string|null, 2: bool, 3: string}> */
    public static function series(): iterable
    {
        // TMDB's source, or null for no TMDB row, TheTVDB's source, or null for no TheTVDB row, whether TMDB holds episodes, and the provider that numbers the series.
        yield "Sonarr's order on both" => ['media_manager', 'media_manager', true, 'thetvdb'];
        yield "Sonarr's order on TheTVDB and none stored on TMDB" => [null, 'media_manager', true, 'thetvdb'];
        yield "a person's TMDB order" => ['user', 'media_manager', true, 'themoviedb'];
        yield "a person's TheTVDB order" => ['media_manager', 'user', true, 'thetvdb'];
        yield "a person's order on both" => ['user', 'user', true, 'themoviedb'];
        yield "a media server's TMDB episode group" => ['media_server', 'media_manager', true, 'themoviedb'];
        yield 'the default order' => ['default', 'default', true, 'themoviedb'];
        yield "the library's order" => ['library', 'library', true, 'themoviedb'];
        yield 'no TMDB episodes' => ['default', 'default', false, 'thetvdb'];
        yield 'no TheTVDB row' => ['media_manager', null, true, 'themoviedb'];
        yield 'no row at all' => [null, null, true, 'themoviedb'];
    }

    #[DataProvider('series')]
    public function testTheRuleNamesTheProviderTabularrNumbersASeriesBy(?string $tmdb, ?string $tvdb, bool $tmdbEpisodes, string $expected): void
    {
        if ($tmdb !== null || $tvdb === null) {
            $this->row(3, 'themoviedb', $tmdb, $tmdbEpisodes);
        }
        if ($tvdb !== null) {
            $this->row(4, 'thetvdb', $tvdb, true);
        }

        self::assertSame($expected, $this->numberedBy());
    }

    public function testATheTvdbRowWithoutEpisodesNeverNumbersTheSeries(): void
    {
        $this->row(3, 'themoviedb', 'media_manager', true);
        $this->row(4, 'thetvdb', 'media_manager', false);

        self::assertSame('themoviedb', $this->numberedBy());
    }

    public function testATheTvdbConnectionThatIsOffNeverNumbersTheSeries(): void
    {
        $this->row(3, 'themoviedb', 'media_manager', true);
        $this->row(4, 'thetvdb', 'media_manager', true);
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 4');

        self::assertSame('themoviedb', $this->numberedBy());
    }

    /**
     * TheTVDB's row fetched before its source was recorded says `default`, while TMDB's row says the
     * order came from Sonarr. Sonarr's source read from TMDB's row counts where TheTVDB's row already
     * holds the same kind of order, and not where it holds another.
     */
    public function testSonarrsSourceOnTmdbsRowCountsWhereTheTvdbsRowHoldsTheSameKindOfOrder(): void
    {
        $this->row(3, 'themoviedb', 'media_manager', true);
        $this->row(4, 'thetvdb', 'default', true);

        self::assertSame('thetvdb', $this->numberedBy(), 'Both rows hold Aired.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'dvd' WHERE service = 'thetvdb'");

        self::assertSame('themoviedb', $this->numberedBy(), "TheTVDB's row holds DVD, which is not Sonarr's Aired.");
    }

    private function row(int $connectionId, string $service, ?string $source, bool $episodes): void
    {
        $sourceSql = $source === null ? 'NULL' : "'" . $source . "'";
        $fetched = $episodes ? "'" . self::NOW . "'" : 'NULL';
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_source, episodes_fetched_at, created_at, updated_at)
            VALUES (1, {$connectionId}, '{$service}', '9', 'source_id', '" . self::NOW . "', 'aired', {$sourceSql}, {$fetched}, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function numberedBy(): string
    {
        $row = $this->rows("SELECT CASE WHEN " . MetadataProviderNumberingRow::byTvdbSql('p', 'v') . " THEN 'thetvdb' ELSE 'themoviedb' END AS service,
                                   " . MetadataProviderNumberingRow::byTvdbSql('p', 'v') . " AS by_tvdb
              FROM media_titles mt
              LEFT JOIN metadataprovider_titles p ON p.id = " . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', "'themoviedb'") . "
              LEFT JOIN metadataprovider_titles v ON v.id = " . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', "'thetvdb'") . '
             WHERE mt.id = 1')[0];
        self::assertContains(RowCast::nullableInt($row['by_tvdb']), [0, 1], 'The rule is never NULL.');

        return RowCast::string($row['service']);
    }
}
