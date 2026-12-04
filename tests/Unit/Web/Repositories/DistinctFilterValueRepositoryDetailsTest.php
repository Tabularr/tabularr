<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Library\Identity\PeopleRepository;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\Web\Repositories\DistinctFilterValueRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The values a filter on a provider's Details offers are the items of that provider's own title
 * rows, because a filter on the group matches only those. A name that a media manager gave a
 * title, and an item of the other provider, would be a value that matches no file.
 */
final class DistinctFilterValueRepositoryDetailsTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-2', 'Sonarr', 'sonarr'),
            (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        // A title keeps the people of one provider connection, so each provider's creator is on a title of its own.
        foreach ([1, 2] as $title) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/T{$title}', 'series', '2026-01-01', '2026-01-01')");
            foreach ([3 => 'themoviedb', 4 => 'thetvdb'] as $connection => $service) {
                $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at)
                    VALUES ({$title}, {$connection}, '{$service}', '{$title}', 'search', '2026-01-01', '2026-01-01')");
            }
        }
        $names = new TitleNameRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($names->replaceNames(1, 2, [new TitleName(TitleNameKind::Alternate, 'A Name Sonarr Gave')]));
        self::assertSucceeded($names->replaceNames(1, 3, [new TitleName(TitleNameKind::Alternate, 'A Name TMDB Gave')]));
        self::assertSucceeded($names->replaceNames(1, 4, [new TitleName(TitleNameKind::Alternate, 'A Name TheTVDB Gave')]));
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        foreach ([[2, 3, 'A TMDB Creator'], [1, 4, 'A TheTVDB Creator']] as [$title, $connection, $name]) {
            self::assertSucceeded($people->replaceProviderTitlePeople($title, $connection, [
                ['name' => $name, 'role_kind' => DetailRole::Creator->value, 'character_name' => '', 'provider_person_id' => (string) $connection, 'provider_photo_path' => ''],
            ], '2026-01-01 00:00:00'));
        }
        $details = new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($details->replace(1, 3, new MetadataProviderTitleDetails(links: [LinkSite::Facebook->value => 'https://www.facebook.com/tmdb'])));
        self::assertSucceeded($details->replace(1, 4, new MetadataProviderTitleDetails(links: [LinkSite::Facebook->value => 'https://www.facebook.com/tvdb'])));
    }

    public function testAnotherSourcesNamesAreNotOffered(): void
    {
        self::assertSame(['A Name TMDB Gave'], $this->offered('themoviedb_title', 'other_names'));
        self::assertSame(['A Name TheTVDB Gave'], $this->offered('thetvdb_title', 'other_names'));
    }

    public function testTheOtherProvidersPeopleAndLinksAreNotOffered(): void
    {
        self::assertSame(['A TMDB Creator'], $this->offered('themoviedb_details', 'creators'));
        self::assertSame(['A TheTVDB Creator'], $this->offered('thetvdb_details', 'creators'));
        self::assertSame(['https://www.facebook.com/tvdb'], $this->offered('thetvdb_details', 'facebook'));
    }

    public function testASearchNarrowsTheProvidersOwnItems(): void
    {
        self::assertSame(['A Name TheTVDB Gave'], $this->offered('thetvdb_title', 'other_names', 'gave'));
        self::assertSame([], $this->offered('thetvdb_title', 'other_names', 'sonarr'));
    }

    /** @return list<string> */
    private function offered(string $source, string $field, string $search = ''): array
    {
        $result = (new DistinctFilterValueRepository($this->main, $this->logger, $this->factory))->fetchDistinctFilterValues($source, $field, 100, $search);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $values = $result->getValue()['values'] ?? [];
        self::assertIsArray($values);
        $offered = [];
        foreach ($values as $value) {
            self::assertIsString($value);
            $offered[] = $value;
        }

        return $offered;
    }
}
