<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionNameAt;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRunAnswers;
use App\Connections\Registry\ConnectionRunWatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Connections\ConnectionReaches;

/**
 * On develop cbeeec4bc6 a run whose connection answered every request with HTTP 500 ended Completed
 * and named nothing, because the run heard only of connections that gave no answer. A run hears
 * every answer now, and names a connection that answered none of its requests well.
 */
final class ConnectionRunAnswersTest extends TestCase
{
    private ConnectionRunWatch $watch;
    private ConnectionRunAnswers $answers;

    protected function setUp(): void
    {
        $connections = [];
        foreach ([['sonarr', 8989], ['radarr', 7878], ['lidarr', 8686], ['plex', 32400], ['jellyfin', 8096], ['emby', 8097], ['bazarr', 6767]] as [$type, $port]) {
            $connections[$type . '_lab'] = new Connection($type . '_lab', 'Lab ' . ucfirst($type), $type, true, '192.168.1.201', $port, false, '', 'k', '');
        }
        $connections['sonarr_second'] = new Connection('sonarr_second', 'Second Sonarr', 'sonarr', true, '192.168.1.202', 8989, false, '', 'second-key', '');
        $connections['sonarr_third'] = new Connection('sonarr_third', 'Third Sonarr', 'sonarr', true, '192.168.1.202', 8989, false, '', 'third-key', '');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $connections[$key] ?? null);
        $registry->method('getConnections')->willReturn(array_values($connections));
        $this->watch = new ConnectionRunWatch(ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)), $registry, new SettableMonotonicClock());
        $this->answers = new ConnectionRunAnswers($this->watch, new ConnectionNameAt($registry));
        $this->watch->begin();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function apps(): iterable
    {
        yield 'Sonarr' => ['Lab Sonarr', '192.168.1.201:8989', '/api/v3/series/12'];
        yield 'Radarr' => ['Lab Radarr', '192.168.1.201:7878', '/api/v3/moviefile?movieId=12'];
        yield 'Lidarr' => ['Lab Lidarr', '192.168.1.201:8686', '/api/v1/artist'];
        yield 'Plex' => ['Lab Plex', '192.168.1.201:32400', '/library/metadata/12'];
        yield 'Jellyfin' => ['Lab Jellyfin', '192.168.1.201:8096', '/Items?ids=2f5c0b1d5b0f4f6c8a6b5d3c2e1f0a9b'];
        yield 'Emby' => ['Lab Emby', '192.168.1.201:8097', '/Library/Media/Updated'];
    }

    #[DataProvider('apps')]
    public function testAConnectionThatAnsweredOnlyWithErrorsIsNamedWithWhyAndStillAsked(string $name, string $address, string $path): void
    {
        $this->hear($address . $path, 500, '{"message":"database is locked"}');
        $this->hear($address . $path, 503);

        self::assertTrue($this->watch->mayAsk(strtolower(substr($name, 4)) . '_lab'), 'The run goes on asking.');
        self::assertSame("$name could not be read, so it was not told about the changes. The service at $address answered with an error of its own.", $this->sentences($name, $address));
        self::assertNull($this->watch->onlyOutages(), 'It is no outage the connection monitor finds, so the run is a failed task.');
    }

    #[DataProvider('apps')]
    public function testOneGoodAnswerIsEnough(string $name, string $address, string $path): void
    {
        $this->hear($address . $path, 500);
        $this->hear($address . $path, 200, '[]');
        $this->hear($address . $path, 500);

        self::assertSame('', $this->watch->sentences());
    }

    #[DataProvider('apps')]
    public function testAnAnswerThatIsNoJsonIsAnError(string $name, string $address, string $path): void
    {
        $this->hear($address . $path, 200, '<html><body>Sign in</body></html>', 'text/html');

        self::assertStringEndsWith("The answer from $address could not be read.", $this->sentences($name, $address));
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function answers(): iterable
    {
        yield 'not found for one series' => ['192.168.1.201:8989/api/v3/series/12', 404, false];
        yield 'not found for the files of one series' => ['192.168.1.201:8989/api/v3/episodefile?seriesId=12', 404, false];
        yield 'not found for several items' => ['192.168.1.201:32400/library/metadata/12,13', 404, false];
        yield 'a refused change' => ['192.168.1.201:8989/api/v3/command', 400, false];
        yield 'a refused API key, which the run has from elsewhere' => ['192.168.1.201:8989/api/v3/series', 401, false];
        yield 'no answer, which the run has from elsewhere' => ['192.168.1.201:8989/api/v3/series', 0, false];
        yield 'not found for the list of all series' => ['192.168.1.201:8989/api/v3/series', 404, true];
        yield 'not found for the list of libraries' => ['192.168.1.201:32400/library/sections', 404, true];
        yield 'not found for the report of changed folders' => ['192.168.1.201:8096/Library/Media/Updated', 404, true];
        yield 'a page the service sends every request to' => ['192.168.1.201:8989/api/v3/series/12', 302, true];
        yield 'too many requests' => ['192.168.1.201:8989/api/v3/series/12', 429, true];
        yield 'an error of its status page alone' => ['192.168.1.201:8989/api/v3/system/status', 500, false];
        yield 'an app that is neither a media manager nor a media server' => ['192.168.1.201:6767/api/series', 500, false];
        yield 'an address of no connection' => ['192.168.1.250/api/v3/series', 500, false];
    }

    #[DataProvider('answers')]
    public function testOnlyAnErrorOfTheServiceItselfCounts(string $url, int $status, bool $counts): void
    {
        $this->hear($url, $status);

        self::assertSame($counts, $this->watch->sentences() !== '');
    }

    /** A service can answer its status page while it answers nothing else. */
    public function testAStatusPageIsNoGoodAnswer(): void
    {
        foreach (['192.168.1.201:8989/api/v3/system/status' => 'Lab Sonarr', '192.168.1.201:32400/identity' => 'Lab Plex', '192.168.1.201:8096/System/Info/Public' => 'Lab Jellyfin'] as $url => $name) {
            $this->hear($url, 200, '{}');
            $this->hear(strstr($url, '/', true) . '/other', 500);
            self::assertStringContainsString($name, $this->watch->sentences());
        }
    }

    /** Plex answers a library scan with nothing, and Jellyfin a report of changed folders. */
    public function testAnEmptyAnswerToARequestThatStartsSomethingIsGood(): void
    {
        foreach ([['GET', '192.168.1.201:32400/library/sections/3/refresh?path=%2Fmedia'], ['POST', '192.168.1.201:8096/Library/Media/Updated'], ['PUT', '192.168.1.201:8989/api/v3/series/editor']] as [$method, $url]) {
            $this->hear($url, 500, method: $method);
            $this->hear($url, 200, method: $method);
        }
        self::assertSame('', $this->watch->sentences());

        $this->hear('192.168.1.201:7878/api/v3/movie', 200);
        self::assertStringContainsString('The answer from 192.168.1.201:7878 could not be read.', $this->watch->sentences(), 'A list that holds nothing is written [].');
    }

    /** The list of all series is written to a stream, whose start says whether it is JSON, and stays where it was. */
    public function testAStreamedAnswerIsReadFromItsStart(): void
    {
        foreach (['<html></html>' => true, ' [{"id":1}]' => false] as $body => $counts) {
            $sink = fopen('php://memory', 'w+b');
            self::assertIsResource($sink);
            fwrite($sink, $body);
            $this->hear('192.168.1.201:8989/api/v3/series', 200, sink: $sink);
            self::assertSame(strlen($body), ftell($sink));
            self::assertSame($counts, $this->watch->sentences() !== '');
        }
    }

    public function testAnAnswerThatWasCutOffSaysNothing(): void
    {
        $this->answers->heard('GET', 'http://192.168.1.201:8989/api/v3/series', [], ['ok' => false, 'status' => 200, 'body' => '[{', 'error' => 'Operation timed out', 'errno' => CURLE_OPERATION_TIMEDOUT, 'content_type' => 'application/json']);

        self::assertSame('', $this->watch->sentences());
        self::assertFalse($this->watch->answeredWell('sonarr_lab'));
    }

    public function testOfTwoConnectionsAtOneAddressTheOneWhoseKeyWasSentIsMeant(): void
    {
        $this->hear('192.168.1.202:8989/api/v3/series', 500, headers: ['X-Api-Key: third-key']);

        self::assertStringContainsString('Third Sonarr', $this->watch->sentences());
        self::assertStringNotContainsString('Second Sonarr', $this->watch->sentences());
    }

    public function testNothingIsHeardWhileNoRunIsOpen(): void
    {
        $this->watch->end();
        $this->hear('192.168.1.201:8989/api/v3/series', 500);
        $this->watch->begin();

        self::assertSame('', $this->watch->sentences());
    }

    private function sentences(string $name, string $address): string
    {
        $said = $this->watch->sentences();
        self::assertStringContainsString($name, $said);
        self::assertStringContainsString($address, $said);

        return $said;
    }

    /**
     * @param list<string> $headers
     * @param resource|null $sink
     */
    private function hear(string $url, int $status, string $body = '', string $type = 'application/json', string $method = '', array $headers = [], $sink = null): void
    {
        $method = $method !== '' ? $method : (str_ends_with($url, '/Updated') || str_ends_with($url, '/command') ? 'POST' : 'GET');
        $this->answers->heard($method, 'http://' . $url, $headers, ['ok' => $status >= 200 && $status < 400, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => CURLE_OK, 'content_type' => $type], $sink);
    }
}
