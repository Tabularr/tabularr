<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Config\Cli\RunOptions;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServarrFileEditorProcessorTest extends TestCase
{
    #[DataProvider('connectionTypes')]
    public function testRefusalAndTimeoutDoNotPreventTheNextPayload(string $type, string $endpoint, string $idField): void
    {
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(false);
        $http = $this->createMock(HttpClient::class);
        $calls = [];
        $http->expects(self::exactly(3))->method('put')->willReturnCallback(
            static function (string $url, array $headers, array $payload) use (&$calls): array {
                $calls[] = [$url, $headers, $payload];
                return match (count($calls)) {
                    1 => ['ok' => false, 'status' => 422, 'body' => 'refused', 'error' => null],
                    2 => ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out'],
                    default => ['ok' => true, 'status' => 202, 'body' => '{}', 'error' => null],
                };
            },
        );
        $meta = ServarrTypeMeta::forType($type);
        assert($meta !== null);
        $context = new ServarrContext($meta, '/media', 'http://fake', 'fake-key');
        $changes = [
            ['id' => 3, 'fields' => ['releaseGroup' => 'refused']],
            ['id' => 2, 'fields' => ['releaseGroup' => 'timeout']],
            ['id' => 1, 'fields' => ['releaseGroup' => 'accepted']],
        ];
        $result = (new ServarrFileEditorProcessor($options, self::createStub(LoggerInterface::class), $http))->updateFiles($context, $changes);

        self::assertSame([
            'calls' => array_map(static fn(array $change): array => [
                'http://fake' . $endpoint, ['X-Api-Key: fake-key'], [...$change['fields'], $idField => [$change['id']]],
            ], $changes),
            'results' => [
                ['fileIds' => [3], 'fields' => ['releaseGroup' => 'refused'], 'success' => false],
                ['fileIds' => [2], 'fields' => ['releaseGroup' => 'timeout'], 'success' => false],
                ['fileIds' => [1], 'fields' => ['releaseGroup' => 'accepted'], 'success' => true],
            ],
        ], ['calls' => $calls, 'results' => $result]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function connectionTypes(): iterable
    {
        yield 'Sonarr' => ['sonarr', '/api/v3/episodefile/editor', 'episodeFileIds'];
        yield 'Radarr' => ['radarr', '/api/v3/moviefile/editor', 'movieFileIds'];
        yield 'Lidarr' => ['lidarr', '/api/v1/trackfile/editor', 'trackFileIds'];
    }

    public function testDryRunReportsCanonicalPayloadWithoutSendingIt(): void
    {
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('put');
        $meta = ServarrTypeMeta::forType('sonarr');
        assert($meta !== null);
        $context = new ServarrContext($meta, '/media', 'http://fake', 'fake-key');
        $processor = new ServarrFileEditorProcessor($options, self::createStub(LoggerInterface::class), $http);

        self::assertSame(
            [['fileIds' => [1, 2], 'fields' => ['quality' => ['id' => 7, 'name' => 'HD']], 'success' => true]],
            $processor->updateFiles($context, [
                ['id' => 2, 'fields' => ['quality' => ['name' => 'HD', 'id' => 7]]],
                ['id' => 1, 'fields' => ['quality' => ['id' => 7, 'name' => 'HD']]],
                ['id' => 2, 'fields' => ['quality' => ['id' => 7, 'name' => 'HD']]],
            ]),
        );
    }

    public function testUpdateFilesBatchesIdenticalPayloadsBeforeCallingEditorEndpoint(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info');
        $logger->method('error');

        $calls = [];
        $httpClient = $this->createMock(HttpClient::class);
        $httpClient->expects($this->exactly(2))
            ->method('put')
            ->willReturnCallback(function (string $url, array $headers, array $payload) use (&$calls): array {
                $calls[] = [
                    'url'     => $url,
                    'headers' => $headers,
                    'payload' => $payload,
                ];

                return [
                    'ok'     => true,
                    'status' => 202,
                    'body'   => '{}',
                    'error'  => null,
                ];
            });

        $processor = new ServarrFileEditorProcessor($runOptions, $logger, $httpClient);
        /* @phpstan-ignore argument.type */
        $context = new ServarrContext(ServarrTypeMeta::forType('sonarr'), '/tmp/title', 'http://sonarr', 'api-key');

        $result = $processor->updateFiles($context, [
            [
                'id'     => 11,
                'fields' => ['languages' => [['id' => 8, 'name' => 'Japanese'], ['id' => 1, 'name' => 'English']]],
            ],
            [
                'id'     => 10,
                'fields' => ['languages' => [['id' => 1, 'name' => 'English'], ['id' => 8, 'name' => 'Japanese']]],
            ],
            [
                'id'     => 12,
                'fields' => ['languages' => [['id' => 1, 'name' => 'English']]],
            ],
        ]);

        $this->assertCount(2, $calls);
        $this->assertSame('http://sonarr/api/v3/episodefile/editor', $calls[0]['url']);
        $this->assertSame(['X-Api-Key: api-key'], $calls[0]['headers']);
        $this->assertSame([
            'languages'      => [
                ['id' => 1, 'name' => 'English'],
                ['id' => 8, 'name' => 'Japanese'],
            ],
            'episodeFileIds' => [10, 11],
        ], $calls[0]['payload']);
        $this->assertSame([
            'languages'      => [
                ['id' => 1, 'name' => 'English'],
            ],
            'episodeFileIds' => [12],
        ], $calls[1]['payload']);

        $this->assertSame([
            [
                'fileIds' => [10, 11],
                'fields'  => [
                    'languages' => [
                        ['id' => 1, 'name' => 'English'],
                        ['id' => 8, 'name' => 'Japanese'],
                    ],
                ],
                'success' => true,
            ],
            [
                'fileIds' => [12],
                'fields'  => [
                    'languages' => [
                        ['id' => 1, 'name' => 'English'],
                    ],
                ],
                'success' => true,
            ],
        ], $result);
    }

    /** Nested lists and scalar fields retain every value in one canonical batch. */
    public function testNestedListFieldsAreCanonicalAndDoNotStopLaterFields(): void
    {
        $options = self::createStub(RunOptions::class);
        $http = $this->createMock(HttpClient::class);
        $fields = ['a' => 'kept', 'b' => [['id' => 2, 'name' => 'two']], 'c' => ['id' => 7, 'name' => 'HD'], 'd' => [3, 1]];
        $http->expects(self::once())->method('put')->with(
            'http://fake/api/v3/episodefile/editor',
            ['X-Api-Key: key'],
            $fields + ['episodeFileIds' => [1, 2]],
        )->willReturn(['ok' => true, 'status' => 202, 'body' => '', 'error' => null]);
        $context = new ServarrContext(ServarrTypeMeta::forType('sonarr') ?? self::fail('Unknown type.'), '/title', 'http://fake', 'key');
        $result = (new ServarrFileEditorProcessor($options, self::createStub(LoggerInterface::class), $http))->updateFiles($context, [
            ['id' => 2, 'fields' => ['d' => [3, 1], 'c' => ['name' => 'HD', 'id' => 7], 'b' => [['name' => 'two', 'id' => 2]], 'a' => 'kept']],
            ['id' => 1, 'fields' => $fields], ['id' => 2, 'fields' => $fields],
        ]);

        self::assertSame([['fileIds' => [1, 2], 'fields' => $fields, 'success' => true]], $result);
    }

    /** Dry-run batches all changes even when their payloads differ. */
    public function testDryRunReturnsEveryIndependentPayload(): void
    {
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('put');
        $context = new ServarrContext(ServarrTypeMeta::forType('sonarr') ?? self::fail('Unknown type.'), '/title', 'http://fake', 'key');
        $result = (new ServarrFileEditorProcessor($options, self::createStub(LoggerInterface::class), $http))->updateFiles($context, [
            ['id' => 1, 'fields' => ['releaseGroup' => 'one']], ['id' => 2, 'fields' => ['releaseGroup' => 'two']],
        ]);
        self::assertSame([
            ['fileIds' => [1], 'fields' => ['releaseGroup' => 'one'], 'success' => true],
            ['fileIds' => [2], 'fields' => ['releaseGroup' => 'two'], 'success' => true],
        ], $result);
    }

}
