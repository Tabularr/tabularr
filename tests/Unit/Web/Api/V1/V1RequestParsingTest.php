<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Web\Api\V1\Http\Cursor;
use App\Web\Api\V1\Http\IncludeSpec;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\PageRequest;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The paging, sorting and include parameters every v1 collection shares. A bad value is a
 * `validation_failed` problem naming the parameter, never a silent default.
 */
final class V1RequestParsingTest extends TestCase
{
    public function testAPageDefaultsToFiftyFromTheStart(): void
    {
        $page = PageRequest::fromRequest($this->query([]));

        self::assertEquals(new PageRequest(50, null, false, self::titles()), $page);
        self::assertInstanceOf(PageRequest::class, $page);
        self::assertSame(51, $page->fetchLimit());
    }

    public function testAPageReadsItsLimitCursorAndTotal(): void
    {
        $cursor = Cursor::encode(['name' => 'Severance', 'id' => 812, PageRequest::COLLECTION_KEY => self::titles()]);

        $page = PageRequest::fromRequest($this->query(['limit' => '500', 'cursor' => $cursor, 'includeTotal' => 'true']));

        self::assertEquals(new PageRequest(500, ['name' => 'Severance', 'id' => 812], true, self::titles()), $page);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badPages(): iterable
    {
        yield 'limit zero' => [['limit' => '0'], 'limit'];
        yield 'limit over the cap' => [['limit' => '501'], 'limit'];
        yield 'limit not a number' => [['limit' => '10abc'], 'limit'];
        yield 'limit negative' => [['limit' => '-5'], 'limit'];
        yield 'cursor not base64url' => [['cursor' => 'a+b/c'], 'cursor'];
        yield 'cursor a list' => [['cursor' => Cursor::encode(['x' => 1]) . 'x'], 'cursor'];
        yield 'total not a boolean' => [['includeTotal' => 'yes'], 'includeTotal'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('badPages')]
    public function testABadPageNamesItsParameter(array $query, string $field): void
    {
        $this->assertNamesField(PageRequest::fromRequest($this->query($query)), $field);
    }

    public function testACursorRoundTripsAndRefusesWhatItDidNotIssue(): void
    {
        $keyset = ['addedAt' => '2026-10-31T14:05:00Z', 'id' => 7, 'gone' => null];

        self::assertSame($keyset, Cursor::decode(Cursor::encode($keyset)));
        self::assertNull(Cursor::decode(rtrim(strtr(base64_encode('[1,2]'), '+/', '-_'), '=')));
        self::assertNull(Cursor::decode(rtrim(strtr(base64_encode('{"a":{"b":1}}'), '+/', '-_'), '=')));
        self::assertNull(Cursor::decode(''));
    }

    public function testACursorServesOnlyTheCollectionThatIssuedIt(): void
    {
        $files = PageRequest::fromRequest(new Request('GET', '/api/v1/titles/7/files', []));
        self::assertInstanceOf(PageRequest::class, $files);
        [, $page] = Page::fromFetched(new PageRequest(1, null, false, $files->collection), [['id' => 1], ['id' => 2]], static fn(array $row): array => ['sort' => 'id', 'id' => $row['id']]);
        $cursor = ['cursor' => (string) $page->nextCursor];

        $again = PageRequest::fromRequest(new Request('GET', '/api/v1/titles/7/files', $cursor));
        self::assertInstanceOf(PageRequest::class, $again);
        self::assertSame(['sort' => 'id', 'id' => 1], $again->after);
        foreach (['/api/v1/files', '/api/v1/titles/8/files', '/api/v1/titles'] as $other) {
            $this->assertNamesField(PageRequest::fromRequest(new Request('GET', $other, $cursor)), 'cursor');
        }
    }

    public function testABodyOnAnOperationThatTakesNoFieldsSaysSo(): void
    {
        $body = JsonBody::optionalFromRequest(new Request('POST', '/api/v1/jobs/1/cancel', [], ['Content-Type' => 'application/json'], ['reason' => 'x']), []);

        $this->assertNamesField($body, '/reason');
        self::assertInstanceOf(Problem::class, $body);
        self::assertSame('This operation takes no body.', $body->detail);
    }

    public function testAFullFetchCarriesTheNextCursorFromTheLastRowKept(): void
    {
        $request = new PageRequest(2, null);

        [$rows, $page] = Page::fromFetched($request, [['id' => 1], ['id' => 2], ['id' => 3]], static fn(array $row): array => ['id' => $row['id']]);

        self::assertSame([['id' => 1], ['id' => 2]], $rows);
        self::assertSame(['id' => 2], Cursor::decode((string) $page->nextCursor));
    }

    public function testAShortFetchIsTheLastPage(): void
    {
        [$rows, $page] = Page::fromFetched(new PageRequest(2, null), [['id' => 1]], static fn(array $row): array => ['id' => $row['id']], 1);

        self::assertSame([['id' => 1]], $rows);
        self::assertSame(['limit' => 2, 'nextCursor' => null, 'total' => 1], $page->toArray());
    }

    public function testASortReadsDirectionsAndFallsBackToTheDefault(): void
    {
        $allowed = ['name', 'addedAt', 'id'];

        self::assertEquals(
            new SortSpec([['field' => 'addedAt', 'descending' => true], ['field' => 'name', 'descending' => false]]),
            SortSpec::fromRequest($this->query(['sort' => '-addedAt,name']), $allowed, 'name'),
        );
        self::assertEquals(
            new SortSpec([['field' => 'name', 'descending' => false]]),
            SortSpec::fromRequest($this->query([]), $allowed, 'name'),
        );
    }

    public function testASortRefusesAnUnknownOrRepeatedField(): void
    {
        $this->assertNamesField(SortSpec::fromRequest($this->query(['sort' => 'size']), ['name'], 'name'), 'sort');
        $this->assertNamesField(SortSpec::fromRequest($this->query(['sort' => 'name,-name']), ['name'], 'name'), 'sort');
    }

    public function testAnIncludeKeepsEachNameOnceAndRefusesTheRest(): void
    {
        $include = IncludeSpec::fromRequest($this->query(['include' => 'tags, volumes,tags']), ['tags', 'volumes']);

        self::assertEquals(new IncludeSpec(['tags', 'volumes']), $include);
        self::assertInstanceOf(IncludeSpec::class, $include);
        self::assertTrue($include->has('volumes'));
        self::assertFalse($include->has('files'));
        self::assertEquals(new IncludeSpec([]), IncludeSpec::fromRequest($this->query([]), ['tags']));
        $this->assertNamesField(IncludeSpec::fromRequest($this->query(['include' => 'files']), ['tags']), 'include');
    }

    /** The collection `/api/v1/titles` names in a cursor. */
    private static function titles(): string
    {
        return substr(hash('xxh3', '/api/v1/titles'), 0, 8);
    }

    /** @param array<string, string> $query */
    private function query(array $query): Request
    {
        return new Request('GET', '/api/v1/titles', $query);
    }

    private function assertNamesField(mixed $result, string $field): void
    {
        self::assertInstanceOf(Problem::class, $result);
        self::assertSame('validation_failed', $result->code->value);
        self::assertSame($field, $result->errors[0]->field);
    }
}
