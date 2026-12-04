<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrTagProcessor;
use App\Core\Http\HttpClient;
use App\Core\Utils\StringUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Pins each Servarr operation's category to the producing class. */
final class ServarrLogCategoryTest extends TestCase
{
    #[DataProvider('operations')]
    public function testOperationUsesItsProducingClass(string $operation, string $expected): void
    {
        $logger = new SpyLogger();
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn([
            'ok' => false, 'status' => 503, 'body' => '', 'error' => 'unavailable',
            'errno' => 0, 'content_type' => '',
        ]);
        $failures = new ServarrFetchFailureTracker();
        $item = new ServarrItemClient($logger, $http, $failures);
        $tag = new ServarrTagClient($logger, $http, $failures);
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/movies/Example', 'http://localhost:7878', 'fixture');
        switch ($operation) {
            case 'item':
                $item->getItem($context, 1);
                break;
            case 'lookup':
                (new ServarrLookupClient($logger, $http, $failures, $item))->lookupItemId($context, '1');
                break;
            case 'tag':
                $tag->getAllTags($context);
                break;
            case 'processor':
                $strings = self::createStub(StringUtils::class);
                $strings->method('toSlug')->willReturn('');
                $result = (new ServarrTagProcessor($logger, $http, $strings, $item, $tag))->addTag($context, 1, '');
                self::assertTrue($result->isSuccess());
                self::assertFalse($result->getValue());
                break;
        }

        self::assertNotEmpty($logger->entries);
        self::assertSame($expected, $logger->entries[0]['category']);
        foreach ($logger->entries as $entry) {
            if ($entry['category'] !== null) {
                self::assertSame($expected, $entry['category']);
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function operations(): array
    {
        return [
            'item' => ['item', 'ServarrItemClient'],
            'lookup' => ['lookup', 'ServarrLookupClient'],
            'tag' => ['tag', 'ServarrTagClient'],
            'processor' => ['processor', 'ServarrTagProcessor'],
        ];
    }
}
