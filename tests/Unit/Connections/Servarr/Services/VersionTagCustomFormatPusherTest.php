<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\VersionTagCustomFormatPusher;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class VersionTagCustomFormatPusherTest extends TestCase
{
    /** @var ServarrCustomFormatClient&MockObject */
    private ServarrCustomFormatClient $client;

    /** @var MediaManagerSatelliteRepository&MockObject */
    private MediaManagerSatelliteRepository $repo;

    protected function setUp(): void
    {
        $this->client = $this->createMock(ServarrCustomFormatClient::class);
        $this->repo = $this->createMock(MediaManagerSatelliteRepository::class);
    }

    public function testFakeHttpSkipsCaseVariantsRepairsExistingObjectsAndRecreatesRenamedFormats(): void
    {
        $existing = ['id' => 12, 'name' => 'mbV2', 'includeCustomFormatWhenRenaming' => false,
            'specifications' => [['name' => 'Keep expression', 'fields' => [['name' => 'value', 'value' => 'custom-regex']]]]];
        $calls = [];
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with('http://localhost:8989/api/v3/customformat', ['X-Api-Key: key'])
            ->willReturn(['ok' => true, 'status' => 200, 'body' => json_encode([
                ['id' => 11, 'name' => ' MBv1 ', 'includeCustomFormatWhenRenaming' => true],
                $existing, ['id' => 13, 'name' => 'Renamed', 'includeCustomFormatWhenRenaming' => true],
            ]), 'error' => null]);
        $http->expects(self::once())->method('put')->willReturnCallback(
            static function (string $url, array $headers, array $body) use (&$calls): array {
                $calls[] = [$url, $headers, $body];
                return ['ok' => true, 'status' => 200, 'body' => '{"id":12}', 'error' => null];
            },
        );
        $http->expects(self::once())->method('post')->willReturnCallback(
            static function (string $url, array $headers, array $body) use (&$calls): array {
                $calls[] = [$url, $headers, $body];
                return ['ok' => true, 'status' => 201, 'body' => '{"id":14,"name":"MBv3"}', 'error' => null];
            },
        );
        $this->repo->expects(self::once())->method('getConnectionIdByConfigKey')->with('sonarr_main')->willReturn(Result::successWithInt(7));
        $this->repo->expects(self::once())->method('upsertServarrCustomFormats')->with(
            7,
            [['id' => 14, 'name' => 'MBv3', 'include_when_renaming' => 1]],
        );
        $reports = $this->pusher(3, client: new ServarrCustomFormatClient($http, self::createStub(LoggerInterface::class)))->push()->getValue();

        self::assertSame([
            'calls' => [
                ['http://localhost:8989/api/v3/customformat/12', ['X-Api-Key: key'], [...$existing, 'includeCustomFormatWhenRenaming' => true]],
                ['http://localhost:8989/api/v3/customformat', ['X-Api-Key: key'], [
                    'name' => 'MBv3', 'includeCustomFormatWhenRenaming' => true,
                    'specifications' => [['name' => 'MBv3', 'implementation' => 'ReleaseTitleSpecification',
                        'negate' => false, 'required' => true,
                        'fields' => [['name' => 'value', 'value' => '(\\b|\\d)(MBv3)\\b']]]],
                ]],
            ],
            'report' => ['connectionName' => 'Sonarr', 'type' => 'sonarr', 'created' => 1, 'alreadyPresent' => 1,
                'repaired' => 1, 'failed' => 0, 'createdNames' => ['MBv3'], 'alreadyPresentNames' => ['MBv1'],
                'repairedNames' => ['MBv2'], 'failedNames' => [],
                'message' => 'Sonarr: created MBv3, already present MBv1, turned on Include Custom Format when Renaming for MBv2.'],
        ], ['calls' => $calls, 'report' => $reports[0]]);
    }

    #[DataProvider('unexpectedLists')]
    public function testUnexpectedListShapesFailBeforeWriting(string $body): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => $body, 'error' => null]);
        $http->expects(self::never())->method('post');
        $http->expects(self::never())->method('put');
        $reports = $this->pusher(2, client: new ServarrCustomFormatClient($http, self::createStub(LoggerInterface::class)))->push()->getValue();

        self::assertSame([0, 0, 0, 2], [$reports[0]['created'], $reports[0]['alreadyPresent'], $reports[0]['repaired'], $reports[0]['failed']]);
    }

    /** @return iterable<string, array{string}> */
    public static function unexpectedLists(): iterable
    {
        yield 'object' => ['{"formats":[]}'];
        yield 'null' => ['null'];
        yield 'invalid JSON' => ['{'];
    }

    public function testMissingRepairIdsAndUnexpectedCreateShapesAreReportedByName(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(['ok' => true, 'status' => 200,
            'body' => '[{"name":"MBv1","includeCustomFormatWhenRenaming":false}]', 'error' => null]);
        $http->expects(self::never())->method('put');
        $http->expects(self::once())->method('post')->willReturn(['ok' => true, 'status' => 201, 'body' => '[]', 'error' => null]);
        $this->repo->expects(self::never())->method('upsertServarrCustomFormats');
        $reports = $this->pusher(2, client: new ServarrCustomFormatClient($http, self::createStub(LoggerInterface::class)))->push()->getValue();

        self::assertSame([0, 0, 2, ['MBv1', 'MBv2'], 'Sonarr: failed MBv1–MBv2.'], [
            $reports[0]['created'], $reports[0]['repaired'], $reports[0]['failed'], $reports[0]['failedNames'], $reports[0]['message'],
        ]);
    }

    public function testSkipsExistingNamesAndDoesNotRewriteRegex(): void
    {
        $existing = [
            [
                'id' => 11,
                'name' => 'MBv1',
                'includeCustomFormatWhenRenaming' => true,
                'specifications' => [['fields' => [['name' => 'value', 'value' => 'custom']]]],
            ],
        ];
        $this->client->method('list')->willReturn(Result::successWithArray($existing));
        $this->client->expects(self::never())->method('create');
        $this->client->expects(self::never())->method('update');
        $this->repo->expects(self::never())->method('upsertServarrCustomFormats');

        $reports = $this->pusher(1)->push()->getValue();
        self::assertSame(1, $reports[0]['alreadyPresent']);
        self::assertSame(0, $reports[0]['created']);
        self::assertSame('Sonarr: already present MBv1.', $reports[0]['message']);
        self::assertStringNotContainsString('created 0', $reports[0]['message']);
        self::assertStringNotContainsString('failed 0', $reports[0]['message']);
    }

    public function testRepairsRenameFlagWithFullObjectPut(): void
    {
        $existing = [
            'id' => 11,
            'name' => 'MBv1',
            'includeCustomFormatWhenRenaming' => false,
            'specifications' => [['name' => 'keep-me']],
        ];
        $this->client->method('list')->willReturn(Result::successWithArray([$existing]));
        $this->client->expects(self::once())->method('update')
            ->with(
                self::isInstanceOf(ServarrContext::class),
                11,
                self::callback(static function (array $body) use ($existing): bool {
                    return $body['includeCustomFormatWhenRenaming'] === true
                        && $body['specifications'] === $existing['specifications']
                        && $body['name'] === 'MBv1';
                }),
            )
            ->willReturn(Result::successWithArray(['id' => 11]));
        $this->client->expects(self::never())->method('create');

        $reports = $this->pusher(1)->push()->getValue();
        self::assertSame(1, $reports[0]['repaired']);
    }

    public function testContinuesAfterAMidLoopPostFailure(): void
    {
        $this->client->method('list')->willReturn(Result::successWithArray([]));
        $this->client->method('create')->willReturnOnConsecutiveCalls(
            Result::commandFailure('nope'),
            Result::successWithArray(['id' => 2, 'name' => 'MBv2']),
        );
        $this->repo->expects(self::once())->method('getConnectionIdByConfigKey')->with('sonarr_main')
            ->willReturn(Result::successWithInt(7));
        $this->repo->expects(self::once())->method('upsertServarrCustomFormats')
            ->with(7, [['id' => 2, 'name' => 'MBv2', 'include_when_renaming' => 1]]);

        $reports = $this->pusher(2)->push()->getValue();
        self::assertSame(1, $reports[0]['failed']);
        self::assertSame(1, $reports[0]['created']);
    }

    public function testEmptyConnectionListFails(): void
    {
        $result = $this->pusher(1, [])->push();
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No usable', $result->getMessage());
    }

    /**
     * An enabled-but-keyless Sonarr is not a connection to push to. Counting it
     * produced a permanent failure row in the report for a connection the settings page
     * had already refused to count when it decided whether to offer the button.
     */
    public function testAnUnusableConnectionIsNotPushedTo(): void
    {
        $result = $this->pusher(1, [
            new Connection('sonarr_broken', 'Sonarr Broken', 'sonarr', true, 'localhost', 8989, false, '', '', ''),
        ])->push();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No usable', $result->getMessage());
    }

    public function testFourOhFourOnSonarrV3IsACleanFailure(): void
    {
        $this->client->method('list')->willReturn(
            Result::commandFailure('Sonarr v4 is required to create custom formats (Sonarr).'),
        );
        $this->client->expects(self::never())->method('create');

        $reports = $this->pusher(2)->push()->getValue();
        self::assertSame(2, $reports[0]['failed']);
        self::assertStringContainsString('Sonarr v4', $reports[0]['message']);
    }

    /**
     * @param list<Connection>|null $connections
     */
    private function pusher(int $count, ?array $connections = null, ?ServarrCustomFormatClient $client = null): VersionTagCustomFormatPusher
    {
        $connection = new Connection(
            'sonarr_main',
            'Sonarr',
            'sonarr',
            true,
            'localhost',
            8989,
            false,
            '',
            'key',
            '',
        );
        $registry = self::createStub(ConnectionRegistry::class);
        // `?string $type = null` is the real signature, and ProviderAvailability asks for
        // the whole enabled set and narrows it itself. A callback typed `string $type`
        // fails on arity before the pusher's own logic is reached.
        $registry->method('getEnabledConnections')->willReturnCallback(
            static function (?string $type = null) use ($connections, $connection): array {
                if ($connections !== null) {
                    return $connections;
                }

                return $type === null || $type === 'sonarr' ? [$connection] : [];
            },
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://localhost:8989');

        $config = $this->createMock(Config::class);
        $config->expects(self::atLeastOnce())->method('settingInt')->with('tasks.version_tag.servarr_format_count')->willReturn($count);

        $styleFactory = self::createStub(VersionTagStyleFactory::class);
        $styleFactory->method('fromConfig')->willReturn(new VersionTagStyle(
            true,
            'MB',
            VersionTagWrap::Brackets,
            VersionTagPlacement::CustomFormats,
            '',
            '',
        ));

        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnCallback(static fn(Result $r): Result => $r);

        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new VersionTagCustomFormatPusher(
            new ProviderAvailability($registry),
            new ServarrConnectionContextFactory($registry),
            $client ?? $this->client,
            $this->repo,
            $styleFactory,
            $config,
            $handler,
        );
    }
}
