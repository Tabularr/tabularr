<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\Connections\Registry\ConnectionRole;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Web\Query\MediaTableJoins;
use PHPUnit\Framework\TestCase;

/**
 * The metadata provider groups fold over the provider types, so a new provider reaches both
 * builders with no edit, and their keys never parse as a media server's or collide with an alias.
 */
final class MetadataProviderColumnGroupsTest extends TestCase
{
    /**
     * Last Fetched is a date the table shows in the person's format, as File Added is, and a filter
     * compares it as an instant, where it used to show the stored UTC text and compare as words.
     */
    public function testLastFetchedIsADateInThePersonsFormat(): void
    {
        foreach (MetadataProviderColumnGroups::types() as $type) {
            $key = $type . '_title.fetched_at';
            $column = array_values(array_filter(MediaColumnReferenceCatalog::columns(), static fn(array $c): bool => ($c['key'] ?? '') === $key))[0] ?? [];
            self::assertSame('Last Fetched', $column['label'] ?? null, $key);
            $display = $column['display'] ?? null;
            self::assertIsArray($display, $key);
            self::assertSame('unix_timestamp', $display['type'] ?? null, $key);
            self::assertStringContainsString("strftime('%s', ", MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$key])[0] ?? '', $key);
            self::assertTrue(MediaTableMetadata::filterFields()[$key]['datetime_canonical'] ?? false, $key);
        }
    }

    /** Match Score shows as the number from 0 to 1 it is, with two decimals, as the detail panel shows it. */
    public function testMatchScoreShowsAsTheNumberItIs(): void
    {
        foreach (MetadataProviderColumnGroups::types() as $type) {
            $key = $type . '_title.match_score';
            $column = array_values(array_filter(MediaColumnReferenceCatalog::columns(), static fn(array $c): bool => ($c['key'] ?? '') === $key))[0] ?? [];
            $display = $column['display'] ?? null;
            self::assertIsArray($display, $key);
            self::assertSame('decimal', $display['type'] ?? null, $key);
            self::assertSame('decimal_2', $column['default_format'] ?? null, $key);
        }
    }

    /** The fields that say what a title was asked with read as plain words. */
    public function testTheFieldsOfWhatATitleWasAskedWithReadAsPlainWords(): void
    {
        $filters = MediaTableMetadata::filterFields();
        foreach (MetadataProviderColumnGroups::types() as $type) {
            self::assertSame('Requested Language', $filters[$type . '_title.asked_language']['label'] ?? null);
            self::assertSame('Requested Country', $filters[$type . '_title.asked_country']['label'] ?? null);
            self::assertSame('Fetched With Your API Key', $filters[$type . '_title.own_key']['label'] ?? null);
        }
    }

    /**
     * TMDB and TheTVDB each hold movies and series and no album, so the Sources section counts
     * both kinds for each, and a type that is not a provider covers nothing.
     */
    public function testEachProviderCoversTheMoviesAndTheSeriesAndNoAlbum(): void
    {
        self::assertSame(['movie', 'series'], MetadataProviderColumnGroups::titleKinds('themoviedb'));
        self::assertSame(['movie', 'series'], MetadataProviderColumnGroups::titleKinds('thetvdb'));
        self::assertSame([], MetadataProviderColumnGroups::titleKinds('sonarr'));
    }

    public function testEveryProviderTypeHasATitleADetailsASeasonAnEpisodeAndAMatchGroup(): void
    {
        $keys = array_column(MetadataProviderColumnGroups::allGroups(), 'key');
        $expected = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            array_push($expected, $type . '_title', $type . '_details', $type . '_volume', $type . '_entry', $type . '_match');
        }

        self::assertNotSame([], $expected);
        self::assertSame($expected, $keys);
        $filterGroups = array_column(MediaTableMetadata::filterBuilderCatalog(), 'label', 'group');
        foreach ($keys as $key) {
            // A group with no columns shows no group in the builders.
            $parsed = MetadataProviderColumnGroups::parse($key);
            if ($parsed === null || MetadataProviderColumnGroups::columnsOf($parsed['type'], $parsed['grain']) === []) {
                self::assertArrayNotHasKey($key, $filterGroups, $key);
                continue;
            }
            self::assertArrayHasKey($key, $filterGroups, $key);
            self::assertArrayHasKey($key, MediaColumnReferenceCatalog::groupColumns(), $key);
            self::assertSame(MediaColumnReferenceCatalog::groupLabel($key), $filterGroups[$key]);
            self::assertNull(MediaServerColumnGroups::parse($key), $key . ' parsed as a media server group.');
        }
    }

    /**
     * A provider's groups list only the facts its provider answers, so TheTVDB shows no vote count
     * and TMDB no air days, in the column picker and the filter builder alike, and every fact one of
     * them answers is in its group.
     */
    public function testEachProvidersGroupsListTheFactsItsProviderAnswers(): void
    {
        $columns = MediaColumnReferenceCatalog::groupColumns();
        $filters = MediaTableMetadata::filterFields();
        $tmdbOnly = ['title' => ['vote_count', 'season_count', 'series_kind', 'in_production', 'homepage', 'collection_id', 'video', 'softcore', 'rating_tmdb', 'collection'], 'volume' => ['rating_tmdb'], 'entry' => ['production_code', 'rating_tmdb', 'vote_count']];
        $tvdbOnly = ['title' => ['eidr_id', 'box_office_us', 'default_order_kind', 'order_randomized', 'slug', 'airs_days', 'airs_time'], 'entry' => ['airs_before_season', 'airs_before_episode', 'airs_after_season', 'is_movie']];
        $both = ['title' => ['networks', 'wikidata_id', 'last_air_date', 'next_air_date', 'production_countries', 'budget', 'box_office'], 'entry' => ['finale_kind']];

        foreach (['themoviedb' => [$tmdbOnly, $tvdbOnly], 'thetvdb' => [$tvdbOnly, $tmdbOnly]] as $type => [$own, $other]) {
            foreach ([$own, $both] as $kept) {
                foreach ($kept as $grain => $fields) {
                    foreach ($fields as $field) {
                        self::assertContains($field, $columns[$type . '_' . $grain], $type . '_' . $grain . '.' . $field);
                        self::assertArrayHasKey($type . '_' . $grain . '.' . $field, $filters);
                    }
                }
            }
            foreach ($other as $grain => $fields) {
                foreach ($fields as $field) {
                    self::assertNotContains($field, $columns[$type . '_' . $grain], $type . '_' . $grain . '.' . $field);
                    self::assertArrayNotHasKey($type . '_' . $grain . '.' . $field, $filters);
                }
            }
        }
    }

    /** A fact stored as a small number shows the name a person reads in the cells and the builders. */
    public function testAFactStoredAsANumberCarriesItsNames(): void
    {
        $filters = MediaTableMetadata::filterFields();

        $kinds = $filters['themoviedb_title.series_kind']['value_labels'] ?? null;
        $orders = $filters['thetvdb_title.default_order_kind']['value_labels'] ?? null;
        self::assertIsArray($kinds);
        self::assertIsArray($orders);
        self::assertSame('Talk Show', $kinds[5] ?? null);
        self::assertSame('Alternate Order 2', $orders[7] ?? null);
        self::assertSame(['0' => 'Not a Finale', '1' => 'Mid-Season Finale', '2' => 'Season Finale', '3' => 'Series Finale'], $filters['thetvdb_entry.finale_kind']['value_labels'] ?? null);
    }

    public function testTheLabelsAliasesAndParseOfTmdb(): void
    {
        self::assertSame('TMDB Title', MetadataProviderColumnGroups::label('themoviedb', 'title'));
        self::assertSame('TMDB Season', MetadataProviderColumnGroups::label('themoviedb', 'volume'));
        self::assertSame('TMDB Episode', MetadataProviderColumnGroups::label('themoviedb', 'entry'));
        self::assertSame('themoviedbe', MetadataProviderColumnGroups::alias('themoviedb', 'entry'));
        self::assertSame(['type' => 'themoviedb', 'grain' => 'volume'], MetadataProviderColumnGroups::parse('themoviedb_volume'));
        self::assertNull(MetadataProviderColumnGroups::parse('plex_title'));
        self::assertNull(MetadataProviderColumnGroups::parse('themoviedb_file'));
        self::assertNull(MetadataProviderColumnGroups::parse('mediamanager_title'));
    }

    /**
     * The Details group reads the title's row under an alias of its own, so every query that asks
     * which row a group reads treats it as the title grain.
     */
    public function testTheDetailsGroupReadsTheTitleRowUnderItsOwnAlias(): void
    {
        self::assertSame('TMDB Details', MetadataProviderColumnGroups::label('themoviedb', 'details'));
        self::assertSame(['type' => 'thetvdb', 'grain' => 'details'], MetadataProviderColumnGroups::parse('thetvdb_details'));
        self::assertSame('themoviedbd', MetadataProviderColumnGroups::alias('themoviedb', 'details'));
        self::assertSame('metadataprovider_titles', MetadataProviderColumnGroups::tableFor('details'));
        self::assertTrue(MetadataProviderColumnGroups::isGrain('themoviedb_details', 'title'));
        self::assertFalse(MetadataProviderColumnGroups::isGrain('themoviedb_details', 'entry'));
        self::assertTrue(MetadataProviderColumnGroups::isDetails('thetvdb_details'));
        self::assertFalse(MetadataProviderColumnGroups::isDetails('thetvdb_title'));
        self::assertSame(
            ['LEFT JOIN metadataprovider_titles themoviedbd ON themoviedbd.id = ' . MetadataProviderWinningRow::titleIdSubquery('mt.id', 'themoviedb')],
            MediaTableJoins::metadataProviderJoinsForGrain(['metadataprovider_groups' => ['themoviedb_details' => true]], 'title'),
        );
        self::assertSame([], MediaTableJoins::metadataProviderJoinsForGrain(['metadataprovider_groups' => ['themoviedb_details' => true]], 'entry'));
    }

    public function testATypeThatIsNoProviderBecomesALiteralMatchingNothing(): void
    {
        self::assertSame("'themoviedb'", MetadataProviderColumnGroups::sqlLiteral('themoviedb'));
        self::assertSame("''", MetadataProviderColumnGroups::sqlLiteral('plex'));
        self::assertSame("''", MetadataProviderColumnGroups::sqlLiteral("x' OR 1=1 --"));
        self::assertSame('', MetadataProviderColumnGroups::alias('plex', 'title'));
    }

    public function testEveryAliasIsUniqueAcrossTheCatalog(): void
    {
        $aliases = array_values(array_filter(MediaColumnReferenceCatalog::groupAliases(), static fn(string $alias): bool => $alias !== ''));

        self::assertSame(count($aliases), count(array_unique($aliases)));
    }

    public function testEveryMatchMethodHasAName(): void
    {
        self::assertSame(array_column(MetadataProviderMatchKind::cases(), 'value'), array_keys(MetadataProviderColumnGroups::matchMethodLabels()));
    }

    public function testATitlesPageOnTmdbFollowsItsKind(): void
    {
        self::assertSame('https://www.themoviedb.org/movie/603', MetadataProviderTitlePage::url('themoviedb', 'movie', '603'));
        self::assertSame('https://www.themoviedb.org/tv/1399', MetadataProviderTitlePage::url('themoviedb', 'series', '1399'));
        self::assertSame('', MetadataProviderTitlePage::url('themoviedb', 'album', '1'));
        self::assertSame('', MetadataProviderTitlePage::url('themoviedb', 'movie', ' '));
    }
}
