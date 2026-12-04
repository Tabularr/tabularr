<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\RequestBodyMembers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The members of a body's largest object are counted without decoding it. */
final class RequestBodyMembersTest extends TestCase
{
    /** The count is the largest object's own, so many small objects never add up to a large one. */
    #[DataProvider('bodies')]
    public function testItSaysWhetherTheLargestObjectIsPastTheLimit(string $raw, int $limit, bool $exceeds): void
    {
        self::assertSame($exceeds, RequestBodyMembers::jsonExceeds($raw, $limit));
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function bodies(): iterable
    {
        yield 'three members at a limit of three' => ['{"a":1,"b":2,"c":3}', 3, false];
        yield 'three members at a limit of two' => ['{"a":1,"b":2,"c":3}', 2, true];
        yield 'the inner object is the larger' => ['{"a":{"b":1,"c":2,"d":3}}', 2, true];
        yield 'the outer object is the larger' => ['{"a":{"b":1},"c":2,"d":3}', 2, true];
        yield 'an object inside a list' => ['[[{"a":1,"b":2,"c":3}]]', 2, true];
        yield 'small objects do not add up' => ['[{"a":1,"b":2},{"a":1,"b":2},{"a":1,"b":2}]', 2, false];
        yield 'members after a closed object count for the outer one' => ['{"a":{"x":1},"b":{"y":2},"c":3}', 2, true];
        yield 'a colon in a value is no member' => ['{"a":"b:c:d:e"}', 1, false];
        yield 'a colon in a key is no member' => ['{"a:b:c":1,"d":2}', 2, false];
        yield 'an escaped quotation mark does not end a string' => ['{"a":"\\":\\":\\":"}', 1, false];
        yield 'a backslash before the closing mark is escaped itself' => ['{"a":"\\\\","b":1,"c":2}', 2, true];
        yield 'braces in a string open nothing' => ['{"a":"{{{{","b":"}}}}","c":1}', 3, false];
        yield 'a string that never closes ends the count' => ['{"a":1,"b":":::::', 2, false];
        yield 'colons outside every object are no members' => [':::::', 2, false];
        yield 'white space between the tokens' => ["{\n  \"a\" : 1,\n  \"b\" : 2,\n  \"c\" : 3\n}", 2, true];
        yield 'no body' => ['', 0, false];
    }

    /** `json_decode()` reads no deeper than 512 levels, so nothing past them is decoded or counted. */
    public function testNothingIsCountedPastTheDepthJsonIsReadTo(): void
    {
        $large = '{"a":1,"b":2,"c":3}';

        self::assertTrue(RequestBodyMembers::jsonExceeds(str_repeat('{"n":', 511) . $large, 2));
        self::assertFalse(RequestBodyMembers::jsonExceeds(str_repeat('{"n":', 512) . $large, 2));
        self::assertNull(json_decode(str_repeat('{"n":', 512) . $large . str_repeat('}', 512), true));
    }

    /** A form's fields are its pairs that have a value, which is what the app's own parser keeps. */
    public function testAFormIsCountedByItsFields(): void
    {
        self::assertFalse(RequestBodyMembers::formExceeds('a=1&b=2&c=3', 3));
        self::assertTrue(RequestBodyMembers::formExceeds('a=1&b=2&c=3', 2));
        self::assertFalse(RequestBodyMembers::formExceeds('a&b&c&d=1', 1));
        self::assertFalse(RequestBodyMembers::formExceeds('a=b=c=d', 1));
    }
}
