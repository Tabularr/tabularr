<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Library\Identity\PeopleRepository;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Details\ProviderAward;
use App\MetadataProvider\Details\ProviderInspiration;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ProviderTrailer;
use App\MetadataProvider\Details\ReleaseType;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\Web\Query\FilterValueConditions;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Each Details column reads its items through the title row it is given: the cell joins them, a
 * filter keeps a title by one of them, and the list of values offers every title's. A title of
 * another connection, and a title with none, show nothing.
 */
final class MetadataProviderDetailFieldsTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/movies/T{$id}', 'movie', '2026-01-01', '2026-01-01')");
            foreach ([3, 4] as $connection) {
                $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at)
                    VALUES ({$id}, {$connection}, 'x', '{$id}', 'search', '2026-01-01', '2026-01-01')");
            }
        }
        $repository = new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($repository->replace(1, 4, new MetadataProviderTitleDetails(
            releases: [
                new ProviderRelease('US', '1994-09-23', ReleaseType::Theatrical, '', 'R'),
                new ProviderRelease('', '1995-03-01', null, 'Festival'),
                new ProviderRelease('GB', '1999-06-06', ReleaseType::Digital),
            ],
            trailers: [new ProviderTrailer('Official Trailer', 'https://example.com/t', 'eng'), new ProviderTrailer('', 'https://example.com/u')],
            awards: [new ProviderAward('Academy Awards', 'Film Editing', 1995, false), new ProviderAward('Saturn Award', '', null, true)],
            inspirations: [new ProviderInspiration('Book', 'https://example.com/book'), new ProviderInspiration('Short Story')],
            links: [LinkSite::OfficialSite->value => 'https://example.com/', LinkSite::Twitter->value => 'https://x.com/a'],
        )));
        self::assertSucceeded($repository->replace(1, 3, new MetadataProviderTitleDetails(releases: [new ProviderRelease('FR', '2001-01-01', ReleaseType::Physical)])));
        $names = new TitleNameRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($names->replaceNames(1, 4, [
            new TitleName(TitleNameKind::Original, 'Original Name'),
            new TitleName(TitleNameKind::Alternate, 'Les Évadés', 'fra', null, 'translation'),
            new TitleName(TitleNameKind::Alternate, 'Alt Name', null, 'AR,MX', ''),
        ]));
        self::assertSucceeded((new PeopleRepository($this->main, $this->factory, $this->logger))->replaceProviderTitlePeople(1, 4, [
            ['name' => 'An Actor', 'role_kind' => 'actor', 'character_name' => 'Lead', 'provider_person_id' => '1', 'provider_photo_path' => ''],
            ['name' => 'First Creator', 'role_kind' => DetailRole::Creator->value, 'character_name' => '', 'provider_person_id' => '2', 'provider_photo_path' => ''],
            ['name' => 'Second Creator', 'role_kind' => DetailRole::Creator->value, 'character_name' => '', 'provider_person_id' => '3', 'provider_photo_path' => ''],
        ], '2026-01-01 00:00:00'));
    }

    public function testACellJoinsTheTitlesItemsOfItsOwnConnectionInTheAnswersOrder(): void
    {
        self::assertSame([
            'releases'      => '1994-09-23, US, Theatrical, R | 1995-03-01, Worldwide (Festival) | 1999-06-06, GB, Digital',
            'other_names'   => 'Original Name | Les Évadés (fra) | Alt Name (AR,MX)',
            'creators'      => 'First Creator | Second Creator',
            'trailers'      => 'Official Trailer (eng): https://example.com/t | Trailer: https://example.com/u',
            'awards'        => 'Academy Awards 1995: Film Editing, nominated | Saturn Award, won',
            'based_on'      => 'Book: https://example.com/book | Short Story',
            'official_site' => 'https://example.com/',
            'twitter'       => 'https://x.com/a',
            'hosts'         => null,
            'facebook'      => null,
        ], $this->cells(1, 4, ['releases', 'other_names', 'creators', 'trailers', 'awards', 'based_on', 'official_site', 'twitter', 'hosts', 'facebook']));
        self::assertSame(['releases' => '2001-01-01, FR, Physical', 'creators' => null], $this->cells(1, 3, ['releases', 'creators']));
        self::assertSame(['releases' => null, 'other_names' => null], $this->cells(2, 4, ['releases', 'other_names']));
    }

    /**
     * A connection that keeps Standard stores each other name without its language, country, or
     * type, so its Other Names cell shows the names alone.
     */
    public function testOtherNamesOfAStandardConnectionShowTheNamesWithoutTheirDetail(): void
    {
        $names = new TitleNameRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($names->replaceNames(2, 3, [
            new TitleName(TitleNameKind::Original, 'Plain Original'),
            new TitleName(TitleNameKind::Alternate, 'Plain Alternate'),
        ]));

        self::assertSame(['other_names' => 'Plain Original | Plain Alternate'], $this->cells(2, 3, ['other_names']));
    }

    public function testAFilterKeepsATitleByOneOfItsItems(): void
    {
        self::assertSame([1], $this->matching('releases', 'contains', ['Digital']));
        self::assertSame([2], $this->matching('releases', 'not_contains', ['Digital']));
        self::assertSame([1], $this->matching('other_names', 'contains', ['Évadés']));
        self::assertSame([1], $this->matching('creators', 'eq', ['Second Creator']));
        self::assertSame([], $this->matching('creators', 'eq', ['An Actor']));
        self::assertSame([1], $this->matching('awards', 'is_not_null', []));
        self::assertSame([2], $this->matching('awards', 'is_null', []));
    }

    public function testTheValuesAFilterOffersAreEveryTitlesItems(): void
    {
        $rows = $this->rows('SELECT DISTINCT item FROM (' . MetadataProviderDetailFields::itemsSql('creators', null) . ') ORDER BY item');

        self::assertSame(['First Creator', 'Second Creator'], array_column($rows, 'item'));
    }

    public function testTmdbsGroupLeavesOutWhatOnlyTheTvdbFills(): void
    {
        self::assertNotContains('trailers', MetadataProviderDetailFields::fieldsFor('themoviedb'));
        self::assertContains('facebook', MetadataProviderDetailFields::fieldsFor('themoviedb'));
        self::assertContains('creators', MetadataProviderDetailFields::fieldsFor('themoviedb'));
        self::assertSame(MetadataProviderDetailFields::fields(), MetadataProviderDetailFields::fieldsFor('thetvdb'));
        self::assertSame('X (Twitter)', MetadataProviderDetailFields::label('twitter'));
        self::assertSame('Executive Producers', MetadataProviderDetailFields::label('executive_producers'));
    }

    /**
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function cells(int $titleId, int $connectionId, array $fields): array
    {
        $select = implode(', ', array_map(static fn(string $field): string => MetadataProviderDetailFields::selectSql($field, 'd', $field), $fields));
        $rows = $this->rows('SELECT ' . $select . " FROM metadataprovider_titles d WHERE d.media_title_id = {$titleId} AND d.connection_id = {$connectionId}");
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /**
     * The titles whose TheTVDB row the rule keeps.
     *
     * @param list<string> $values
     * @return list<int>
     */
    private function matching(string $field, string $operator, array $values): array
    {
        $alloc = new SqlPlaceholderAllocator();
        $negative = FilterValueConditions::isNegativeOperator($operator) || $operator === 'is_null';
        $item = in_array($operator, ['is_null', 'is_not_null'], true)
            ? null
            : FilterValueConditions::buildColumnCondition('item', FilterValueConditions::positiveOperator($operator), $values, ['type' => 'text', 'value_type' => 'enum'], $alloc);
        $condition = MetadataProviderDetailFields::conditionSql($field, 'd', $item, $negative);
        self::assertNotNull($condition);
        $sql = 'SELECT d.media_title_id FROM metadataprovider_titles d WHERE d.connection_id = 4 AND ' . $condition->sql . ' ORDER BY d.media_title_id';
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement);
        foreach ($condition->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = \App\Core\Utils\RowCast::int($row['media_title_id'] ?? null);
        }

        return $ids;
    }
}
