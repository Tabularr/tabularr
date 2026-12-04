<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use Tests\Support\ConnectionsInUseFixture;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The winning row builders that the Media Table, a rename, the statistics, the episode guards, and
 * matching read leave out a media manager or media server connection that is off, and its rows come
 * back when it is turned on again, because they stay stored. A read of a connection's own rows, as
 * the Sources tab makes, passes `everyConnection` and still finds them.
 */
final class SourceRowWinningRowsTest extends LibraryMutationDatabaseTest
{
    use ConnectionsInUseFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConnectionsInUse();
        $now = '2026-11-30 00:00:00';
        $this->exec("UPDATE mediaserver_titles SET remote_library_id = '1' WHERE connection_id = 6");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, last_walked_at, created_at, updated_at) VALUES (6, 'plex', '1', 'Off TV Shows', '{$now}', '{$now}', '{$now}')");
    }

    public function testAMediaManagerThatIsOffWinsNothingUntilItIsOn(): void
    {
        self::assertSame([1 => null, 2 => 'Sonarr Title'], $this->managerTitles(false));
        self::assertSame([1 => 'Off Sonarr Title', 2 => 'Sonarr Title'], $this->managerTitles(true));

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');

        self::assertSame([1 => 'Off Sonarr Title', 2 => 'Sonarr Title'], $this->managerTitles(false));
    }

    public function testAMediaServerThatIsOffWinsNothingLinksNothingAndNamesNoLibrary(): void
    {
        self::assertSame([null, 0, null], $this->server(1, false));
        self::assertSame(['Off Plex Studio', 0, 'Off TV Shows'], $this->server(1, true), 'Only the read of every connection finds the row, and only the winning row and libraries take everyConnection.');

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 6');

        self::assertSame(['Off Plex Studio', 1, 'Off TV Shows'], $this->server(1, false));
    }

    public function testADeletedConnectionIsNotInUseEither(): void
    {
        $this->exec("UPDATE connections SET enabled = 1, deleted_at = '2026-11-30 00:00:00' WHERE id IN (2, 6)");

        self::assertSame([1 => null, 2 => 'Sonarr Title'], $this->managerTitles(false));
        self::assertSame([null, 0, null], $this->server(1, false));
    }

    /** @return array<int, string|null> Each title's winning media manager title. */
    private function managerTitles(bool $everyConnection): array
    {
        $titles = [];
        foreach ($this->rows('SELECT mt.id, st.title FROM media_titles mt LEFT JOIN mediamanager_titles st ON st.id = '
            . MediaManagerWinningRow::titleWinningIdSubquery('mt.id', everyConnection: $everyConnection) . ' ORDER BY mt.id') as $row) {
            $titles[is_int($row['id']) ? $row['id'] : 0] = is_string($row['title']) ? $row['title'] : null;
        }

        return $titles;
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed} The winning Plex row's studio, whether the title is linked, and its libraries. */
    private function server(int $titleId, bool $everyConnection): array
    {
        $plex = MediaServerService::from('plex');
        $row = $this->rows('SELECT p.studio, EXISTS (SELECT 1 FROM mediaserver_titles pt WHERE pt.media_title_id = mt.id AND ' . MediaServerWinningRow::linkedPredicate('pt', $plex) . ') AS linked, '
            . MediaServerWinningRow::titleLibrariesSubquery('mt.id', $plex, $everyConnection) . ' AS libraries
             FROM media_titles mt LEFT JOIN mediaserver_titles p ON p.id = ' . MediaServerWinningRow::titleWinningIdSubquery('mt.id', $plex, everyConnection: $everyConnection)
            . ' WHERE mt.id = ' . $titleId)[0] ?? [];

        return [$row['studio'] ?? null, $row['linked'] ?? null, $row['libraries'] ?? null];
    }
}
