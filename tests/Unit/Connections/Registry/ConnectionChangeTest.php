<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;

/** The permissions of a connection: what Tabularr may change in its service. */
final class ConnectionChangeTest extends TestCase
{
    public function testEveryMediaServerOffersWatchHistoryEpisodeOrdersAndLocksPlexAloneItsLibraryAgentsAndSonarrAndRadarrFileQualitiesAndReleaseProfiles(): void
    {
        self::assertSame(
            ['emby' => [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], 'jellyfin' => [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], 'plex' => [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::LibraryAgents, ConnectionChange::MetadataLocks], 'radarr' => [ConnectionChange::FileQualities, ConnectionChange::ReleaseProfiles], 'sonarr' => [ConnectionChange::FileQualities, ConnectionChange::ReleaseProfiles]],
            ConnectionTypeCatalog::changesByType(),
        );
    }

    public function testEveryPermissionIsNamedForWhatItAllows(): void
    {
        self::assertSame(
            ['Allow Writing Watch History', 'Allow Setting Episode Orders', 'Allow Changing Library Agents', 'Allow Locking Metadata', 'Allow Changing File Qualities', 'Allow Adding Release Profiles'],
            array_map(static fn(ConnectionChange $change): string => $change->label(), ConnectionChange::cases()),
        );
        self::assertSame('Plex Permissions', ConnectionChange::heading('plex'));
        self::assertSame('Jellyfin Permissions', ConnectionChange::heading('jellyfin'));
        self::assertSame('Sonarr Permissions', ConnectionChange::heading('sonarr'));
    }

    /**
     * A refusal names the connection and the page a person opens it on, as Rename from MediaInfo
     * says it, rather than "Turn it on under Plex Permissions in Settings → Connections", which
     * develop 528e928e9 said and which names no connection to open.
     */
    public function testARefusalSaysTheConnectionsOwnPermissionIsOffAndWhereToTurnItOn(): void
    {
        $connection = new Connection('plex_main', 'Attic', 'plex', true, 'host', 32400, false, '', 'key', '');

        self::assertSame(
            NameMark::fromStars('*Allow Setting Episode Orders* is off in Tabularr\'s Attic connection. Open Attic on the *Connections* page of *Settings*, and turn on *Allow Setting Episode Orders* under *Plex Permissions*.'),
            ConnectionChange::EpisodeOrders->isOffIn($connection),
        );
    }

    public function testATaskThatMakesAChangeIsServedByTheOneTypeThatOffersIt(): void
    {
        self::assertSame('plex', ConnectionTypeCatalog::onlyTypeOffering(ConnectionChange::LibraryAgents));
        self::assertNull(ConnectionTypeCatalog::onlyTypeOffering(ConnectionChange::MetadataLocks));
    }

    public function testAFileGivesTheLocksNoPermissionAndTakesNoneAway(): void
    {
        $row = ['type' => 'plex', 'address' => 'host', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'allowed_changes' => ['metadata_locks']];
        $here = static fn(ConnectionChange ...$changes): Connection => new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '', allowedChanges: array_values($changes));

        self::assertSame([], ConnectionChange::keptBy($here(), $row));
        self::assertSame([], ConnectionChange::keptBy(null, $row));
        self::assertSame(['metadata_locks'], ConnectionChange::keptBy($here(ConnectionChange::MetadataLocks), ['allowed_changes' => []] + $row));
        self::assertSame([], ConnectionChange::keptBy($here(ConnectionChange::MetadataLocks), ['address' => 'another'] + $row));
    }

    public function testOnePermissionIsNotAnother(): void
    {
        $connection = new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '', allowedChanges: [ConnectionChange::WatchHistory]);

        self::assertFalse($connection->allows(ConnectionChange::LibraryAgents));
        self::assertSame([], ConnectionChange::listFrom(['library_agents'], 'jellyfin'));
    }

    public function testAConnectionPermitsNothingUntilItSaysSo(): void
    {
        $connection = new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '');

        self::assertFalse($connection->allows(ConnectionChange::WatchHistory));
        self::assertSame([], $connection->toArray()['allowed_changes'] ?? null);
        self::assertArrayNotHasKey('allowed_changes', $connection->toConfigArray());
    }

    public function testWhatItPermitsIsStoredAndReadBack(): void
    {
        $connection = new Connection('plex_main', 'Plex', 'plex', true, 'host', 32400, false, '', 'key', '', allowedChanges: [ConnectionChange::WatchHistory]);

        self::assertTrue($connection->allows(ConnectionChange::WatchHistory));
        self::assertSame(['watch_history'], $connection->toConfigArray()['allowed_changes'] ?? null);
        self::assertSame([ConnectionChange::WatchHistory], ConnectionChange::listFrom(['watch_history', 'nonsense'], 'plex'));
        self::assertSame([], ConnectionChange::listFrom(['watch_history'], 'sonarr'), 'A type that does not offer it cannot be given it by hand.');
        self::assertSame([ConnectionChange::FileQualities], ConnectionChange::listFrom(['file_qualities'], 'radarr'));
        self::assertSame([], ConnectionChange::listFrom('watch_history', 'plex'));
    }

    public function testATypeThatOffersNoneHoldsNoList(): void
    {
        self::assertArrayNotHasKey('allowed_changes', new Connection('l', 'Lidarr', 'lidarr', true, 'host', 8686, false, '', 'key', '')->toArray());
    }

    public function testARowFromOutsidePermitsWhatItsConnectionPermitsHere(): void
    {
        $plex = new Connection('plex', 'Plex', 'plex', true, 'nas.local', 32400, false, '', 'k', '', allowedChanges: [ConnectionChange::WatchHistory]);
        $row = ['type' => 'Plex', 'address' => 'NAS.local', 'port' => '32400', 'ssl' => '', 'base_url' => '/', 'allowed_changes' => ['library_agents']];

        self::assertSame(['watch_history'], ConnectionChange::keptBy($plex, $row));
        self::assertSame([], ConnectionChange::keptBy(null, $row));
        foreach ([['address' => 'other'], ['port' => 1], ['ssl' => true], ['base_url' => '/x'], ['type' => 'emby']] as $other) {
            self::assertSame([], ConnectionChange::keptBy($plex, $other + $row));
        }
    }
}
