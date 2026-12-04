<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleNames;

use App\Library\TitleNames\TitleNameRepository;
use App\Web\Query\GeneralSearchNames;
use Tests\Support\ConnectionsInUseFixture;
use Tests\Support\LibraryMutationDatabaseTest;

/** The other names a title's sources give it, as Metadata Matches lists them under the title. */
final class TitleNameRepositoryTest extends LibraryMutationDatabaseTest
{
    use ConnectionsInUseFixture;

    /**
     * A name a connection that is off gave leaves the list, and comes back when the connection is on
     * again, because its row stays stored. A name an NFO file gave, which no connection wrote, stays.
     */
    public function testOtherNamesLeaveOutAConnectionThatIsOff(): void
    {
        $this->seedConnectionsInUse();
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (1, NULL, 'alternate', 'NFO Name', 'nfo name')");
        $repository = new TitleNameRepository($this->main, $this->logger, $this->factory);

        self::assertSame([1 => ['NFO Name'], 2 => ['Sonarr Name', 'TMDB Name']], $repository->otherNamesFor([1, 2])->getValue());

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');

        self::assertSame([1 => ['Off Sonarr Name', 'NFO Name'], 2 => ['Sonarr Name', 'TMDB Name']], $repository->otherNamesFor([1, 2])->getValue());
    }

    /** The search by another name finds no title by a name a connection that is off gave it. */
    public function testTheSearchByAnotherNameLeavesOutAConnectionThatIsOff(): void
    {
        $this->seedConnectionsInUse();
        $starting = GeneralSearchNames::namesStarting('off', 10);
        $titles = GeneralSearchNames::namesOfTitles([1, 2]);

        self::assertSame([], self::idsOf($this->rowsOf($starting->sql, $starting->bindings)));
        self::assertSame([2, 2], self::idsOf($this->rowsOf($titles->sql, $titles->bindings)));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int> The ids of the rows the search keeps, in order, which leaves out a row whose `in_use` is 0.
     */
    private static function idsOf(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (($row['in_use'] ?? 1) === 0) {
                continue;
            }
            $ids[] = is_int($row['id'] ?? null) ? $row['id'] : 0;
        }
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $sql, array $bindings): array
    {
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement, $sql);
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function testOtherNamesAreTheOriginalThenTheAlternatesOnceEachWithNoTranslations(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr'), (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Dark', '/tv/Dark', 'series', 'now', 'now'),
            (2, 'Bluey', '/tv/Bluey', 'series', 'now', 'now'),
            (3, 'Heat', '/movies/Heat (1995)', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name, name_normalized) VALUES
            (1, 1, 'alternate', 'en', 'Dark (2017)', 'dark 2017'),
            (1, 1, 'translation', 'fr', 'Dark FR', 'dark fr'),
            (1, 2, 'original', 'de', 'Dark', 'dark'),
            (1, 2, 'alternate', 'en', 'Dark (2017)', 'dark 2017'),
            (2, 1, 'translation', 'de', 'Bluey DE', 'bluey de'),
            (3, 1, 'alternate', 'en', '  ', '')");

        $names = (new TitleNameRepository($this->main, $this->logger, $this->factory))->otherNamesFor([1, 2, 3, 1]);

        self::assertTrue($names->isSuccess());
        self::assertSame([1 => ['Dark', 'Dark (2017)']], $names->getValue());
    }

    public function testNoTitlesReadNothing(): void
    {
        $names = (new TitleNameRepository($this->main, $this->logger, $this->factory))->otherNamesFor([]);

        self::assertTrue($names->isSuccess());
        self::assertSame([], $names->getValue());
    }
}
