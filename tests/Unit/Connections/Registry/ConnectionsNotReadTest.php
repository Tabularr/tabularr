<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Utils\DateFormatter;
use PHPUnit\Framework\TestCase;

/**
 * A run that could not read connections names them together first, says why once, and says
 * what it did about them, rather than one paragraph per connection.
 */
final class ConnectionsNotReadTest extends TestCase
{
    private const string ONE = 'its recent changes are read again on the next run';
    private const string MANY = 'their recent changes are read again on the next run';

    public function testConnectionsThatFailedOneWayShareOneSentenceAndOneReason(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Sonarr', 'sonarr', 8989), ConnectionFailure::Refused);
        $notRead->failed(self::connection('Radarr', 'radarr', 7878), ConnectionFailure::Refused);
        $notRead->failed(self::connection('Lidarr', 'lidarr', 8686), ConnectionFailure::Refused);
        $notRead->failed(self::connection('Radarr', 'radarr', 7878), ConnectionFailure::TimedOut);

        self::assertSame(
            'Sonarr, Radarr, and Lidarr did not answer, so their recent changes are read again on the next run. '
            . 'Nothing is accepting connections at 127.0.0.1:8989, 127.0.0.1:7878, or 127.0.0.1:8686.',
            $notRead->sentences(self::ONE, self::MANY),
        );
        self::assertSame(['Sonarr', 'Radarr', 'Lidarr'], $notRead->names());
    }

    public function testOneConnectionReadsInTheSingular(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Sonarr', 'sonarr', 8989), ConnectionFailure::Refused);

        self::assertSame(
            'Sonarr did not answer, so its recent changes are read again on the next run. Nothing is accepting connections at 127.0.0.1:8989.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    public function testConnectionsThatFailedInDifferentWaysEachGiveTheirReason(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Sonarr', 'sonarr', 8989), ConnectionFailure::Refused);
        $notRead->failed(self::connection('Radarr', 'radarr', 7878), ConnectionFailure::CredentialRefused);

        self::assertSame(
            'Sonarr and Radarr could not be read, so their recent changes are read again on the next run. '
            . 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there. '
            . 'Radarr at 127.0.0.1:7878 refused the API key.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    public function testAConnectionTheMonitorHoldsUnavailableIsLeftOutWithSinceWhenAndWhy(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Lidarr', 'lidarr', 8686), ConnectionFailure::Refused);
        $notRead->leftOut(self::connection('Sonarr', 'sonarr', 8989), new ConnectionOutage('2026-12-09 15:14:00', 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.'));
        $notRead->leftOut(self::connection('Radarr', 'radarr', 7878), new ConnectionOutage('2026-12-09 15:20:00', 'Radarr did not answer at 127.0.0.1:7878; nothing is accepting connections there.'));

        self::assertSame(
            'Lidarr did not answer, so its recent changes are read again on the next run. Nothing is accepting connections at 127.0.0.1:8686. '
            . 'Sonarr and Radarr were left out because they are unavailable, Sonarr since 2026-12-09 15:14:00 and Radarr since 2026-12-09 15:20:00, '
            . 'so their recent changes are read again on the next run. '
            . 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there. '
            . 'Radarr did not answer at 127.0.0.1:7878; nothing is accepting connections there.',
            $notRead->sentences(self::ONE, self::MANY),
        );
        self::assertSame(3, $notRead->count());
    }

    public function testOneConnectionLeftOutSaysSinceWhen(): void
    {
        $notRead = self::notRead();
        $notRead->leftOut(self::connection('Sonarr', 'sonarr', 8989), new ConnectionOutage('2026-12-09 15:14:00', ''));

        self::assertSame(
            'Sonarr was left out because it has been unavailable since 2026-12-09 15:14:00, so its recent changes are read again on the next run.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    public function testEveryConnectionReadSaysNothing(): void
    {
        self::assertSame('', self::notRead()->sentences(self::ONE, self::MANY));
        self::assertTrue(self::notRead()->isEmpty());
    }

    private static function notRead(): ConnectionsNotRead
    {
        return new ConnectionsNotRead(new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'));
    }

    private static function connection(string $name, string $type, int $port): Connection
    {
        return new Connection(strtolower($name), $name, $type, true, '127.0.0.1', $port, false, '', 'key', '');
    }
}
