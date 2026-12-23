<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Tags;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Tags\PlexRemoteTagGateway;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Json\JsonErrorText;

/**
 * Pins Plex label batching and catalog parsing through the real API adapter.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class PlexRemoteTagGatewayResponsesTest extends TestCase
{
    /** @return array<string, array{string, string, ?string}> */
    public static function labels(): array
    {
        return ['key' => [' Key ', 'Fallback', 'Key'], 'fallback' => [' ', ' Label ', 'Label'], 'empty' => [' ', ' ', null]];
    }

    #[DataProvider('labels')]
    public function testLabelsResolveWithoutCreatingAnything(string $key, string $label, ?string $name): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = self::gateway($fixture)->ensureRemoteTag(self::target(), $key, $label);
        $expected = $name === null
            ? [false, 'invalid_argument_failure', 'This mapping names no remote label.', 'PlexRemoteTagGateway', 'error', null]
            : [true, null, 'Plex label resolved.', null, 'debug', new RemoteTagIdentity($name, $name)];

        self::assertEquals([$expected, []], [Fixture::result($result), $fixture->requests]);
    }

    /** @return array<string, array{string, list<RemoteTagIdentity>}> */
    public static function catalogs(): array
    {
        return [
            'labels' => ['{"MediaContainer":{"Directory":[{"id":77,"tag":" Sci-Fi "},null,{"id":"","tag":"Empty"},{"id":78,"tag":" "},{"id":79,"tag":"Netflix"}]}}',
                [new RemoteTagIdentity('Sci-Fi', 'Sci-Fi', '77'), new RemoteTagIdentity('Netflix', 'Netflix', '79')]],
            'empty' => ['{"MediaContainer":{}}', []],
            'scalar directory' => ['{"MediaContainer":{"Directory":false}}', []],
        ];
    }

    /** @param list<RemoteTagIdentity> $catalog */
    #[DataProvider('catalogs')]
    public function testCatalogsHaveLabelsAndNoMembership(string $body, array $catalog): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body)]);
        $result = self::gateway($fixture)->readSnapshot(self::target());

        self::assertEquals(
            [[true, null, CountFormatter::withNoun(count($catalog), 'Plex label', 'Plex labels') . ' read from Fixture.', null, 'debug', new RemoteTagSnapshot($catalog, [], false)],
                [['get', 'https://fixture.invalid/library/tags?type=11', ['Accept: application/json', 'X-Plex-Token: ' . Fixture::SECRET], self::options()]], []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    /** @return array<string, array{RemoteTagOperation, string, string}> */
    public static function operations(): array
    {
        return ['add' => [RemoteTagOperation::Add, 'label%5B0%5D.tag.tag', 'Added'],
            'remove' => [RemoteTagOperation::Remove, 'label%5B%5D.tag.tag-', 'Removed']];
    }

    #[DataProvider('operations')]
    public function testWritesGroupBySectionAndTypeAndDeduplicateRatingKeys(RemoteTagOperation $operation, string $parameter, string $verb): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 200)]);
        $items = [new RemoteTagItem(1, ' 11 ', ' 4 ', 'MOVIE'), new RemoteTagItem(2, '12', '4', 'movie'),
            new RemoteTagItem(3, '13', '4', 'series'), new RemoteTagItem(4, '14', '5', 'SERIES'), new RemoteTagItem(5, '11', '4', 'movie')];
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Sci-Fi & Family', 'Label'), $items, $operation);
        $requests = [];
        foreach (['4/all?type=1&id=11%2C12', '4/all?type=2&id=13', '5/all?type=2&id=14'] as $group) {
            $requests[] = ['request', 'PUT', "https://fixture.invalid/library/sections/$group&$parameter=Sci-Fi+%26+Family&label.locked=1",
                ['Accept: application/json', 'X-Plex-Token: ' . Fixture::SECRET], null, self::options()];
        }

        self::assertEquals(
            [[true, null, "$verb the label on 4 items.", null, 'debug', new RemoteTagApplyOutcome([5, 2, 3, 4])], $requests, []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    /**
     * A music title here is an album, so its label goes on the Plex album, type 9, in its own
     * section's request. A library type the app does not know is refused rather than sent with a
     * guessed type.
     */
    public function testAnAlbumIsLabeledAsAnAlbumAndAnUnknownTypeIsRefused(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 200)]);
        $items = [new RemoteTagItem(1, '11', '4', 'movie'), new RemoteTagItem(2, '12', '5', 'album'), new RemoteTagItem(3, '13', '5', 'show')];
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Label', 'Label'), $items, RemoteTagOperation::Add);
        $error = '1 title carries no Plex section, type, or rating key.';

        self::assertEquals(
            [[true, null, $error, 'PlexRemoteTagGateway', 'warning', new RemoteTagApplyOutcome([1, 2], $error)], [
                'https://fixture.invalid/library/sections/4/all?type=1&id=11&label%5B0%5D.tag.tag=Label&label.locked=1',
                'https://fixture.invalid/library/sections/5/all?type=9&id=12&label%5B0%5D.tag.tag=Label&label.locked=1',
            ]],
            [Fixture::result($result), array_map(static fn(array $request): string => Cast::toString($request[2]), $fixture->requests)],
        );
    }

    public function testARefusedChunkDoesNotPreventTheNextChunkFromLanding(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('error', 500), Fixture::response('', 200)]);
        $items = [];
        for ($id = 1; $id <= SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE + 1; $id++) {
            $items[] = new RemoteTagItem($id, (string) $id, '4', 'movie');
        }
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Label', 'Label'), $items, RemoteTagOperation::Add);
        $firstUrl = 'https://fixture.invalid/library/sections/4/all?type=1&id=' . implode('%2C', range(1, SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE)) . '&label%5B0%5D.tag.tag=Label&label.locked=1';
        $error = 'Plex at fixture.invalid answered with an error of its own. PUT ' . $firstUrl . ': HTTP 500 error';

        self::assertEquals(
            [[true, null, $error, 'PlexRemoteTagGateway', 'warning', new RemoteTagApplyOutcome([SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE + 1], $error)], 2],
            [Fixture::result($result), count($fixture->requests)],
        );
    }

    /** Successful label chunks report all accepted title IDs across the chunk boundary. */
    public function testEverySuccessfulChunkReportsItsAcceptedTitles(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 204)]);
        $ids = range(1, SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE + 1);
        $items = array_map(static fn(int $id): RemoteTagItem => new RemoteTagItem($id, (string) $id, '4', 'movie'), $ids);
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Label', 'Label'), $items, RemoteTagOperation::Add);
        self::assertTrue($result->isSuccess());
        self::assertSame($ids, $result->getValue()->acceptedTitleIds);
        self::assertCount(2, $fixture->requests);
    }

    public function testUnaddressableItemsProduceAPartialOutcome(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 200)]);
        $items = [new RemoteTagItem(1, '11', '4', 'movie'), new RemoteTagItem(2, '12', '4', 'unknown'),
            new RemoteTagItem(3, '13', ' ', 'movie'), new RemoteTagItem(4, ' ', '4', 'movie'), new RemoteTagItem(5, '15')];
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Label', 'Label'), $items, RemoteTagOperation::Add);
        $error = '4 titles carry no Plex section, type, or rating key.';

        self::assertEquals(
            [[true, null, $error, 'PlexRemoteTagGateway', 'warning', new RemoteTagApplyOutcome([1], $error)], 1],
            [Fixture::result($result), count($fixture->requests)],
        );
    }

    /**
     * A read-back of several labels reads the catalog once and asks each label once for each
     * section, and a label named by its number in the catalog is read as that label. Each label's
     * answer is handed on before the next label is asked for, so no two are in memory together.
     */
    public function testAReadBackOfSeveralLabelsReadsTheCatalogOnceAndHandsEachAnswerOn(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"MediaContainer":{"Directory":[{"id":77,"tag":"Kids"},{"id":79,"tag":"Netflix"}]}}'),
            Fixture::response('{"MediaContainer":{"Metadata":[{"ratingKey":"10"}]}}'),
            Fixture::response('{"MediaContainer":{"Metadata":[{"ratingKey":"11"}]}}'),
        ]);
        $items = [new RemoteTagItem(1, '10', '3', 'movie'), new RemoteTagItem(2, '11', '3', 'movie')];

        $answers = [];
        $result = self::gateway($fixture)->readBackTags(
            self::target(),
            [new RemoteTagIdentity('kids', 'kids'), new RemoteTagIdentity('79', '79')],
            $items,
            static function (array $answer) use (&$answers, $fixture): Result {
                $answers[] = [count($fixture->requests), $answer];

                return Result::success();
            },
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            [2, ['kids' => ['10' => true, '11' => false]]],
            [3, ['79' => ['10' => false, '11' => true]]],
        ], $answers);
        self::assertSame(
            ['https://fixture.invalid/library/tags?type=11',
                'https://fixture.invalid/library/sections/3/all?type=1&label=77',
                'https://fixture.invalid/library/sections/3/all?type=1&label=79'],
            array_map(static fn(array $request): string => Cast::toString($request[1]), $fixture->requests),
        );
    }

    /** An answer that could not be taken ends the read, and no further label is asked for. */
    public function testAReadBackEndsWhenAnAnswerIsNotTaken(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"MediaContainer":{"Directory":[{"id":77,"tag":"Kids"},{"id":79,"tag":"Netflix"}]}}'),
            Fixture::response('{"MediaContainer":{"Metadata":[{"ratingKey":"10"}]}}'),
        ]);

        $result = self::gateway($fixture)->readBackTags(
            self::target(),
            [new RemoteTagIdentity('kids', 'kids'), new RemoteTagIdentity('Netflix', 'Netflix')],
            [new RemoteTagItem(1, '10', '3', 'movie')],
            static fn(array $answer): Result => Result::databaseFailure('The answer could not be written.'),
        );

        self::assertTrue($result->isFailure());
        self::assertSame('The answer could not be written.', $result->getMessage());
        self::assertCount(2, $fixture->requests);
    }

    public function testAnEmptyBatchSucceedsWithoutARequest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Label', 'Label'), [], RemoteTagOperation::Add);

        self::assertEquals(
            [[true, null, 'Added the label on 0 items.', null, 'debug', new RemoteTagApplyOutcome([])], []],
            [Fixture::result($result), $fixture->requests],
        );
    }

    /** @return array<string, array{string, string}> */
    public static function missingCredentials(): array
    {
        return ['URL' => ['', Fixture::SECRET], 'token' => ['https://fixture.invalid', '']];
    }

    #[DataProvider('missingCredentials')]
    public function testMissingCredentialsRefuseReadsAndWrites(string $url, string $token): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $gateway = self::gateway($fixture);
        $target = new RemoteTagConnection(4, 'plex', 'Fixture', 'plex', $url, $token);
        $read = $gateway->readSnapshot($target);
        $write = $gateway->apply($target, new RemoteTagIdentity('Label', 'Label'), [new RemoteTagItem(1, '11', '4', 'movie')], RemoteTagOperation::Add);
        $expected = [false, 'command_failure', 'No usable address or token for Fixture.', 'PlexRemoteTagGateway', 'error', null];

        self::assertSame([$expected, $expected, []], [Fixture::result($read), Fixture::result($write), $fixture->requests]);
    }

    /** @return iterable<string, array{HttpResponse, string, string, string}> */
    public static function failures(): iterable
    {
        $url = 'https://fixture.invalid/library/tags?type=11';
        $why = [
            'timeout' => 'Plex did not answer at fixture.invalid; the request ran out of time.',
            'refused connection' => 'Plex did not answer at fixture.invalid; nothing is accepting connections there.',
            '401' => 'Plex at fixture.invalid refused the token.',
            '403' => 'Plex at fixture.invalid refused the token.',
            '404' => 'Plex at fixture.invalid answered with an error of its own.',
            '500' => 'Plex at fixture.invalid answered with an error of its own.',
        ];
        $said = ['401' => 'Unauthorized', '403' => 'Forbidden', '404' => 'Not found', '500' => 'Internal error'];
        $unreadable = 'Plex at fixture.invalid sent an answer Tabularr could not read.';
        foreach (Fixture::failures() as $name => [$response]) {
            $subtype = 'runtime_failure';
            $level = 'warning';
            if ($response['body'] === '') {
                $message = $why[$name] . ' GET ' . $url . ': ' . $response['error'];
            } elseif ($name === 'HTML') {
                $subtype = 'invalid_json_failure';
                $level = 'error';
                $message = $unreadable . ' GET ' . $url . ': ' . JsonErrorText::of($response['body']);
            } elseif ($name === 'scalar') {
                $message = $unreadable . ' GET ' . $url . ': the answer holds no MediaContainer';
            } else {
                $message = $why[$name] . ' GET ' . $url . ': HTTP ' . $response['status'] . ' ' . $said[$name];
            }
            yield $name => [$response, $subtype, $message, $level];
        }
    }

    /** @param HttpResponse $response */
    #[DataProvider('failures')]
    public function testCatalogFailuresPropagateWithoutExposingTheToken(array $response, string $subtype, string $message, string $level): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $result = self::gateway($fixture)->readSnapshot(self::target());

        self::assertSame(
            [[false, $subtype, $message, 'PlexApiClient', $level, null], []],
            [Fixture::result($result), $fixture->diagnostics()],
        );
    }

    /**
     * Each write Plex did not take, with the one line its Result carries: why, then the method, the
     * address, and the raw error.
     *
     * @return iterable<string, array{HttpResponse, string, bool}>
     */
    public static function writeFailures(): iterable
    {
        $url = 'https://fixture.invalid/library/sections/4/all?type=1&id=11&label%5B0%5D.tag.tag=Label&label.locked=1';
        $why = [
            'timeout' => 'Plex did not answer at fixture.invalid; the request ran out of time.',
            'refused connection' => 'Plex did not answer at fixture.invalid; nothing is accepting connections there.',
            '401' => 'Plex at fixture.invalid refused the token.',
            '403' => 'Plex at fixture.invalid refused the token.',
            '404' => 'Plex at fixture.invalid answered with an error of its own.',
            '500' => 'Plex at fixture.invalid answered with an error of its own.',
        ];
        $said = ['401' => 'Unauthorized', '403' => 'Forbidden', '404' => 'Not found', '500' => 'Internal error'];
        foreach (Fixture::failures() as $name => [$response]) {
            if ($response['ok']) {
                continue;
            }
            $message = $response['body'] === ''
                ? $why[$name] . ' PUT ' . $url . ': ' . $response['error']
                : $why[$name] . ' PUT ' . $url . ': HTTP ' . $response['status'] . ' ' . $said[$name];
            // A server that gives nothing, a refused token included, leaves the write unanswered.
            yield 'write ' . $name => [$response, $message, !in_array((string) $name, ['404', '500'], true)];
        }
    }

    /** @param HttpResponse $response */
    #[DataProvider('writeFailures')]
    public function testRefusedWritesLeaveTheTitleUnaccepted(array $response, string $message, bool $unanswered): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $result = self::gateway($fixture)->apply(self::target(), new RemoteTagIdentity('Label', 'Label'), [new RemoteTagItem(1, '11', '4', 'movie')], RemoteTagOperation::Add);

        self::assertEquals(
            [[true, null, $message, 'PlexRemoteTagGateway', 'warning', new RemoteTagApplyOutcome([], $message, unanswered: $unanswered)], []],
            [Fixture::result($result), $fixture->diagnostics()],
        );
    }

    private static function gateway(Fixture $fixture): PlexRemoteTagGateway
    {
        return new PlexRemoteTagGateway(new PlexApiClient($fixture->logger, $fixture->http));
    }

    private static function target(): RemoteTagConnection
    {
        return new RemoteTagConnection(4, 'plex', 'Fixture', 'plex', 'https://fixture.invalid', Fixture::SECRET);
    }

    /**
     * The options of a read and of a write, whose failed answer is its Result's one line, so the
     * HTTP client logs none of its own.
     *
     * @return array<string, mixed>
     */
    private static function options(): array
    {
        return ['connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
            'timeout' => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS, 'follow_location' => true, 'log_failure' => false];
    }
}
