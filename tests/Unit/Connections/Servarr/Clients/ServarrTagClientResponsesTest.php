<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Library\TitleTags\Remote\RemoteTagRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Json\JsonErrorText;

/**
 * Pins tag detail responses, write outcomes, and cache invalidation.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ServarrTagClientResponsesTest extends TestCase
{
    /** @return iterable<string, array{string, string, RemoteTagRole, string}> */
    public static function roleEndpoints(): iterable
    {
        foreach (['sonarr' => 'v3', 'radarr' => 'v3', 'lidarr' => 'v1'] as $type => $version) {
            foreach ([
                'releaseprofile' => RemoteTagRole::ReleaseProfile, 'indexer' => RemoteTagRole::Indexer,
                'downloadclient' => RemoteTagRole::DownloadClient, 'notification' => RemoteTagRole::Notification,
                'importlist' => RemoteTagRole::ImportList,
            ] as $endpoint => $role) {
                yield "$type $endpoint" => [$type, $version, $role, $endpoint];
            }
        }
    }

    #[DataProvider('roleEndpoints')]
    public function testRoleNamesUseTheProductListEndpoint(string $type, string $version, RemoteTagRole $role, string $endpoint): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":3,"name":" No x265 "},{"id":4},{"id":0,"name":"invalid"},null]')]);

        $names = self::client($fixture)->getTagRoleNames(self::context($type), $role);

        self::assertSame([3 => 'No x265', 4 => ''], $names);
        self::assertSame([['get', "https://fixture.invalid/api/$version/$endpoint", ['X-Api-Key: ' . Fixture::SECRET], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]]], $fixture->requests);
        self::assertSame([], $fixture->diagnostics());
    }

    public function testOldRadarrReleaseProfilesUseUnnamedRestrictions(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 404), Fixture::response('[{"id":1,"required":"x265","tags":[3]}]')]);

        self::assertSame([1 => ''], self::client($fixture)->getTagRoleNames(self::context('radarr'), RemoteTagRole::ReleaseProfile));
        self::assertSame(['https://fixture.invalid/api/v3/releaseprofile', 'https://fixture.invalid/api/v3/restriction'], array_column($fixture->requests, 1));
        self::assertSame([], $fixture->diagnostics());
    }

    public function testDelayProfilesAndRulesReadNoNamesEndpoint(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), []);
        $client = self::client($fixture);

        self::assertSame([], $client->getTagRoleNames(self::context(), RemoteTagRole::DelayProfile));
        self::assertSame([], $client->getTagRoleNames(self::context(), RemoteTagRole::AutoTagRule));
        self::assertSame([], $fixture->requests);
    }

    /** @param HttpResponse $response */
    #[DataProvider('roleNameFailures')]
    public function testAFailedNameReadLogsAWarningAndReturnsNoNames(array $response): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);

        self::assertSame([], self::client($fixture)->getTagRoleNames(self::context('radarr'), RemoteTagRole::ReleaseProfile));
        self::assertCount(1, $fixture->requests);
        self::assertCount(1, $fixture->diagnostics());
        self::assertMatchesRegularExpression('/^Fixture (did not answer at|at) fixture\.invalid.* GET https:\/\/fixture\.invalid\/api\/v3\/releaseprofile: ./', $fixture->diagnostics()[0]);
        self::assertSame('warning', $fixture->logger->entries[0]['level']->value);
    }

    /** @return iterable<string, array{HttpResponse}> */
    public static function roleNameFailures(): iterable
    {
        yield 'timeout' => [Fixture::response('', 0, 'Operation timed out')];
        yield 'forbidden' => [Fixture::response('', 403)];
        yield 'server error' => [Fixture::response('', 500)];
        yield 'html' => [Fixture::response('<html>Bad gateway</html>')];
        yield 'scalar' => [Fixture::response('7')];
        yield 'object' => [Fixture::response('{"id":1}')];
    }

    public function testTagDetailPreservesMembershipAndSkipsScalarRows(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":2,"label":"anime","seriesIds":[7,8]},null,9,{"id":3,"movieIds":[]}]')]);
        $result = self::client($fixture)->getTagDetail(self::context());

        self::assertSame(
            [[true, null, '', null, 'info', [['id' => 2, 'label' => 'anime', 'seriesIds' => [7, 8]], ['id' => 3, 'movieIds' => []]]],
                [['get', 'https://fixture.invalid/api/v3/tag/detail', ['X-Api-Key: ' . Fixture::SECRET], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]]], []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    public function testAutoTaggingRulesKeepEveryObjectRow(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1,"name":"NOT X265","removeTagsAutomatically":true,"tags":[3]},null,"x"]')]);
        $result = self::client($fixture)->getAutoTaggingRules(self::context('lidarr'));

        self::assertSame(
            [[true, null, '1 auto tagging rule(s) read.', 'ServarrTagClient', 'debug', [['id' => 1, 'name' => 'NOT X265', 'removeTagsAutomatically' => true, 'tags' => [3]]]],
                [['get', 'https://fixture.invalid/api/v1/autotagging', ['X-Api-Key: ' . Fixture::SECRET], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]]], []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    /** Sonarr 3.0.10, Radarr 3.2.2 and Lidarr 1.0.2 answer 404, Lidarr with an empty body. */
    public function testAnAppWithoutAutoTaggingAnswersNoRulesAndLogsNothing(): void
    {
        foreach (['{"message":"NotFound"}', ''] as $body) {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body, 404)]);
            $result = self::client($fixture)->getAutoTaggingRules(self::context());

            self::assertSame(
                [[true, null, 'Fixture has no auto tagging rules.', 'ServarrTagClient', 'debug', []], []],
                [Fixture::result($result), $fixture->diagnostics()],
            );
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function autoTaggingFailures(): iterable
    {
        $at = ' GET https://fixture.invalid/api/v3/autotagging: ';
        yield 'timeout' => [Fixture::response('', 0, 'Operation timed out'), 'Fixture did not answer at fixture.invalid; the request ran out of time.' . $at . 'Operation timed out'];
        yield '500' => [Fixture::response('{"message":"Internal error"}', 500), 'Fixture at fixture.invalid answered with an error of its own.' . $at . 'HTTP 500'];
        yield 'HTML' => [Fixture::response('<html>Bad gateway</html>'), 'Fixture at fixture.invalid sent an answer Tabularr could not read.' . $at . JsonErrorText::of('<html>Bad gateway</html>')];
        yield 'scalar' => [Fixture::response('7'), 'Fixture at fixture.invalid sent an answer Tabularr could not read.' . $at . 'the answer was not a JSON array'];
    }

    /** @param HttpResponse $response */
    #[DataProvider('autoTaggingFailures')]
    public function testAFailedRulesReadIsAWarningAndAFailure(array $response, string $line): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $result = self::client($fixture)->getAutoTaggingRules(self::context());

        self::assertSame(
            [[false, 'command_failure', 'Could not read the auto tagging rules of Fixture.', 'ServarrTagClient', 'debug', null], [$line], 'warning'],
            [Fixture::result($result), $fixture->diagnostics(), ($fixture->logger->entries[0]['level'] ?? null)?->value],
        );
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function editors(): iterable
    {
        foreach (['sonarr' => ['series', 'v3'], 'radarr' => ['movie', 'v3'], 'lidarr' => ['artist', 'v1']] as $type => [$endpoint, $version]) {
            foreach (['add', 'remove'] as $operation) {
                yield "$type $operation" => [$type, $endpoint, $version, $operation];
            }
        }
    }

    #[DataProvider('editors')]
    public function testBulkEditorsSendTheCorrectItemVocabulary(string $type, string $endpoint, string $version, string $operation): void
    {
        $body = '[{"id":11,"title":"A","tags":[9,3]},{"id":"12","tags":["4"]},{"id":0,"tags":[1]},{"id":13},{"id":14,"tags":null},"x"]';
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body, 202)]);
        $result = self::client($fixture)->applyTag(self::context($type), 9, [11, 12], $operation);
        $verb = $operation === 'add' ? 'Added' : 'Removed';

        self::assertSame(
            [[true, null, "$verb tag 9 on 2 item(s).", 'ServarrTagClient', 'debug', [11 => [9, 3], 12 => [4]]],
                [['put', "https://fixture.invalid/api/$version/$endpoint/editor", ['X-Api-Key: ' . Fixture::SECRET], [$endpoint . 'Ids' => [11, 12], 'tags' => [9], 'applyTags' => $operation], ['log_failure' => false]]], []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    /** An editor answer with no body or no item list reports no item state. */
    #[DataProvider('itemlessAnswers')]
    public function testAnEditorAnswerWithoutItemsReportsNoTags(string $body): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body, 202)]);
        $result = self::client($fixture)->applyTag(self::context(), 9, [11], 'add');

        self::assertSame([true, []], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null]);
    }

    /** @return array<string, array{string}> */
    public static function itemlessAnswers(): array
    {
        return ['empty' => [''], 'object' => ['{"message":"Accepted"}'], 'empty list' => ['[]']];
    }

    public function testCreateTrimsTheLabelAndInvalidatesTheCachedCatalog(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1,"label":"old"}]'),
            Fixture::response('{"id":"9","label":"new"}', 201), Fixture::response('[{"id":9,"label":"new"}]')]);
        $client = self::client($fixture);
        $context = self::context();
        $before = $client->getAllTags($context);
        $created = $client->createTag($context, ' New ');
        $after = $client->getAllTags($context);

        self::assertSame(
            [[['id' => 1, 'label' => 'old']], [true, null, 'Remote tag created.', 'ServarrTagClient', 'debug', 9], [['id' => 9, 'label' => 'new']],
                [['get', 'https://fixture.invalid/api/v3/tag', ['X-Api-Key: ' . Fixture::SECRET], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
                    ['post', 'https://fixture.invalid/api/v3/tag', ['X-Api-Key: ' . Fixture::SECRET], ['label' => 'New'], ['log_failure' => false]],
                    ['get', 'https://fixture.invalid/api/v3/tag', ['X-Api-Key: ' . Fixture::SECRET], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]]]],
            [$before, Fixture::result($created), $after, $fixture->requests],
        );
    }

    /** @return array<string, array{string}> */
    public static function missingIds(): array
    {
        return ['missing' => ['{}'], 'zero' => ['{"id":0}'], 'negative' => ['{"id":-1}'], 'empty' => [''], 'list' => ['[]']];
    }

    #[DataProvider('missingIds')]
    public function testCreateRequiresAPositiveId(string $body): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body)]);
        $result = self::client($fixture)->createTag(self::context(), 'New');

        self::assertSame([false, 'command_failure', 'Creating the tag "New" on Fixture returned no ID.', 'ServarrTagClient', 'error', null], Fixture::result($result));
    }

    public function testInvalidArgumentsAndEmptyBatchesDoNotWrite(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $client = self::client($fixture);
        $blank = $client->createTag(self::context(), ' ');
        $invalid = $client->applyTag(self::context(), 9, [1], 'replace');
        $empty = $client->applyTag(self::context(), 9, [], 'add');

        self::assertSame(
            [[false, 'invalid_argument_failure', 'A remote tag needs a label.', 'ServarrTagClient', 'error', null],
                [false, 'invalid_argument_failure', 'applyTags is add or remove.', 'ServarrTagClient', 'error', null],
                [true, null, 'No items to tag.', 'ServarrTagClient', 'debug', []], []],
            [Fixture::result($blank), Fixture::result($invalid), Fixture::result($empty), $fixture->requests],
        );
    }

    /** @return iterable<string, array{string, HttpResponse, string, string, string, list<string>}> */
    public static function failures(): iterable
    {
        $why = [
            'timeout' => 'Fixture did not answer at fixture.invalid; the request ran out of time.',
            'refused connection' => 'Fixture did not answer at fixture.invalid; nothing is accepting connections there.',
            '401' => 'Fixture at fixture.invalid refused the API key.',
            '403' => 'Fixture at fixture.invalid refused the API key.',
            '404' => 'Fixture at fixture.invalid answered with an error of its own.',
            '500' => 'Fixture at fixture.invalid answered with an error of its own.',
            'HTML' => 'Fixture at fixture.invalid sent an answer Tabularr could not read.',
            'scalar' => 'Fixture at fixture.invalid sent an answer Tabularr could not read.',
        ];
        foreach (['detail', 'create', 'apply'] as $operation) {
            foreach (Fixture::failures() as $name => [$response]) {
                $subtype = 'command_failure';
                if ($operation === 'detail') {
                    // The request's one line is logged, so the Result for it is a debug line.
                    $detail = match ($name) {
                        'HTML' => JsonErrorText::of($response['body']),
                        'scalar' => 'the answer was not a JSON array',
                        default => $response['error'] ?? ('HTTP ' . $response['status']),
                    };
                    yield "$operation $name" => [$operation, $response, $subtype, 'Could not read the tag catalog from Fixture.', 'debug', [$why[$name] . ' GET https://fixture.invalid/api/v3/tag/detail: ' . $detail]];
                    continue;
                }
                // A write's Result is the one line, which its caller logs.
                $method = $operation === 'create' ? 'POST' : 'PUT';
                $url = 'https://fixture.invalid/api/v3/' . ($operation === 'create' ? 'tag' : 'series/editor');
                $reason = match ((string) $name) {
                    '401' => 'Unauthorized', '403' => 'Forbidden', '404' => 'Not found', '500' => 'Internal error', default => '',
                };
                $detail = match ($name) {
                    'HTML' => JsonErrorText::of($response['body']),
                    'scalar' => 'the answer was not a JSON array or object',
                    default => $response['status'] > 0 ? 'HTTP ' . $response['status'] . ' ' . $reason : (string) $response['error'],
                };
                if ($name === 'HTML') {
                    $subtype = 'invalid_json_failure';
                }
                yield "$operation $name" => [$operation, $response, $subtype, $why[$name] . " $method $url: " . $detail, 'error', []];
            }
        }
    }

    /**
     * @param HttpResponse $response
     * @param list<string> $logs
     */
    #[DataProvider('failures')]
    public function testFailuresPinResultMessagesAndLoggedDiagnostics(string $operation, array $response, string $subtype, string $message, string $level, array $logs): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $client = self::client($fixture);
        $result = match ($operation) {
            'create' => $client->createTag(self::context(), 'New'),
            'apply' => $client->applyTag(self::context(), 9, [1], 'add'),
            default => $client->getTagDetail(self::context()),
        };

        self::assertSame(
            [[false, $subtype, $message, 'ServarrTagClient', $level, null], $logs],
            [Fixture::result($result), $fixture->diagnostics()],
        );
    }

    public function testARefusedWriteRetainsTheCachedCatalogAndRedactsTheFailureUrl(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1,"label":"old"}]'), Fixture::response('', 500)]);
        $client = self::client($fixture);
        $context = self::context();
        $before = $client->getAllTags($context);
        $result = $client->createTag($context, 'New');
        $after = $client->getAllTags($context);
        $redacted = $client->createTag(self::context('sonarr', 'https://user:' . Fixture::SECRET . '@fixture.invalid'), 'New');

        self::assertSame(
            [false, $before, 3, 'Fixture at fixture.invalid answered with an error of its own. POST https://user:[redacted]@fixture.invalid/api/v3/tag: HTTP 500'],
            [$result->isSuccess(), $after, count($fixture->requests), $redacted->getMessage()],
        );
    }

    private static function client(Fixture $fixture): ServarrTagClient
    {
        return new ServarrTagClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
    }

    private static function context(string $type = 'sonarr', string $baseUrl = 'https://fixture.invalid'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            self::fail('Unknown fixture type');
        }
        return new ServarrContext($meta, '/media', $baseUrl, Fixture::SECRET, connectionName: 'Fixture');
    }
}
