<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrTagProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\StringUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;

final class ServarrTagProcessorTest extends TestCase
{
    public function testGetTagsRefreshesCachedTagMapWhenAnItemReferencesUnknownTagIds(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug');
        $logger->method('info');
        $logger->method('error');
        $logger->method('logThrowable');

        $httpClient = self::createStub(HttpClient::class);
        $stringUtils = new StringUtils($logger);

        $itemProvider = $this->createMock(ServarrItemClient::class);
        $itemProvider->expects($this->once())
            ->method('getItem')
            ->willReturn(['tags' => [24, 183]]);

        $tagProvider = $this->createMock(ServarrTagClient::class);
        $tagProvider->expects($this->exactly(2))
            ->method('getAllTagsMap')
            ->willReturnOnConsecutiveCalls(
                [
                    'id'   => [24 => '-kitsune'],
                    'full' => [24 => ['id' => 24, 'label' => '-kitsune']],
                ],
                [
                    'id'   => [24 => '-kitsune', 183 => '-ember'],
                    'full' => [
                        24  => ['id' => 24, 'label' => '-kitsune'],
                        183 => ['id' => 183, 'label' => '-ember'],
                    ],
                ],
            );
        $tagProvider->expects($this->once())
            ->method('invalidate');

        $processor = new ServarrTagProcessor($logger, $httpClient, $stringUtils, $itemProvider, $tagProvider);
        /* @phpstan-ignore argument.type */
        $context = new ServarrContext(ServarrTypeMeta::forType('sonarr'), '/tmp/title', 'http://sonarr', 'api-key');

        $result = $processor->getTags($context, 101);

        $this->assertSame([
            ['id' => 24, 'label' => '-kitsune', 'tag' => ['id' => 24, 'label' => '-kitsune']],
            ['id' => 183, 'label' => '-ember', 'tag' => ['id' => 183, 'label' => '-ember']],
        ], $result);
    }

    public function testAddTagInvalidatesCachedTagListAfterCreatingANewTag(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug');
        $logger->method('info');
        $logger->method('error');
        $logger->method('logThrowable');

        $httpClient = $this->createMock(HttpClient::class);
        $httpClient->expects($this->once())
            ->method('post')
            ->with(
                'http://sonarr/api/v3/tag',
                ['X-Api-Key: api-key', 'Content-Type: application/json'],
                ['label' => '-ember'],
            )
            ->willReturn([
                'ok'     => true,
                'status' => 201,
                'body'   => '{"id":183,"label":"-ember"}',
                'error'  => null,
            ]);
        $httpClient->expects($this->once())
            ->method('put')
            ->with(
                'http://sonarr/api/v3/series/101',
                ['X-Api-Key: api-key', 'Content-Type: application/json'],
                ['tags' => [183]],
            )
            ->willReturn([
                'ok'     => true,
                'status' => 202,
                'body'   => '{}',
                'error'  => null,
            ]);

        $stringUtils = new StringUtils($logger);

        $itemProvider = $this->createMock(ServarrItemClient::class);
        $itemProvider->expects($this->once())
            ->method('getItem')
            ->with($this->isInstanceOf(ServarrContext::class), 101)
            ->willReturn(['tags' => []]);
        $itemProvider->expects($this->once())
            ->method('invalidate')
            ->with($this->isInstanceOf(ServarrContext::class), 101);

        $tagProvider = $this->createMock(ServarrTagClient::class);
        $tagProvider->expects($this->once())
            ->method('findTagIdByLabel')
            ->with($this->isInstanceOf(ServarrContext::class), '-ember')
            ->willReturn(null);
        $tagProvider->expects($this->once())
            ->method('invalidate')
            ->with($this->isInstanceOf(ServarrContext::class));

        $processor = new ServarrTagProcessor($logger, $httpClient, $stringUtils, $itemProvider, $tagProvider);
        /* @phpstan-ignore argument.type */
        $context = new ServarrContext(ServarrTypeMeta::forType('sonarr'), '/tmp/title', 'http://sonarr', 'api-key');

        $result = $processor->addTag($context, 101, '-ember');
    }

