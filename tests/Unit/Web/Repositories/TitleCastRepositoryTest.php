<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\PersonPhotoRepository;
use App\Web\Repositories\TitleCastRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SeedsMediaTableRows;

/** The cast query reads the actual schema, including billing order and role filtering. */
final class TitleCastRepositoryTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private TitleCastRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repository = new TitleCastRepository($main, new SqliteRunnerFactory(), $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testBillingOrderLimitAndTotalExcludeOtherRolesAndTitles(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie');
        $this->seedTitle(2, 'Other', '/movies/Other');
        self::assertTrue($this->db->exec("INSERT INTO people (id, name, photo_url, created_at, updated_at) VALUES
            (1, 'Alphabetical first', NULL, '2026-10-03 00:00:00', '2026-10-03 00:00:00'), (2, 'Zed Lead', 'https://metadata-static.plex.tv/lead.jpg', '2026-10-03 00:00:00', '2026-10-03 00:00:00'),
            (3, 'Supporting Actor', ' ', '2026-10-03 00:00:00', '2026-10-03 00:00:00'), (4, 'Director', NULL, '2026-10-03 00:00:00', '2026-10-03 00:00:00'), (5, 'Other Actor', NULL, '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at) VALUES
            (1, 1, 'actor', NULL, 2, '2026-10-03 00:00:00', '2026-10-03 00:00:00'), (1, 2, 'actor', 'Hero', 0, '2026-10-03 00:00:00', '2026-10-03 00:00:00'), (1, 3, 'actor', 'Friend', 1, '2026-10-03 00:00:00', '2026-10-03 00:00:00'),
            (1, 4, 'director', NULL, 0, '2026-10-03 00:00:00', '2026-10-03 00:00:00'), (2, 5, 'actor', 'Stranger', 0, '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));

        $result = $this->repository->fetchCast(1, 2);
        self::assertTrue($result->isSuccess());
        $cast = $result->getValue();
        self::assertSame(3, $cast->total);
        self::assertSame([2, 3], array_column($cast->members, 'personId'));
        self::assertSame('Zed Lead', $cast->members[0]->name);
        self::assertSame('Hero', $cast->members[0]->characterName);
        self::assertTrue($cast->members[0]->hasPhoto);
        self::assertFalse($cast->members[1]->hasPhoto);

        $full = $this->repository->fetchCast(1, 12);
        self::assertTrue($full->isSuccess());
        self::assertSame([2, 3, 1], array_column($full->getValue()->members, 'personId'));
        self::assertSame('', $full->getValue()->members[2]->characterName);
    }

    /**
     * A person with a photo from another source keeps it however a provider credits them. A
     * person without one takes the provider's, named by the connection's type, and a deleted
     * connection's photo counts for nothing. The deleted connection's credit is on another title,
     * because a credit of a connection that is not in use leaves the cast.
     */
    public function testAPersonWithNoOtherPhotoTakesTheProvidersAndNamesItsType(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie');
        $this->seedTitle(2, 'Other', '/movies/Other');
        $now = "'2026-10-03 00:00:00'";
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'tmdb', 'TMDB', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, deleted_at) VALUES (6, 'gone', 'Gone', 'themoviedb', {$now})"));
        self::assertTrue($this->db->exec("INSERT INTO people (id, name, photo_url, created_at, updated_at) VALUES
            (1, 'Plex Photo', 'https://metadata-static.plex.tv/a.jpg', {$now}, {$now}), (2, 'Provider Photo', NULL, {$now}, {$now}), (3, 'Deleted Photo', NULL, {$now}, {$now})"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id, provider_photo_path) VALUES
            (1, 1, 'actor', 0, {$now}, {$now}, 5, '/a.jpg'), (1, 2, 'actor', 1, {$now}, {$now}, 5, '/b.jpg'), (1, 3, 'actor', 2, {$now}, {$now}, 5, NULL), (2, 3, 'actor', 0, {$now}, {$now}, 6, '/c.jpg')"));

        $members = $this->repository->fetchCast(1, 12)->getValue()->members;

        self::assertSame([[true, ''], [true, 'themoviedb'], [false, '']], array_map(
            static fn($member): array => [$member->hasPhoto, $member->photoProvider],
            $members,
        ));
        // Each photo's version is the one the photo route keys its cache by, from the address the photo comes from.
        self::assertSame([
            PersonPhotoRepository::photoVersion('https://metadata-static.plex.tv/a.jpg'),
            PersonPhotoRepository::photoVersion('tmdb /b.jpg'),
            '',
        ], array_map(static fn($member): string => $member->photoVersion, $members));
        $other = $this->repository->fetchCast(2, 12)->getValue();
        self::assertSame([0, []], [$other->total, $other->members], 'A credit of a deleted connection leaves the cast.');
    }

    public function testExistingTitleWithoutActorsHasAnEmptyCast(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie');
        $result = $this->repository->fetchCast(1, 12);
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue()->total);
        self::assertSame([], $result->getValue()->members);
    }

    public function testUnknownTitleAndInvalidArgumentsFail(): void
    {
        self::assertTrue($this->repository->fetchCast(999, 12)->isFailure());
        self::assertTrue($this->repository->fetchCast(0, 12)->isFailure());
        self::assertTrue($this->repository->fetchCast(1, 0)->isFailure());
    }

    /** Invalid input and missing titles remain distinct failures at the smallest valid limit. */
    public function testLimitOneAndFailureSubtypes(): void
    {
        $this->seedTitle(1, 'Movie', '/movies/Movie');
        $result = $this->repository->fetchCast(1, 1);
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()->members);
        self::assertTrue($this->repository->fetchCast(0, 1)->isInvalidArgumentFailure());
        self::assertTrue($this->repository->fetchCast(1, 0)->isInvalidArgumentFailure());
        self::assertTrue($this->repository->fetchCast(99, 1)->isFileNotFoundFailure());
    }

}
