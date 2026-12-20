<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Utils\DateFormatter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;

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
            'Lidarr, Sonarr, and Radarr could not be read, so their recent changes are read again on the next run. Nothing is accepting connections at 127.0.0.1:8686. '
            . UnbrokenTimes::in('Sonarr and Radarr were left out because they have been unavailable, Sonarr since 2026-12-09 15:14:00 and Radarr since 2026-12-09 15:20:00. ')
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
            UnbrokenTimes::in('Sonarr was left out, so its recent changes are read again on the next run, because it has been unavailable since 2026-12-09 15:14:00.'),
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    /**
     * The Task Dashboard shows the first two lines of a run's message, so a run that left out
     * several connections says what it did about them before the times, which can fill both lines.
     */
    public function testSeveralConnectionsLeftOutSayWhatHappenedBeforeTheirTimes(): void
    {
        $notRead = self::notRead();
        $notRead->leftOut(self::connection('Lab Sonarr', 'sonarr', 8989), new ConnectionOutage('2026-12-09 15:14:00', ''));
        $notRead->leftOut(self::connection('Lab Radarr', 'radarr', 7878), new ConnectionOutage('2026-12-09 15:20:00', ''));
        $notRead->leftOut(self::connection('Lab Lidarr', 'lidarr', 8686), new ConnectionOutage('2026-12-09 15:20:00', ''));

        self::assertSame(
            'Lab Sonarr, Lab Radarr, and Lab Lidarr were left out, so their recent changes are read again on the next run, '
            . UnbrokenTimes::in('because they have been unavailable, Lab Sonarr since 2026-12-09 15:14:00, Lab Radarr since 2026-12-09 15:20:00, and Lab Lidarr since 2026-12-09 15:20:00.'),
            $notRead->sentences(self::ONE, self::MANY),
        );

        $same = self::notRead();
        $same->leftOut(self::connection('Lab Sonarr', 'sonarr', 8989), new ConnectionOutage('2026-12-09 15:14:00', ''));
        $same->leftOut(self::connection('Lab Radarr', 'radarr', 7878), new ConnectionOutage('2026-12-09 15:14:00', ''));
        self::assertSame(
            UnbrokenTimes::in('Lab Sonarr and Lab Radarr were left out, so their recent changes are read again on the next run, because they have been unavailable since 2026-12-09 15:14:00.'),
            $same->sentences(self::ONE, self::MANY),
        );
    }

    /**
     * The connection monitor may hold a connection unavailable while a run still works, after
     * the run asked it and it did not answer. The run asked it, so it is named once, as a
     * connection that did not answer, and never a second time as one left out.
     */
    public function testAConnectionThatFailedAndIsThenHeldInTheSameRunIsNamedOnce(): void
    {
        $notRead = self::notRead();
        $sonarr = self::connection('Sonarr', 'sonarr', 8989);
        $notRead->failed($sonarr, ConnectionFailure::Refused);
        $notRead->leftOut($sonarr, new ConnectionOutage('2026-12-09 15:14:00', 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.'));

        self::assertSame(['Sonarr'], $notRead->names());
        self::assertSame(1, $notRead->count());
        self::assertSame(
            'Sonarr did not answer, so its recent changes are read again on the next run. Nothing is accepting connections at 127.0.0.1:8989.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    /**
     * An imported settings file can give a connection the name another one has, and the list then
     * holds both, so the second one's error is named rather than lost behind the first one's outage.
     */
    public function testTwoConnectionsOfOneNameAreBothKept(): void
    {
        $notRead = self::notRead();
        $down = new Connection('sonarr', 'Sonarr', 'sonarr', true, '127.0.0.1', 8989, false, '', 'k', '');
        $wrong = new Connection('sonarr_2', 'Sonarr', 'sonarr', true, '127.0.0.1', 8990, false, '', 'k', '');
        $notRead->failed($down, ConnectionFailure::Refused);
        $notRead->failed($wrong, ConnectionFailure::ServiceError);

        self::assertSame(2, $notRead->count());
        self::assertSame(
            'Sonarr (127.0.0.1:8989) and Sonarr (127.0.0.1:8990) could not be read, so their recent changes are read again on the next run. '
            . 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there. '
            . 'Sonarr at 127.0.0.1:8990 answered with an error of its own.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    /** A connection left out and then failing on a later request keeps its first state, left out. */
    public function testAConnectionLeftOutAndThenFailingKeepsBeingLeftOut(): void
    {
        $notRead = self::notRead();
        $sonarr = self::connection('Sonarr', 'sonarr', 8989);
        $notRead->leftOut($sonarr, new ConnectionOutage('2026-12-09 15:14:00', ''));
        $notRead->failed($sonarr, ConnectionFailure::Refused);

        self::assertSame(['Sonarr'], $notRead->names());
        self::assertTrue($notRead->wasLeftOut('sonarr'));
    }

    /**
     * Two services that refused their credentials share one reason only when they send the same
     * kind of credential, because Plex sends a token and Sonarr an API key, and one sentence
     * naming a token for both would be wrong for Sonarr.
     */
    public function testRefusedCredentialsOfDifferentKindsEachSayTheirOwn(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Plex', 'plex', 32400), ConnectionFailure::CredentialRefused);
        $notRead->failed(self::connection('Sonarr', 'sonarr', 8989), ConnectionFailure::CredentialRefused);

        self::assertSame(
            'Plex and Sonarr could not be read, so their recent changes are read again on the next run. '
            . 'Plex at 127.0.0.1:32400 refused the token. Sonarr at 127.0.0.1:8989 refused the API key.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    /** Services that send different credentials still share one reason when nothing accepted their connections. */
    public function testRefusedPortsOfServicesWithDifferentCredentialsShareOneReason(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Plex', 'plex', 32400), ConnectionFailure::Refused);
        $notRead->failed(self::connection('Sonarr', 'sonarr', 8989), ConnectionFailure::Refused);

        self::assertSame(
            'Plex and Sonarr did not answer, so their recent changes are read again on the next run. '
            . 'Nothing is accepting connections at 127.0.0.1:32400 or 127.0.0.1:8989.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    /** A request that failed with no kind next to a connection held unavailable says both, the unknown first. */
    public function testAFailureOfNoKindNextToAHeldConnection(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Radarr', 'radarr', 7878), null);
        $notRead->leftOut(self::connection('Sonarr', 'sonarr', 8989), new ConnectionOutage('2026-12-09 15:14:00', 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.'));

        self::assertSame(
            'Radarr and Sonarr could not be read, so their recent changes are read again on the next run. '
            . 'The request to Radarr at 127.0.0.1:7878 failed. '
            . UnbrokenTimes::in('Sonarr was left out because it has been unavailable since 2026-12-09 15:14:00. ')
            . 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.',
            $notRead->sentences(self::ONE, self::MANY),
        );
    }

    /**
     * An account a server that answered could not give is named in the one sentence with the
     * servers that did not answer, by the account's name and the server's, and why follows.
     */
    public function testAnAccountThatCouldNotBeReadIsNamedWithTheServers(): void
    {
        $notRead = self::notRead();
        $plex = self::connection('Lab Plex', 'plex', 32400);
        $notRead->failed(self::connection('Lab Jellyfin', 'jellyfin', 8096), ConnectionFailure::Refused);
        $notRead->accountNotRead($plex, 'Home users and friends', 'plex.tv did not answer at plex.tv; the request ran out of time.');

        self::assertSame(
            'Lab Jellyfin and Home users and friends on Lab Plex could not be read, so their watch history was not saved. '
            . 'Nothing is accepting connections at 127.0.0.1:8096. '
            . 'Home users and friends on Lab Plex: plex.tv did not answer at plex.tv; the request ran out of time.',
            $notRead->sentences('its watch history was not saved', 'their watch history was not saved'),
        );
        self::assertFalse($notRead->isEmpty());
        self::assertSame(['Lab Jellyfin'], $notRead->names());
    }

    /** Accounts alone, with one reason, read as one sentence and that reason. */
    public function testAccountsThatFailedOneWayShareTheReason(): void
    {
        $notRead = self::notRead();
        $plex = self::connection('Lab Plex', 'plex', 32400);
        $notRead->accountNotRead($plex, 'Kid', 'The server has no such account that can be read.');
        $notRead->accountNotRead($plex, 'Guest', 'The server has no such account that can be read.');
        $notRead->accountNotRead($plex, 'Kid', 'Another reason.');

        self::assertSame(
            'Kid on Lab Plex and Guest on Lab Plex could not be read, so their watch history was not saved. The server has no such account that can be read.',
            $notRead->sentences('its watch history was not saved', 'their watch history was not saved'),
        );
    }

    /** A row of a run that names the connection says what happened to it in a whole sentence of its own. */
    public function testEachConnectionHasAShortSentenceForItsOwnRow(): void
    {
        $notRead = self::notRead();
        $notRead->failed(self::connection('Lab Jellyfin', 'jellyfin', 8096), ConnectionFailure::Refused);
        $notRead->failed(self::connection('Lab Plex', 'plex', 32400), ConnectionFailure::CredentialRefused);
        $notRead->leftOut(self::connection('Lab Emby', 'emby', 8097), new ConnectionOutage('2026-12-10 07:02:02', ''));

        self::assertSame('Lab Jellyfin did not answer.', $notRead->briefly('lab jellyfin'));
        self::assertSame('Lab Plex refused the token.', $notRead->briefly('lab plex'));
        self::assertSame(UnbrokenTimes::in('Lab Emby has been unavailable since 2026-12-10 07:02:02.'), $notRead->briefly('lab emby'));
        self::assertSame('', $notRead->briefly('sonarr'));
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