    /** Tag addition preserves unrelated fields and invalidates only successful writes. */
    #[DataProvider('tagAdditions')]
    public function testAddTagHandlesWriteDecisions(string $case, string $type): void
    {
        $context = $this->context($type);
        $logger = self::createStub(LoggerInterface::class);
        if (in_array($case, ['create HTTP failure', 'create invalid JSON'], true)) {
            $logger = $this->createMock(LoggerInterface::class);
            if ($case === 'create HTTP failure') {
                $logger->expects(self::once())->method('error')->with(ConnectionTypeCatalog::label($type) . ' at servarr.invalid answered with an error of its own. POST http://servarr.invalid/api/' . ($type === 'lidarr' ? 'v1' : 'v3') . '/tag: HTTP 503 {"id":"183"}');
            } else {
                $logger->expects(self::once())->method('error')->with('Tag creation response is invalid JSON: ' . JsonErrorText::of('{'));
                $logger->expects(self::never())->method('logThrowable');
            }
        }
        $http = $this->createMock(HttpClient::class);
        $items = $this->createMock(ServarrItemClient::class);
        $tags = $this->createMock(ServarrTagClient::class);
        $creates = str_starts_with($case, 'create');
        $body = match ($case) {
            'create invalid JSON' => '{',
            'create missing id' => '{}',
            'create scalar' => 'null',
            default => '{"id":"183"}',
        };
        $tags->expects($case === 'empty' ? self::never() : self::once())->method('findTagIdByLabel')
            ->with($context, 'fresh-tag')->willReturn($creates ? null : 183);
        $http->expects($creates ? self::once() : self::never())->method('post')
            ->with($context->getApiPrefix() . '/tag', ['X-Api-Key: api-key', 'Content-Type: application/json'], ['label' => 'fresh-tag'])
            ->willReturn(['ok' => $case !== 'create HTTP failure', 'status' => 503, 'body' => $body, 'error' => null]);
        $tags->expects(in_array($case, ['create success', 'create missing id', 'create scalar'], true) ? self::once() : self::never())
            ->method('invalidate')->with($context);
        $item = match ($case) {
            'missing item' => null,
            'missing tags' => ['title' => 'Film'],
            'malformed tags' => ['title' => 'Film', 'tags' => 'bad'],
            'duplicate' => ['title' => 'Film', 'tags' => [183]],
            default => ['title' => 'Film', 'tags' => [5]],
        };
        $items->method('getItem')->willReturn($item);
        $writes = in_array($case, ['existing', 'missing tags', 'malformed tags', 'create success', 'PUT body failure', 'PUT status failure'], true);
        $succeeds = $writes && !str_starts_with($case, 'PUT');
        $expectedItem = ['title' => 'Film', 'tags' => in_array($case, ['missing tags', 'malformed tags'], true) ? [183] : [5, 183]];
        if ($writes) {
            $http->expects(self::once())->method('put')
                ->with(
                    $context->getApiPrefix() . '/' . $context->getEndpoint() . '/101',
                    ['X-Api-Key: api-key', 'Content-Type: application/json'],
                    $expectedItem,
                )
                ->willReturn(['ok' => $succeeds, 'status' => 502, 'body' => $case === 'PUT body failure' ? 'Unavailable' : '', 'error' => null]);
        } else {
            $http->expects(self::never())->method('put');
        }
        $items->expects($succeeds ? self::once() : self::never())->method('invalidate')->with($context, 101);
        $processor = new ServarrTagProcessor($logger, $http, new StringUtils($logger), $items, $tags);

        $result = $processor->addTag($context, 101, $case === 'empty' ? '' : 'Fresh Tag');
        $failed = in_array($case, ['create HTTP failure', 'create invalid JSON', 'create missing id', 'create scalar', 'missing item', 'PUT body failure', 'PUT status failure'], true);
        self::assertSame($failed, $result->isFailure());
        if (!$failed) {
            self::assertSame($succeeds, $result->getValue());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function tagAdditions(): iterable
    {
        foreach (['empty', 'create HTTP failure', 'create invalid JSON', 'create missing id', 'create scalar',
            'missing item', 'duplicate', 'missing tags', 'malformed tags', 'existing', 'create success',
            'PUT body failure', 'PUT status failure'] as $case) {
            yield $case => [$case, 'sonarr'];
        }
        yield 'Radarr endpoint' => ['existing', 'radarr'];
        yield 'Lidarr endpoint' => ['existing', 'lidarr'];
    }

    /** Removal sends a dense tag list and preserves every unrelated tag. */
    #[DataProvider('tagRemovals')]
    public function testRemoveTagHandlesWriteDecisions(string $case, string $type): void
    {
        $context = $this->context($type);
        $logger = self::createStub(LoggerInterface::class);
        $http = $this->createMock(HttpClient::class);
        $items = $this->createMock(ServarrItemClient::class);
        $tags = $this->createMock(ServarrTagClient::class);
        $tags->expects($case === 'empty' ? self::never() : self::once())->method('findTagIdByLabel')
            ->with($context, 'fresh-tag')->willReturn($case === 'unknown tag' ? null : 183);
        $items->method('getItem')->willReturn(match ($case) {
            'missing item' => null,
            'missing tags' => ['title' => 'Film'],
            'malformed tags' => ['title' => 'Film', 'tags' => 'bad'],
            'absent tag' => ['title' => 'Film', 'tags' => [5]],
            'string id only' => ['title' => 'Film', 'tags' => ['183']],
            default => ['title' => 'Film', 'tags' => [183, 5, '183', 7]],
        });
        $writes = in_array($case, ['success', 'PUT body failure', 'PUT status failure'], true);
        $succeeds = $case === 'success';
        if ($writes) {
            $http->expects(self::once())->method('put')
                ->with(
                    $context->getApiPrefix() . '/' . $context->getEndpoint() . '/101',
                    ['X-Api-Key: api-key', 'Content-Type: application/json'],
                    ['title' => 'Film', 'tags' => [5, 7]],
                )
                ->willReturn(['ok' => $succeeds, 'status' => 503, 'body' => $case === 'PUT body failure' ? 'Unavailable' : '', 'error' => null]);
        } else {
            $http->expects(self::never())->method('put');
        }
        $items->expects($succeeds ? self::once() : self::never())->method('invalidate')->with($context, 101);
        $processor = new ServarrTagProcessor($logger, $http, new StringUtils($logger), $items, $tags);

        $result = $processor->removeTag($context, 101, $case === 'empty' ? '' : 'Fresh Tag');
        $failed = in_array($case, ['missing item', 'PUT body failure', 'PUT status failure'], true);
        self::assertSame($failed, $result->isFailure());
        if (!$failed) {
            self::assertSame($succeeds, $result->getValue());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function tagRemovals(): iterable
    {
        foreach (['empty', 'unknown tag', 'missing item', 'missing tags', 'malformed tags', 'absent tag',
            'string id only', 'success', 'PUT body failure', 'PUT status failure'] as $case) {
            yield $case => [$case, 'sonarr'];
        }
        yield 'Radarr endpoint' => ['success', 'radarr'];
        yield 'Lidarr endpoint' => ['success', 'lidarr'];
    }

    /**
     * An item with no tags has none, and an item whose read went unanswered has null, and neither
     * loads the tag catalog.
     * @param array<string, mixed>|null $item
     */
    #[DataProvider('emptyItems')]
    public function testGetTagsOfAnItemWithNoTagsOrNoAnswerLoadsNoCatalog(?array $item): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $items = self::createStub(ServarrItemClient::class);
        $items->method('getItem')->willReturn($item);
        $tags = $this->createMock(ServarrTagClient::class);
        $tags->expects(self::never())->method('getAllTagsMap');
        $processor = new ServarrTagProcessor($logger, self::createStub(HttpClient::class), new StringUtils($logger), $items, $tags);

        self::assertSame($item === null ? null : [], $processor->getTags($this->context('sonarr'), 101));
    }

    /**
     * An item the app did not answer the read of has unknown tags, which null says, so a caller
     * does not take them for none.
     *
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function emptyItems(): iterable
    {
        yield 'missing item' => [null];
        yield 'missing tags' => [[]];
        yield 'empty tags' => [['tags' => []]];
        yield 'malformed tags' => [['tags' => 'bad']];
    }

    /** Catalog fallback retains unknown IDs after one refresh. */
    #[DataProvider('tagCatalogs')]
    public function testGetTagsPreservesCatalogDataAndUnknownIds(bool $unknown): void
    {
        $context = $this->context('sonarr');
        $logger = self::createStub(LoggerInterface::class);
        $items = self::createStub(ServarrItemClient::class);
        $items->method('getItem')->willReturn(['tags' => $unknown ? [24, 183] : [24]]);
        $tags = $this->createMock(ServarrTagClient::class);
        $record = ['id' => 24, 'label' => 'fresh', 'extra' => 'retained'];
        $tags->expects($unknown ? self::exactly(2) : self::once())->method('getAllTagsMap')
            ->with($context)->willReturn(['id' => [24 => 'fresh'], 'full' => [24 => $record]]);
        $tags->expects($unknown ? self::once() : self::never())->method('invalidate')->with($context);
        $expected = [['id' => 24, 'label' => 'fresh', 'tag' => $record]];
        if ($unknown) {
            $expected[] = ['id' => 183, 'label' => 'unknown-tag-183', 'tag' => ['id' => 183, 'label' => 'unknown-tag-183']];
        }
        $processor = new ServarrTagProcessor($logger, self::createStub(HttpClient::class), new StringUtils($logger), $items, $tags);

        self::assertSame($expected, $processor->getTags($context, 101));
    }

    /** @return iterable<string, array{bool}> */
    public static function tagCatalogs(): iterable
    {
        yield 'known' => [false];
        yield 'unknown after refresh' => [true];
    }

    /** Failed tag writes log one line that says why, with the HTTP status and the first line of the remote body. */
    #[DataProvider('failedTagWrites')]
    public function testFailedTagWriteReportsTheRemoteReason(string $operation, string $body, string $expected): void
    {
        $context = $this->context('sonarr');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with($expected);
        $http = self::createStub(HttpClient::class);
        $http->method('put')->willReturn(['ok' => false, 'status' => 503, 'body' => $body, 'error' => null]);
        $items = self::createStub(ServarrItemClient::class);
        $items->method('getItem')->willReturn(['tags' => $operation === 'addTag' ? [] : [183]]);
        $tags = self::createStub(ServarrTagClient::class);
        $tags->method('findTagIdByLabel')->willReturn(183);
        $processor = new ServarrTagProcessor($logger, $http, new StringUtils($logger), $items, $tags);

        $processor->{$operation}($context, 101, 'Fresh Tag');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function failedTagWrites(): iterable
    {
        $line = 'Sonarr at servarr.invalid answered with an error of its own. PUT http://servarr.invalid/api/v3/series/101: HTTP 503';
        yield 'add body' => ['addTag', 'Unavailable', $line . ' Unavailable'];
        yield 'add status' => ['addTag', '', $line];
        yield 'remove body' => ['removeTag', 'Unavailable', $line . ' Unavailable'];
        yield 'remove status' => ['removeTag', '', $line];
    }

    /** A rejected label warns once without reading or changing remote tags. */
    #[DataProvider('emptyTagActions')]
    public function testEmptySanitizedTagWarnsWithoutSendingARequest(string $type, string $service, string $entity, string $operation, string $action): void
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/tmp/title', 'http://servarr.invalid', 'api-key', connectionName: $service);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');
        $logger->expects(self::once())->method('warning')->with(
            'Tag "   " was not ' . $action . ' ' . $service . ' ' . $entity . ' 101: it has no letter or digit a tag can keep.',
            'ServarrTagProcessor',
        );
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('get');
        $http->expects(self::never())->method('post');
        $http->expects(self::never())->method('put');
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::never())->method('getItem');
        $tags = $this->createMock(ServarrTagClient::class);
        $tags->expects(self::never())->method('findTagIdByLabel');
        $processor = new ServarrTagProcessor($logger, $http, new StringUtils($logger), $items, $tags);

        $processor->{$operation}($context, 101, '   ');
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function emptyTagActions(): iterable
    {
        foreach ([['sonarr', 'My Sonarr', 'series'], ['radarr', 'My Radarr', 'movie']] as [$type, $service, $entity]) {
            yield $type . ' add' => [$type, $service, $entity, 'addTag', 'added to'];
            yield $type . ' remove' => [$type, $service, $entity, 'removeTag', 'removed from'];
        }
    }

    /** Builds a context for an isolated HTTP double. */
    private function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type) ?? self::fail('Unsupported fixture type.');
        return new ServarrContext($meta, '/tmp/title', 'http://servarr.invalid', 'api-key');
    }
}
