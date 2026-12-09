<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\FileFlows;

use App\Connections\FileFlows\FileFlowsConnectionTester;
use App\Connections\Registry\ConnectionHttp;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The FileFlows tester signs one status read and names each refusal FileFlows can give. */
final class FileFlowsConnectionTesterTest extends TestCase
{
    private const array CONNECTION = ['address' => 'fixture.invalid', 'port' => 19200, 'api_key' => 'lab-token'];

    public function testASignedStatusReadConnects(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"queue": 0, "processing": 0, "processingFiles": []}')]);
        $tester = new FileFlowsConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger));
        $result = $tester->test('fileflows', self::CONNECTION, []);

        self::assertSame(
            [['fileflows'], 'Connected to FileFlows.', null, ['get', 'http://fixture.invalid:19200/api/status']],
            [$tester->types(), $result->getValue()->message, $result->getValue()->version, array_slice($fixture->requests[0], 0, 2)],
        );
        $headers = $fixture->requests[0][2];
        self::assertIsArray($headers);
        self::assertContains('Accept: application/json', $headers);
        $signature = end($headers);
        self::assertIsString($signature);
        self::assertMatchesRegularExpression('/^X-Signature: [0-9a-f]{64}$/', $signature);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'API off or unlicensed' => [Fixture::response('', 404), 'FileFlows answered 404. Turn the API on in FileFlows under Config > API, which needs a FileFlows license.'];
        yield 'wrong token' => [Fixture::response('Unauthorized: Invalid signature', 401), 'FileFlows refused the API token (HTTP 401): Unauthorized: Invalid signature'];
        yield 'clock out of step' => [Fixture::response('Unauthorized: The request timestamp is too old, or the clocks are out of sync', 401), 'FileFlows refused the API token (HTTP 401): Unauthorized: The request timestamp is too old, or the clocks are out of sync'];
        yield 'bare 401' => [Fixture::response('', 401), 'FileFlows refused the API token (HTTP 401).'];
        yield 'unreachable' => [Fixture::response('', 0, 'Connection refused'), 'FileFlows did not answer at fixture.invalid:19200; nothing is accepting connections there.'];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('refusals')]
    public function testEachRefusalSaysWhy(array $response, string $message): void
    {
        /** @var array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string} $response */
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $result = (new FileFlowsConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))->test('fileflows', self::CONNECTION, []);

        self::assertSame([false, $message], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testAMissingTokenFailsWithoutARequest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = (new FileFlowsConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger)))->test('fileflows', ['address' => 'fixture.invalid'], []);

        self::assertSame([false, 'FileFlows needs its API token, from Config > API in FileFlows.', []], [$result->isSuccess(), $result->getMessage(), $fixture->requests]);
    }
}
