<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\Web\PlexProvider\PlexProviderStatus;
use App\Web\PlexProvider\PlexProviderStatusLine;
use PHPUnit\Framework\TestCase;

final class PlexProviderStatusTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const int DAY = 86_400;

    /** The line above the servers once one has asked. */
    private const array COUNT = ['neutral', 'Tabularr has answered 214 seasons since this address was made.', 0, false];

    public function testNobodyAskedIsTheFirstStep(): void
    {
        self::assertSame([['neutral', NameMark::fromStars('Plex has not asked yet. Add the address with *Add to Plex*, or add it in Plex yourself with the steps of *Add It Manually*.'), 0, true]], $this->lines([], []));
        self::assertCount(1, $this->lines([], [$this->listing(false)]), 'A server that does not list it is not named.');
    }

    public function testAServerThatAskedIsNamedAsItsConnectionIs(): void
    {
        self::assertSame(
            [self::COUNT, ['success', 'Plex on Attic asked on {time}.', self::NOW - 60, false]],
            $this->lines([$this->server('attic', self::NOW - 60)], [$this->listing(true)]),
        );
        self::assertSame('Plex on Cellar asked on {time}.', $this->lines([$this->server('cellar', self::NOW - 60)], [])[1][1]);
        self::assertStringStartsWith('A Plex server asked', $this->lines([['machine' => 'x', 'name' => '', 'asked' => 5, 'former' => 0]], [])[1][1]);
    }

    /**
     * The seasons answered are counted for the address and not for one server, so the count stands
     * once above the servers, whichever of them asked first, and not at the end of one server's line.
     */
    public function testTheSeasonCountStandsOnceAboveTheServers(): void
    {
        $lines = $this->lines([$this->server('cellar', self::NOW - 30), $this->server('attic', self::NOW - 60)], [$this->listing(true)]);

        self::assertSame([self::COUNT, ['success', 'Plex on Cellar asked on {time}.', self::NOW - 30, false], ['success', 'Plex on Attic asked on {time}.', self::NOW - 60, false]], $lines);
        self::assertSame(1, count(array_filter($lines, static fn(array $line): bool => str_contains($line[1], 'season'))));
        self::assertSame('Tabularr has answered 1 season since this address was made.', PlexProviderStatus::lines([$this->server('attic', self::NOW)], [], 1, self::NOW)[0]->text);
        self::assertStringNotContainsString('season', implode(' ', array_column($this->lines([['machine' => 'attic', 'name' => 'Attic', 'asked' => 0, 'former' => self::NOW]], []), 1)), 'Nothing is counted before a server asked the address.');
    }

    public function testAServerThatAsksAReplacedAddressIsWarnedAboutUntilItAsksTheNewOne(): void
    {
        $server = ['machine' => 'attic', 'name' => 'Attic', 'asked' => 0, 'former' => self::NOW - 60];
        self::assertSame([['warning', NameMark::fromStars('Plex on Attic still asks the old address. Add the new one with *Add to Plex*.'), 0, true]], $this->lines([$server], [$this->listing(false)]));

        $server['asked'] = self::NOW - 30;
        self::assertSame('success', $this->lines([$server], [$this->listing(true)])[1][0]);
    }

    public function testAServerThatListsItAndDoesNotAskIsWarnedAbout(): void
    {
        self::assertSame(
            [self::COUNT, ['warning', 'Plex on Attic lists the provider and has not asked since {time}. Check that it reaches this address.', self::NOW - 15 * self::DAY, false]],
            $this->lines([$this->server('attic', self::NOW - 15 * self::DAY)], [$this->listing(true)]),
        );
        self::assertSame('success', $this->lines([$this->server('attic', self::NOW - 13 * self::DAY)], [$this->listing(true)])[1][0]);
        self::assertSame('success', $this->lines([$this->server('attic', self::NOW - 15 * self::DAY)], [$this->listing(false)])[1][0], 'It no longer lists it.');
        self::assertSame(
            [['warning', 'Plex on Attic lists the provider and has not asked yet. Check that it reaches this address.', 0, false]],
            $this->lines([], [$this->listing(true)]),
        );
    }

    public function testAServerThatHasTheOldAddressIsNamedBeforeItAsksAgain(): void
    {
        self::assertSame(
            [['warning', NameMark::fromStars('Plex on Attic has the old address and keeps asking it. Add the new one with *Add to Plex*.'), 0, true]],
            $this->lines([], [$this->listing(false, former: true)]),
        );
        self::assertStringContainsString('has not asked yet', $this->lines([], [$this->listing(true, former: true)])[0][1], 'It has both.');
    }

    /**
     * A server that asked and got no text for any request of the last seven days is a warning that
     * says how many got nothing and why, and a server with one answered request keeps its check.
     * The first line counts the seasons answered, so the server's line is the second.
     */
    public function testAServerWhoseRequestsAllGotNoTextIsWarnedAboutWithTheMostCommonReason(): void
    {
        $attic = [$this->server('attic', self::NOW - 60)];
        $notFound = ProviderRequestOutcome::NotFound->value;
        $notSure = ProviderRequestOutcome::NotSure->value;

        self::assertSame(
            ['warning', 'Plex on Attic asked on {time}, but the 41 requests it made in the last 7 days got no text, most often because Tabularr does not know the file or item Plex asked about.', self::NOW - 60, false],
            $this->lines($attic, [], ['attic' => [$notFound => 30, $notSure => 11]])[1],
        );
        self::assertSame(
            'Plex on Attic asked on {time}, but the 3 requests it made in the last 7 days got no text, because Tabularr has no text of what Plex asked that it is sure of.',
            $this->lines($attic, [], ['attic' => [$notSure => 3]])[1][1],
            'One reason is the reason, not the most common one.',
        );
        self::assertSame(
            'Plex on Attic asked on {time}, but the 1 request it made in the last 7 days got no text, because Plex asked faster than Tabularr answers.',
            $this->lines($attic, [], ['attic' => [ProviderRequestOutcome::RateLimited->value => 1]])[1][1],
        );
        self::assertSame('success', $this->lines($attic, [], ['attic' => [$notFound => 30, ProviderRequestOutcome::Answered->value => 1]])[1][0], 'One request got text.');
        self::assertSame('success', $this->lines($attic, [], ['den' => [$notFound => 30]])[1][0], "Another server's requests are its own.");
        self::assertSame('success', $this->lines($attic, [], [])[1][0], 'Pictures and extras are left out before, so no request is no warning.');
    }

    /**
     * The line of a Plex whose requests came from its connection's address speaks of those requests
     * alone, so another caller that gives the same ID and gets no text changes nothing on it, and a
     * line that came from no connection's address keeps the requests of its ID.
     */
    public function testTheLineOfAConnectedPlexCountsOnlyTheRequestsOfItsConnection(): void
    {
        $attic = [['machine' => 'attic', 'name' => 'Attic', 'asked' => self::NOW - 60, 'former' => 0, 'connection' => 'plex-1']];
        $recent = ['connection:plex-1:attic' => [ProviderRequestOutcome::NotSure->value => 1], 'attic' => [ProviderRequestOutcome::NotFound->value => 40]];

        self::assertSame(
            'Plex on Attic asked on {time}, but the 1 request it made in the last 7 days got no text, because Tabularr has no text of what Plex asked that it is sure of.',
            $this->lines($attic, [$this->listing(true)], $recent)[1][1],
        );
        self::assertSame('success', $this->lines($attic, [$this->listing(true)], ['attic' => [ProviderRequestOutcome::NotFound->value => 40]])[1][0], "Another caller's requests under its ID are not its own.");
        $attic[0]['connection'] = '';
        self::assertStringContainsString('the 40 requests', $this->lines($attic, [], $recent)[1][1], 'A line from no connection keeps the requests of its ID.');
    }

    /** Two servers that asked from one connection's address each count only the requests that gave their own ID. */
    public function testTwoServersAtTheAddressOfOneConnectionEachCountTheirOwnRequests(): void
    {
        $servers = [
            ['machine' => 'attic', 'name' => 'Attic', 'asked' => self::NOW - 60, 'former' => 0, 'connection' => 'plex-1'],
            ['machine' => 'cellar', 'name' => 'Cellar', 'asked' => self::NOW - 120, 'former' => 0, 'connection' => 'plex-1'],
        ];
        $recent = ['connection:plex-1:attic' => [ProviderRequestOutcome::NotFound->value => 40], 'connection:plex-1:cellar' => [ProviderRequestOutcome::Answered->value => 6]];
        $lines = $this->lines($servers, [], $recent);

        self::assertStringContainsString('the 40 requests it made', $lines[1][1]);
        self::assertSame('success', $lines[2][0], 'The requests of the second server got text.');
    }

    /** When the reason is a file Tabularr does not know and a first scan has not finished, the line says the scan has to finish first. */
    public function testAnUnknownItemWhileAFirstScanIsUnfinishedSaysTheScanHasToFinish(): void
    {
        $attic = [$this->server('attic', self::NOW - 60)];
        $scan = ' The first scan of Movies and TV has not finished, and Tabularr knows a file only after the scan has read it, so the scan has to finish first.';

        self::assertStringEndsWith('Plex asked about.' . $scan, $this->lines($attic, [], ['attic' => [ProviderRequestOutcome::NotFound->value => 8]], 'Movies and TV')[1][1]);
        self::assertStringNotContainsString('first scan', $this->lines($attic, [], ['attic' => [ProviderRequestOutcome::NotFound->value => 8]])[1][1], 'Every first scan finished.');
        self::assertStringNotContainsString('first scan', $this->lines($attic, [], ['attic' => [ProviderRequestOutcome::OwnKeyNeeded->value => 8]], 'Movies')[1][1], 'The scan is not the reason.');
    }

    public function testWhatIsLeftOutNamesTheConnectionAndTheSeriesOfBeforeTheKey(): void
    {
        $tvdb = new Connection('tvdb-1', 'TVDB', 'thetvdb', true, '', 443, true, '', '', '');

        self::assertSame([['text' => "TVDB's text, because its connection has no API key of your own.", 'connection' => 'tvdb-1', 'type' => 'thetvdb']], PlexProviderStatus::leftOut([$tvdb], Result::successWithInt(0)));
        $named = new Connection('tvdb-2', 'TVDB Home', 'thetvdb', true, '', 443, true, '', '', '');
        self::assertSame("TVDB's text, because the TVDB Home connection has no API key of your own.", PlexProviderStatus::leftOut([$named], Result::successWithInt(0))[0]['text']);
        self::assertStringStartsWith('1,234 series fetched from TVDB before', PlexProviderStatus::leftOut([], Result::successWithInt(1234))[0]['text']);
        self::assertSame([], PlexProviderStatus::leftOut([], Result::databaseFailure('No.')));
    }

    /**
     * @param list<array{machine: string, name: string, asked: int, former: int, connection?: string}> $servers
     * @param list<array{connection: Connection, machine: string, lists: bool, former: bool}> $listings
     * @param array<string, array<string, int>> $recent
     * @return list<array{string, string, int, bool}>
     */
    private function lines(array $servers, array $listings, array $recent = [], string $unscanned = ''): array
    {
        return array_map(
            static fn(PlexProviderStatusLine $line): array => [$line->tone->value, $line->text, $line->time, $line->steps],
            PlexProviderStatus::lines($servers, $listings, 214, self::NOW, $recent, $unscanned),
        );
    }

    /** @return array{machine: string, name: string, asked: int, former: int} */
    private function server(string $machine, int $asked): array
    {
        return ['machine' => $machine, 'name' => ucfirst($machine), 'asked' => $asked, 'former' => 0];
    }

    /** @return array{connection: Connection, machine: string, lists: bool, former: bool} */
    private function listing(bool $lists, bool $former = false): array
    {
        return ['connection' => new Connection('plex-1', 'Attic', 'plex', true, 'plex', 32400, false, '', 'key', ''), 'machine' => 'attic', 'lists' => $lists, 'former' => $former];
    }
}
