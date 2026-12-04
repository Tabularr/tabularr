<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\Core\Utils\RowCast;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use Tests\Support\SeriesTextDatabaseTest;

/**
 * The subqueries of {@see MetadataProviderWinningRow} that the media table, its filters, and the
 * shown IDs read take a provider's row from its lowest connection that is on and not deleted, so a
 * lower connection that is turned off or deleted leaves the title to the next one, and a provider
 * none of whose connections is on gives the title nothing.
 *
 * Some Show is held by TMDB connection 3 with five episodes. Connection 6 is a newer TMDB connection
 * that holds the same series with names of its own.
 */
final class MetadataProviderWinningRowConnectionTest extends SeriesTextDatabaseTest
{
    private const int NEWER = 6;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'tmdb-6', 'New TMDB', 'themoviedb')");
        $this->provider(1, self::NEWER, 'themoviedb', 'Some Show on the new TMDB', 'New plot', ownKey: 0);
        foreach (range(1, 5) as $n) {
            $this->providerEpisode(1, self::NEWER, 'themoviedb', 1, $n, (string) $n, 'New name ' . $n, '2024-01-0' . $n, 'New summary ' . $n);
        }
    }

    public function testTheLowestConnectionWinsWhileItIsOn(): void
    {
        self::assertSame(['Some Show on TMDB', 'TMDB name 2', 1], $this->shown());
    }

    public function testALowerConnectionThatIsOffLeavesTheTitleToTheNextOne(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TMDB);

        self::assertSame(['Some Show on the new TMDB', 'New name 2', 1], $this->shown());
    }

    public function testADeletedLowerConnectionLeavesTheTitleToTheNextOne(): void
    {
        $this->exec("UPDATE connections SET deleted_at = '" . self::NOW . "' WHERE id = " . self::TMDB);

        self::assertSame(['Some Show on the new TMDB', 'New name 2', 1], $this->shown());
    }

    public function testAProviderWithNoConnectionOnGivesNothing(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id IN (' . self::TMDB . ', ' . self::NEWER . ')');

        self::assertSame([null, null, 0], $this->shown());
    }

    /**
     * The title's name, the second episode's name, and whether the title counts as linked, as the
     * media table reads them.
     *
     * @return array{0: ?string, 1: ?string, 2: int}
     */
    private function shown(): array
    {
        $entry = $this->entryId(1, 1, 2);
        $row = $this->rows('SELECT (SELECT title FROM metadataprovider_titles WHERE id = ' . MetadataProviderWinningRow::titleIdSubquery('1', 'themoviedb') . ') AS title,'
            . ' (SELECT name FROM metadataprovider_entries WHERE id = ' . MetadataProviderWinningRow::entryIdSubquery('1', (string) $entry, 'themoviedb') . ') AS episode,'
            . ' ' . MetadataProviderWinningRow::linkedExists('1', 'themoviedb') . ' AS linked')[0];

        return [RowCast::nullableString($row['title']), RowCast::nullableString($row['episode']), RowCast::int($row['linked'])];
    }
}
