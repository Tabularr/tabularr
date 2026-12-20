<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\Config;
use App\Core\Http\HttpAnswerListener;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;

/** The listener hears each request of the client once, however it was sent, with its answer. */
final class HttpAnswerListenerTest extends TestCase
{
    use BuildsDestinationPolicy;

    /** @var list<array{string, string, int, string}> */
    private array $heard = [];

    public function testEveryKindOfRequestIsHeardOnce(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);
        $client = new FakeCurlHttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy(), $this->listener());
        $client->body = '[]';

        $client->get('https://sonarr.example/get', ['X-Api-Key: k']);
        $client->post('https://sonarr.example/post', [], ['a' => 1]);
        $client->status = 500;
        $client->put('https://sonarr.example/put', [], ['a' => 1]);
        $client->request('delete', 'https://sonarr.example/delete');
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);
        $client->getToStream('https://sonarr.example/stream', $sink);

        self::assertSame([
            ['GET', 'https://sonarr.example/get', 200, 'X-Api-Key: k'],
            ['POST', 'https://sonarr.example/post', 200, ''],
            ['PUT', 'https://sonarr.example/put', 500, ''],
            ['DELETE', 'https://sonarr.example/delete', 500, ''],
            ['GET', 'https://sonarr.example/stream', 500, ' with a stream'],
        ], $this->heard);
    }

    public function testEachRequestOfSeveralAtOnceIsHeard(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);
        $client = new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy(), $this->listener());

        // Nothing listens there, so every transfer fails at connect.
        $client->getConcurrent([7 => 'http://127.0.0.1:1/a', 9 => 'http://127.0.0.1:1/b'], ['X-Api-Key: k'], ['connect_timeout' => 1, 'timeout' => 2]);

        self::assertSame([['GET', 'http://127.0.0.1:1/a', 0, 'X-Api-Key: k'], ['GET', 'http://127.0.0.1:1/b', 0, 'X-Api-Key: k']], $this->heard);
    }

    private function listener(): HttpAnswerListener
    {
        $listener = self::createStub(HttpAnswerListener::class);
        $listener->method('heard')->willReturnCallback(function (string $method, string $url, array $headers, array $response, mixed $sink = null): void {
            self::assertIsInt($response['status']);
            $this->heard[] = [$method, $url, $response['status'], implode(', ', array_filter($headers, is_string(...))) . ($sink === null ? '' : ' with a stream')];
        });

        return $listener;
    }
}
