<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry\Detection;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\ConnectionDetector;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Http\HttpClient;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/** Detection sends every detector's probes at once and keeps what each detector recognizes. */
final class ConnectionDetectionTest extends TestCase
{
    public function testABlankHostAsksThisComputerAndKeepsEachRecognizedAnswer(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('getEach')
            ->with(
                [['url' => 'http://127.0.0.1:1/a', 'headers' => ['Accept: */*']], ['url' => 'http://127.0.0.1:2/b', 'headers' => ['Accept: */*']], ['url' => 'http://127.0.0.1:1/c', 'headers' => ['Accept: */*']]],
                self::callback(static fn(array $options): bool => $options['connect_timeout'] === SettingsRegistry::CONNECTION_DETECTION_CONNECT_TIMEOUT_SECONDS && $options['follow_location'] === true),
            )
            ->willReturn([Fixture::response('yes'), Fixture::response('', 0, 'Connection refused'), Fixture::response('yes')]);

        $result = $this->detection($http)->detect('  ');

        self::assertTrue($result->isSuccess());
        self::assertEquals([new DetectedService('one', '127.0.0.1', 1, false)], $result->getValue());
    }

    public function testSeveralHostsGoOutAtOnceAndOnePortIsKeptOnEachHost(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('getEach')
            ->with(self::callback(static fn(array $requests): bool => array_column($requests, 'url') === [
                'http://127.0.0.1:1/a', 'http://127.0.0.1:2/b', 'http://127.0.0.1:1/c',
                'http://host.docker.internal:1/a', 'http://host.docker.internal:2/b', 'http://host.docker.internal:1/c',
            ]))
            ->willReturn([Fixture::response('yes'), Fixture::response('no'), Fixture::response('no'), Fixture::response('yes'), Fixture::response('yes'), Fixture::response('no')]);

        $result = $this->detection($http)->detectOn(['', 'HOST.docker.internal', '127.0.0.1']);

        self::assertTrue($result->isSuccess());
        self::assertEquals(
            [new DetectedService('one', '127.0.0.1', 1, false), new DetectedService('one', 'host.docker.internal', 1, false), new DetectedService('two', 'host.docker.internal', 2, false)],
            $result->getValue(),
        );
    }

    /** A server that answers at two hosts, or that a connection reaches by another name, is one server. */
    public function testAServerIsListedOnceAndNotWhenAConnectionAnswersWithItsId(): void
    {
        $connection = static fn(string $type, string $address): Connection => new Connection($type, $type, $type, true, $address, 7000, false, '', 'key', '');
        $asked = [];
        $http = self::createStub(HttpClient::class);
        $http->method('getEach')->willReturnCallback(static function (array $requests) use (&$asked): array {
            $asked = array_column($requests, 'url');
            $answers = [
                'http://127.0.0.1:1/a' => 'id-one', 'http://box.internal:1/a' => 'id-one',
                'http://127.0.0.1:2/b' => 'id-two', 'http://nas.lan:7000/id' => 'id-two',
            ];

            return array_map(static fn(mixed $url): array => Fixture::response($answers[Cast::toString($url)] ?? 'no'), $asked);
        });

        $result = $this->detection($http)->detectOn(['127.0.0.1', 'box.internal'], [$connection('two', 'nas.lan'), $connection('one', ' '), $connection('other', 'nas.lan')]);

        self::assertTrue($result->isSuccess());
        self::assertEquals([new DetectedService('one', '127.0.0.1', 1, false, id: 'id-one')], $result->getValue());
        self::assertSame('http://nas.lan:7000/id', array_pop($asked), 'A connection with no address or no detector is not asked.');
        self::assertCount(6, $asked);
    }

    /** Two connections of one type that answer with no id leave every service on the list. */
    public function testAnAnswerWithNoIdHidesNothing(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getEach')->willReturnCallback(static fn(array $requests): array => array_map(static fn(): array => Fixture::response('yes'), $requests));
        $connection = new Connection('one', 'One', 'one', true, 'nas.lan', 7000, false, '', 'key', '');

        $result = $this->detection($http)->detectOn(['127.0.0.1'], [$connection]);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $result->getValue());
    }

    public function testOneHostThatIsMoreThanANameRefusesTheWholeRequest(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('getEach');

        $result = $this->detection($http)->detectOn(['127.0.0.1', 'nas:8989']);

        self::assertTrue($result->isFailure());
        self::assertSame(ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
    }

    /** @return array<string, array{string}> */
    public static function refusedHosts(): array
    {
        return [
            'a scheme'     => ['http://nas'],
            'a port'       => ['nas:8989'],
            'a path'       => ['nas/sonarr'],
            'a space'      => ['my nas'],
            'bare IPv6'    => ['::1'],
        ];
    }

    #[DataProvider('refusedHosts')]
    public function testAHostWithMoreThanANameIsRefusedBeforeAnythingIsSent(string $host): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('getEach');

        $result = $this->detection($http)->detect($host);

        self::assertSame([false, ResultSubtype::InvalidArgumentFailure], [$result->isSuccess(), $result->getSubtype()]);
    }

    public function testAcceptedHosts(): void
    {
        self::assertSame(
            [true, true, true, true],
            [ConnectionDetection::isHost('nas.lan'), ConnectionDetection::isHost('10.0.0.5'), ConnectionDetection::isHost('[::1]'), ConnectionDetection::isHost('server-2')],
        );
    }

    private function detection(HttpClient $http): ConnectionDetection
    {
        $detector = new class implements ConnectionDetector {
            public function types(): array
            {
                return ['one', 'two'];
            }

            public function probes(string $host): array
            {
                return [
                    new DetectionProbe('http://' . $host . ':1/a', $host, 1, false, ['one']),
                    new DetectionProbe('http://' . $host . ':2/b', $host, 2, false, ['two']),
                    new DetectionProbe('http://' . $host . ':1/c', $host, 1, false, ['one']),
                ];
            }

            public function identify(DetectionProbe $probe, array $response): ?DetectedService
            {
                $id = str_starts_with($response['body'], 'id-') ? $response['body'] : '';

                return $response['body'] === 'yes' || $id !== '' ? new DetectedService($probe->types[0], $probe->host, $probe->port, $probe->ssl, id: $id) : null;
            }

            public function idProbe(Connection $connection): DetectionProbe
            {
                return new DetectionProbe('http://' . $connection->address . ':' . $connection->port . '/id', $connection->address, $connection->port, false, [$connection->type]);
            }
        };
        $logger = new SpyLogger();

        return new ConnectionDetection(new ConnectionDetectorRegistry(['one' => $detector, 'two' => $detector]), new ConnectionHttp($http, $logger), $logger);
    }
}
