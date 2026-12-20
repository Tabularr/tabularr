<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\KeptConnections;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;

/** The warnings that name the connections Tabularr keeps turned off rather than use. */
final class KeptConnectionsTest extends TestCase
{
    public function testNoConnectionGivesNoWarning(): void
    {
        self::assertSame('', KeptConnections::turnedOff([]));
        self::assertSame('', KeptConnections::broughtBack([]));
    }

    public function testOneConnectionTurnedOffUnderANewName(): void
    {
        self::assertSame(
            NameMark::fromStars('Tabularr turned off Plex A, because its connection ID now names another service, and kept it with its data, as Plex A (Plex). Turn it on or delete it in *Settings*, on the *Connections* page.'),
            KeptConnections::turnedOff([['from' => 'Plex A', 'as' => 'Plex A (Plex)']]),
        );
    }

    public function testTwoConnectionsTurnedOffOneOfThemRenamed(): void
    {
        self::assertSame(
            NameMark::fromStars('Tabularr turned off Plex A and Sonarr, because their connection IDs now name other services, and kept them with their data, and *Settings* lists Plex A as Plex A (Plex). Turn them on or delete them in *Settings*, on the *Connections* page.'),
            KeptConnections::turnedOff([['from' => 'Plex A', 'as' => 'Plex A (Plex)'], ['from' => 'Sonarr', 'as' => 'Sonarr']]),
        );
    }

    public function testOneConnectionBroughtBackUnderItsOwnName(): void
    {
        self::assertSame(
            NameMark::fromStars('An earlier version of Tabularr stopped using Gone without showing it, so Tabularr brought it back, turned off and with its data. Turn it on or delete it in *Settings*, on the *Connections* page.'),
            KeptConnections::broughtBack([['from' => 'Gone', 'as' => 'Gone']]),
        );
    }
}
