<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Http;

use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * A v1 endpoint refuses a query parameter it does not take, and reads each filter it does
 * take or names the one that is invalid.
 */
final class QueryParametersTest extends TestCase
{
    public function testAnUnknownParameterIsRefusedByName(): void
    {
        $problem = QueryParameters::refuseUnknown($this->request(['knd' => 'movie']), ['kind']);

        self::assertInstanceOf(Problem::class, $problem);
        self::assertSame(['knd', 'unknown_parameter'], [$problem->errors[0]->field, $problem->errors[0]->code]);
        self::assertNull(QueryParameters::refuseUnknown($this->request(['kind' => 'movie']), ['kind']));
    }

    public function testAnIdFilterTakesAPositiveWholeNumber(): void
    {
        self::assertSame(12, QueryParameters::positiveInt($this->request(['tagId' => '12']), 'tagId'));
        self::assertNull(QueryParameters::positiveInt($this->request([]), 'tagId'));
        self::assertInstanceOf(Problem::class, QueryParameters::positiveInt($this->request(['tagId' => '0']), 'tagId'));
        self::assertInstanceOf(Problem::class, QueryParameters::positiveInt($this->request(['tagId' => '1e3']), 'tagId'));
    }

    public function testABooleanFilterTakesTrueOrFalse(): void
    {
        self::assertTrue(QueryParameters::bool($this->request(['archived' => 'true']), 'archived'));
        self::assertFalse(QueryParameters::bool($this->request(['archived' => 'false']), 'archived'));
        self::assertInstanceOf(Problem::class, QueryParameters::bool($this->request(['archived' => 'yes']), 'archived'));
    }

    public function testAnInstantIsReadAsStoredUtcText(): void
    {
        self::assertSame('2026-10-31 10:00:00', QueryParameters::instant($this->request(['updatedSince' => '2026-10-31T12:00:00+02:00']), 'updatedSince'));
        self::assertSame('2026-10-31 12:00:00', QueryParameters::instant($this->request(['updatedSince' => '2026-10-31T12:00:00Z']), 'updatedSince'));
        self::assertInstanceOf(Problem::class, QueryParameters::instant($this->request(['updatedSince' => 'yesterday']), 'updatedSince'));
        foreach (['2026-02-31T00:00:00Z', '2026-13-01T00:00:00Z', '2026-11-26T25:61:00Z', '2026-11-26T10:00:60Z'] as $noSuchInstant) {
            self::assertInstanceOf(Problem::class, QueryParameters::instant($this->request(['updatedSince' => $noSuchInstant]), 'updatedSince'), $noSuchInstant);
        }
    }

    public function testACollectionTakesIncludeTotalOnlyWhereItCountsCheaply(): void
    {
        $counted = CollectionRequest::fromRequest($this->request(['includeTotal' => 'true']), [], ['id'], 'id', offersTotal: true);
        self::assertInstanceOf(CollectionRequest::class, $counted);
        self::assertTrue($counted->page->includeTotal);

        $refused = CollectionRequest::fromRequest($this->request(['includeTotal' => 'true']), [], ['id'], 'id');
        self::assertInstanceOf(Problem::class, $refused);
        self::assertSame('includeTotal', $refused->errors[0]->field);
    }

    public function testACollectionOfOneFixedOrderTakesNoSort(): void
    {
        $refused = CollectionRequest::fromRequest($this->request(['sort' => 'name']), [], null);

        self::assertInstanceOf(Problem::class, $refused);
        self::assertSame('sort', $refused->errors[0]->field);
    }

    /** @param array<string, string> $query */
    private function request(array $query): Request
    {
        return new Request('GET', '/api/v1/titles', $query);
    }
}
