<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Library\Identity\PeopleRepository;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderDetailRows;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Details\ProviderAward;
use App\MetadataProvider\Details\ProviderInspiration;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ProviderTrailer;
use App\MetadataProvider\Details\ReleaseType;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The Detailed rows of a title, written, replaced, read back, deleted with their provider row,
 * and forgotten for a connection in bounded steps, against the current schema with foreign keys
 * on, as the main database opens.
 */
final class MetadataProviderDetailRepositoryTest extends LibraryMutationDatabaseTest
{
    private MetadataProviderDetailRepository $repository;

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
        $this->repository = new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);
    }

    public function testATitlesRowsAreWrittenInTheAnswersOrderAndReadBack(): void
    {
        self::assertSame(6, $this->replace(1, 3, self::details()));
        $rows = $this->readRows(1, 3);
        self::assertSame([
            ['position' => 0, 'country' => 'US', 'release_date' => '1999-10-15', 'release_kind' => 3, 'note' => null, 'certification' => 'R'],
            ['position' => 1, 'country' => '', 'release_date' => '2000-06-06', 'release_kind' => null, 'note' => 'DVD', 'certification' => null],
        ], $rows['metadataprovider_releases']);
        self::assertSame([['position' => 0, 'name' => 'Trailer', 'url' => 'https://example.com/t', 'language' => 'eng']], $rows['metadataprovider_trailers']);
        self::assertSame([['position' => 0, 'name' => 'Academy Awards', 'category' => 'Editing', 'year' => 2000, 'won' => 1]], $rows['metadataprovider_awards']);
        self::assertSame([['position' => 0, 'kind' => 'Book', 'url' => null]], $rows['metadataprovider_inspirations']);
        self::assertSame('https://x.com/a', $rows['metadataprovider_links'][0]['twitter']);
        self::assertNull($rows['metadataprovider_links'][0]['facebook']);
        self::assertSame([], $this->readRows(2, 3)['metadataprovider_releases']);
    }

    public function testAFetchReplacesTheRowsAndAnEmptyAnswerLeavesNone(): void
    {
        $this->replace(1, 3, self::details());

        $this->replace(1, 3, new MetadataProviderTitleDetails(releases: [new ProviderRelease('GB', '1999-11-12')]));
        $rows = $this->readRows(1, 3);
        self::assertSame(['GB'], array_column($rows['metadataprovider_releases'], 'country'));
        self::assertSame([], $rows['metadataprovider_links']);

        $this->replace(1, 3, new MetadataProviderTitleDetails());
        self::assertSame([0], array_values(array_unique(array_map(count(...), $this->readRows(1, 3)))));
    }

    public function testATitleTheConnectionHoldsNoRowForWritesNothing(): void
    {
        self::assertSame(0, $this->replace(9, 3, self::details()));
    }

    public function testDeletingTheProviderRowTakesItsDetailedRowsAndNoOtherConnections(): void
    {
        $this->replace(1, 3, self::details());
        $this->replace(1, 4, self::details());

        $this->exec('DELETE FROM metadataprovider_titles WHERE media_title_id = 1 AND connection_id = 3');

        self::assertSame([0], array_values(array_unique(array_map(count(...), $this->readRows(1, 3)))));
        self::assertCount(2, $this->readRows(1, 4)['metadataprovider_releases']);
    }

    public function testForgettingAConnectionDeletesItsRowsInBoundedStepsAndLeavesTheOthers(): void
    {
        foreach ([1, 2] as $title) {
            $this->replace($title, 3, self::details());
            $this->replace($title, 4, self::details());
        }
        $names = new TitleNameRepository($this->main, $this->logger, $this->factory);
        self::assertSucceeded($names->replaceNames(1, 3, [new TitleName(TitleNameKind::Alternate, 'Other', 'deu', 'DE', 'working title'), new TitleName(TitleNameKind::Alternate, 'Plain')]));
        self::assertSame(['metadataprovider_releases' => 4, 'metadataprovider_trailers' => 2, 'metadataprovider_awards' => 2, 'metadataprovider_inspirations' => 2, 'metadataprovider_links' => 2, 'media_title_names' => 1], $this->counts(3));

        $first = $this->forget(3, 1);
        $second = $this->forget(3, 1);
        $third = $this->forget(3, 1);

        self::assertSame([7, 6, 0], [$first, $second, $third]);
        self::assertSame([0], array_values(array_unique(array_values($this->counts(3)))));
        self::assertSame(4, $this->counts(4)['metadataprovider_releases']);
        self::assertSame([['name' => 'Other', 'language' => null, 'country' => null, 'name_kind' => null], ['name' => 'Plain', 'language' => null, 'country' => null, 'name_kind' => null]], $this->rows('SELECT name, language, country, name_kind FROM media_title_names ORDER BY id'));
    }

    public function testForgettingAConnectionTakesItsFourRolesAndKeepsItsCast(): void
    {
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        self::assertSucceeded($people->replaceProviderTitlePeople(1, 3, [
            ['name' => 'An Actor', 'role_kind' => 'actor', 'character_name' => 'Lead', 'provider_person_id' => '1', 'provider_photo_path' => ''],
            ['name' => 'A Creator', 'role_kind' => DetailRole::Creator->value, 'character_name' => '', 'provider_person_id' => '2', 'provider_photo_path' => ''],
            ['name' => 'A Host', 'role_kind' => DetailRole::Host->value, 'character_name' => '', 'provider_person_id' => '3', 'provider_photo_path' => ''],
        ], '2026-01-01 00:00:00'));
        $rows = new MetadataProviderDetailRows($this->repository, $people);

        do {
            $forgotten = self::assertSucceeded($rows->forgetConnection(3, 1));
        } while ($forgotten > 0);

        self::assertSame([['role_kind' => 'actor', 'name' => 'An Actor']], $this->rows('SELECT mtp.role_kind, p.name FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id'));
        self::assertSame(['An Actor'], array_column($this->rows('SELECT name FROM people'), 'name'));
    }

    private function replace(int $mediaTitleId, int $connectionId, MetadataProviderTitleDetails $details): int
    {
        return self::assertSucceeded($this->repository->replace($mediaTitleId, $connectionId, $details));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function readRows(int $mediaTitleId, int $connectionId): array
    {
        return self::assertSucceeded($this->repository->rowsFor($mediaTitleId, $connectionId));
    }

    /** @return array<string, int> */
    private function counts(int $connectionId): array
    {
        return self::assertSucceeded($this->repository->countForConnection($connectionId));
    }

    private function forget(int $connectionId, int $limit): int
    {
        return self::assertSucceeded($this->repository->forgetConnection($connectionId, $limit));
    }

    private static function details(): MetadataProviderTitleDetails
    {
        return new MetadataProviderTitleDetails(
            releases: [new ProviderRelease('US', '1999-10-15', ReleaseType::Theatrical, '', 'R'), new ProviderRelease('', '2000-06-06', null, 'DVD')],
            trailers: [new ProviderTrailer('Trailer', 'https://example.com/t', 'eng')],
            awards: [new ProviderAward('Academy Awards', 'Editing', 2000, true)],
            inspirations: [new ProviderInspiration('Book')],
            links: [LinkSite::Twitter->value => 'https://x.com/a'],
        );
    }
}
