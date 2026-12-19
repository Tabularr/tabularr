<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\Connections\Registry\Connection;
use App\Core\Utils\NameMark;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\MediaServerWatchHistory;
use App\MediaServer\WatchHistory\WatchHistoryReach;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * Which media servers watch history can be read from, and the sentence the Backups page shows
 * beside Save Watch History and in the Save Watch History dialog when none can.
 */
final class WatchHistoryReachTest extends TestCase
{
    public function testWithNoMediaServerItSaysWhichToAdd(): void
    {
        $reach = $this->reach([new Connection('sonarr-1', 'Sonarr', 'sonarr', true, 'sonarr.local', 8989, false, '', 'key', '')]);

        self::assertSame([], $reach->usable());
        self::assertSame(NameMark::fromStars("Add Plex, Jellyfin, or Emby on the *Settings\u{00A0}→\u{00A0}Connections* page first."), $reach->unavailableReason());
    }

    public function testAServerThatIsOffIsNamedSoItIsTurnedOnRatherThanAddedAgain(): void
    {
        $reach = $this->reach([$this->server('Plex', 'plex', enabled: false)]);

        self::assertSame(NameMark::fromStars("Turn on Plex on the *Settings\u{00A0}→\u{00A0}Connections* page first."), $reach->unavailableReason());
    }

    public function testAServerWithNoAddressIsNamedSoItIsFinished(): void
    {
        $reach = $this->reach([$this->server('Jellyfin', 'jellyfin', address: '')]);

        self::assertSame(NameMark::fromStars("Give Jellyfin its address and API key on the *Settings\u{00A0}→\u{00A0}Connections* page first."), $reach->unavailableReason());
    }

    public function testOneServerThatCanBeAskedIsEnough(): void
    {
        $jellyfin = $this->server('Jellyfin', 'jellyfin');
        $reach = $this->reach([$this->server('Plex', 'plex', enabled: false), $jellyfin]);

        self::assertSame([$jellyfin], $reach->usable());
        self::assertSame('', $reach->unavailableReason());
    }

    /** @param list<Connection> $connections */
    private function reach(array $connections): WatchHistoryReach
    {
        $history = self::createStub(MediaServerWatchHistory::class);

        return new WatchHistoryReach(
            new MediaServerWatchHistories(['plex' => $history, 'jellyfin' => $history, 'emby' => $history]),
            StubConnectionRegistry::of($connections),
        );
    }

    private function server(string $name, string $type, bool $enabled = true, string $address = 'server.local'): Connection
    {
        return new Connection(strtolower($name) . '-1', $name, $type, $enabled, $address, 8096, false, '', 'key', '');
    }
}
