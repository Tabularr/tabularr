<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Json\JsonErrorText;

/**
 * Pins custom format response shapes and request failures through a fake transport.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ServarrCustomFormatClientTest extends TestCase
{
    /** @return array<string, array{string, string, mixed}> */
    public static function shapes(): array
    {
        $object = ['id' => 12, 'name' => 'Version', 'specifications' => [['name' => 'Release']]];
        return [
            'list' => ['list', json_encode([$object, null, 9, ['name' => 'Other']], JSON_THROW_ON_ERROR), [$object, ['name' => 'Other']]],
            'empty list' => ['list', '[]', []],
            'create' => ['create', json_encode($object, JSON_THROW_ON_ERROR), $object],
            'update' => ['update', json_encode($object, JSON_THROW_ON_ERROR), $object],
        ];
    }

    #[DataProvider('shapes')]
    public function testSuccessfulResponsesPreserveFieldsAndSendTheWholeObject(string $operation, string $body, mixed $expected): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body)]);
        $client = new ServarrCustomFormatClient($fixture->http, $fixture->logger);
        $context = self::context();
        $write = ['name' => 'Version', 'includeCustomFormatWhenRenaming' => true, 'specifications' => [['name' => 'Release']]];
        $result = match ($operation) {
            'create' => $client->create($context, $write),
            'update' => $client->update($context, 12, $write),
            default => $client->list($context),
        };
        $url = 'https://fixture.invalid/arr/api/v3/customformat';
        $request = match ($operation) {
            'create' => ['post', $url, ['X-Api-Key: ' . Fixture::SECRET], $write, ['log_failure' => false]],
            'update' => ['put', $url . '/12', ['X-Api-Key: ' . Fixture::SECRET], $write, ['log_failure' => false]],
            default => ['get', $url, ['X-Api-Key: ' . Fixture::SECRET], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
        };

        self::assertSame(
            [[true, null, '', null, 'info', $expected], [$request], []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    /** @return iterable<string, array{string, HttpResponse, string, ?string, string, list<string>, string}> */
    public static function failures(): iterable
    {
        $why = [
            'timeout' => 'Fixture did not answer at fixture.invalid; the request ran out of time.',
            'refused connection' => 'Fixture did not answer at fixture.invalid; nothing is accepting connections there.',
            '401' => 'Fixture at fixture.invalid refused the API key.',
            '403' => 'Fixture at fixture.invalid refused the API key.',
            '500' => 'Fixture at fixture.invalid answered with an error of its own.',
            'HTML' => 'Fixture at fixture.invalid sent an answer Tabularr could not read.',
            'scalar' => 'Fixture at fixture.invalid sent an answer Tabularr could not read.',
        ];
        foreach (['list' => 'GET', 'create' => 'POST', 'update' => 'PUT'] as $operation => $method) {
            $url = 'https://fixture.invalid/arr/api/v3/customformat' . ($operation === 'update' ? '/12' : '');
            foreach (Fixture::failures() as $name => [$response]) {
                $subtype = 'command_failure';
                $category = 'ServarrCustomFormatClient';
                $logs = [];
                $level = 'error';
                if ($response['status'] === 404) {
                    $message = 'Sonarr v4 is required to create custom formats (Fixture).';
                    $category = null;
                } elseif (!$response['ok']) {
                    $reason = match ((string) $name) {
                        '401' => ' Unauthorized', '403' => ' Forbidden', '500' => ' Internal error', default => '',
                    };
                    $message = $why[$name] . " $method $url: " . ($response['error'] ?? 'HTTP ' . $response['status'] . $reason);
                } elseif ($name === 'HTML') {
                    // The request's one line is logged, so the Result for it is a debug line.
                    $message = "$method $url returned invalid JSON.";
                    $subtype = 'invalid_json_failure';
                    $logs = [$why[$name] . " $method $url: " . JsonErrorText::of($response['body'])];
                    $level = 'debug';
                } else {
                    $message = $why[$name] . " $method $url: the answer was not a JSON array or object";
                }
                yield "$operation $name" => [$operation, $response, $subtype, $category, $message, $logs, $level];
            }
            foreach (['[]', '{}', '[{"id":12}]', '{"id":12}'] as $body) {
                if (($operation === 'list') === ($body !== '{"id":12}')) {
                    continue;
                }
                $message = $operation === 'list'
                    ? 'Custom format list from Fixture was not a JSON array.'
                    : "$method $url did not return a custom format object.";
                yield "$operation shape $body" => [$operation, Fixture::response($body), 'command_failure', 'ServarrCustomFormatClient', $message, [], 'error'];
            }
        }
    }

    /**
     * @param HttpResponse $response
     * @param list<string> $logs
     */
    #[DataProvider('failures')]
    public function testFailuresHaveSafeMessagesAndSpecificSubtypes(string $operation, array $response, string $subtype, ?string $category, string $message, array $logs, string $level): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $client = new ServarrCustomFormatClient($fixture->http, $fixture->logger);
        $result = match ($operation) {
            'create' => $client->create(self::context(), ['name' => 'Version']),
            'update' => $client->update(self::context(), 12, ['name' => 'Version']),
            default => $client->list(self::context()),
        };

        self::assertSame(
            [[false, $subtype, $message, $category, $level, null], $logs],
            [Fixture::result($result), $fixture->diagnostics()],
        );
    }

    public function testFailureUrlRedactsEmbeddedCredentials(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 500)]);
        $client = new ServarrCustomFormatClient($fixture->http, $fixture->logger);
        $result = $client->list(self::context('https://user:' . Fixture::SECRET . '@fixture.invalid/arr'));

        self::assertStringNotContainsString(Fixture::SECRET, $result->getMessage());
    }

    private static function context(string $baseUrl = 'https://fixture.invalid/arr'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        if ($meta === null) {
            self::fail('Unknown fixture type');
        }
        return new ServarrContext($meta, '/media', $baseUrl, Fixture::SECRET, connectionName: 'Fixture');
    }
}
