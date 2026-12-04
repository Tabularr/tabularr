<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;

final class JsonTest extends TestCase
{
    // -------------------------------------------------------------------------
    // withoutBom
    // -------------------------------------------------------------------------

    public function testWithoutBomDropsALeadingUtf8ByteOrderMark(): void
    {
        $this->assertSame('{"a":1}', Json::withoutBom("\xEF\xBB\xBF" . '{"a":1}'));
    }

    public function testWithoutBomLeavesTextWithoutOneUntouched(): void
    {
        $this->assertSame('{"a":"' . "\xEF\xBB\xBF" . '"}', Json::withoutBom('{"a":"' . "\xEF\xBB\xBF" . '"}'));
        $this->assertSame('', Json::withoutBom(''));
    }

    // -------------------------------------------------------------------------
    // encodeValue
    // -------------------------------------------------------------------------

    public function testEncodeValueEncodesAnAssociativeArrayAsAnObject(): void
    {
        $result = Json::encodeValue(['a' => 1, 'b' => 'hello']);
        $this->assertSame('{"a":1,"b":"hello"}', $result);
    }

    public function testEncodeValueDoesNotEscapeSlashes(): void
    {
        $result = Json::encodeValue(['path' => '/foo/bar']);
        self::assertNotNull($result);
        $this->assertStringContainsString('/foo/bar', $result);
    }

    public function testEncodeValueDoesNotEscapeUnicode(): void
    {
        $result = Json::encodeValue(['name' => 'café']);
        self::assertNotNull($result);
        $this->assertStringContainsString('café', $result);
    }

    public function testEncodeValueEncodesAnEmptyArrayAsAnArray(): void
    {
        $result = Json::encodeValue([]);
        $this->assertSame('[]', $result);
    }

    public function testEncodeValueEncodesAStringMapAsAnObject(): void
    {
        $result = Json::encodeValue(['key' => 'value']);
        $this->assertSame('{"key":"value"}', $result);
    }

    public function testEncodeValueEncodesAListAsAnArray(): void
    {
        // An empty PHP array is a list, so a string map with no keys also encodes as `[]`.
        $this->assertSame('[1,"a"]', Json::encodeValue([1, 'a']));
    }

    // -------------------------------------------------------------------------
    // decodeArrayOrEmpty
    // -------------------------------------------------------------------------

    public function testDecodeArrayOrEmptyReturnsArray(): void
    {
        $result = Json::decodeArrayOrEmpty('[1,2,3]');
        $this->assertSame([1, 2, 3], $result);
    }

    public function testDecodeArrayOrEmptyReturnsEmptyOnInvalidJson(): void
    {
        $result = Json::decodeArrayOrEmpty('not json');
        $this->assertSame([], $result);
    }

    public function testDecodeArrayOrEmptyReturnsEmptyOnNull(): void
    {
        $result = Json::decodeArrayOrEmpty('null');
        $this->assertSame([], $result);
    }

    public function testDecodeArrayOrEmptyReturnsEmptyOnJsonObject(): void
    {
        // json_decode('{"a":1}', true) returns an array with string keys. Still an array, allowed
        $result = Json::decodeArrayOrEmpty('{"a":1}');
        $this->assertSame(['a' => 1], $result);
    }

    public function testDecodeArrayOrEmptyReturnsEmptyOnEmptyString(): void
    {
        $result = Json::decodeArrayOrEmpty('');
        $this->assertSame([], $result);
    }

    // -------------------------------------------------------------------------
    // decodeObjectOrEmpty
    // -------------------------------------------------------------------------

    public function testDecodeObjectOrEmptyReturnsAssocArray(): void
    {
        $result = Json::decodeObjectOrEmpty('{"key":"value"}');
        $this->assertSame(['key' => 'value'], $result);
    }

    public function testDecodeObjectOrEmptyReturnsEmptyOnInvalidJson(): void
    {
        $result = Json::decodeObjectOrEmpty('not json');
        $this->assertSame([], $result);
    }

    public function testDecodeObjectOrEmptyReturnsEmptyOnNull(): void
    {
        $result = Json::decodeObjectOrEmpty('null');
        $this->assertSame([], $result);
    }

    public function testDecodeObjectOrEmptyReturnsEmptyOnEmptyString(): void
    {
        $result = Json::decodeObjectOrEmpty('');
        $this->assertSame([], $result);
    }

    public function testDecodeObjectOrEmptyPreservesNestedStructure(): void
    {
        $result = Json::decodeObjectOrEmpty('{"a":{"b":1}}');
        $this->assertSame(['a' => ['b' => 1]], $result);
    }

    // -------------------------------------------------------------------------
    // Round-trip
    // -------------------------------------------------------------------------

    public function testEncodeDecodeRoundTrip(): void
    {
        $data = ['id' => 5, 'path' => '/media/film.mkv', 'tags' => ['hdr', 'hevc']];
        $encoded = Json::encodeValue($data);
        self::assertNotNull($encoded);
        $decoded = Json::decodeArrayOrEmpty($encoded);
        $this->assertSame($data, $decoded);
    }

    /**
     * The two flags every encoder here carries. Escaped slashes and \\uXXXX escapes are
     * still valid JSON, so nothing breaks visibly. The payloads simply become unreadable
     * in a log, a config file and the API, which is the whole reason the flags are set.
     */
    public function testObjectEncodingLeavesSlashesAndUnicodeAlone(): void
    {
        self::assertSame(
            '{"path":"/media/tv","title":"Amélie"}',
            Json::encodeValue(['path' => '/media/tv', 'title' => 'Amélie']),
        );
    }

    /**
     * `decodeObjectOrEmpty()` answers with an OBJECT or nothing. A JSON array decodes to a
     * perfectly good PHP array with integer keys, which is not what the callers'
     * `array<string, mixed>` says they are getting. And every key is checked, not just
     * the first.
     */
    public function testDecodingAnObjectRejectsIntegerKeysAndKeepsEveryStringOne(): void
    {
        self::assertSame(['a' => 1, 'b' => 2], Json::decodeObjectOrEmpty('{"a":1,"b":2}'));
        self::assertSame([], Json::decodeObjectOrEmpty('[1,2]'));
        self::assertSame([], Json::decodeObjectOrEmpty('{"0":1,"b":2}'), 'a numeric key is an int key in PHP');
    }

    /** @param array<string, mixed> $value */
    #[\PHPUnit\Framework\Attributes\DataProviderExternal(\Tests\Support\Json\UnencodableValues::class, 'values')]
    public function testEncodeValueReturnsNullOnFailure(array $value): void
    {
        self::assertNull(Json::encodeValue($value));
    }

    public function testEncodeValueSubstitutesUtf8OnlyWhenRequested(): void
    {
        self::assertSame("\"a\u{FFFD}b\"", Json::encodeValue("a\xFFb", JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        self::assertNull(Json::encodeValue(INF, JSON_INVALID_UTF8_SUBSTITUTE));
        $recursive = [];
        $recursive['self'] = &$recursive;
        self::assertNull(Json::encodeValue($recursive, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function testEncodeDisplayValueReplacesInvalidUtf8AndKeepsSlashesAndUnicode(): void
    {
        self::assertSame("[\"/tv/Amélie\",\"a\u{FFFD}b\"]", Json::encodeDisplayValue(['/tv/Amélie', "a\xFFb"]));
    }

    public function testEncodeDisplayValueReturnsNullForInfinityAndRecursion(): void
    {
        $recursive = [];
        $recursive['self'] = &$recursive;
        self::assertNull(Json::encodeDisplayValue(['value' => INF]));
        self::assertNull(Json::encodeDisplayValue($recursive));
    }

    public function testDecodeValuePreservesEveryValidRootAndClearsAnEarlierError(): void
    {
        $error = 'earlier failure';
        self::assertSame(['key' => [1, true]], Json::decodeValue('{"key":[1,true]}', $error));
        self::assertNull($error);
        foreach (['null' => null, 'false' => false, '42' => 42, '"text"' => 'text', '[]' => []] as $json => $expected) {
            self::assertSame($expected, Json::decodeValue((string) $json, $error));
            self::assertNull($error);
        }
    }

    public function testDecodeValueReportsMalformedInputWithoutThrowingEvenWithTheThrowFlag(): void
    {
        foreach (['{broken', "\xFF", ''] as $json) {
            self::assertNull(Json::decodeValue($json, $error, flags: JSON_THROW_ON_ERROR));
            self::assertNotNull($error);
            self::assertNotSame('', $error);
        }
        self::assertSame([], Json::decodeValue('[]', $error));
        self::assertNull($error);
    }

    public function testDecodeValueEnforcesTheDepthAndRejectsInvalidDepthArgumentsAsValues(): void
    {
        self::assertNull(Json::decodeValue('[[[1]]]', $error, depth: 3));
        self::assertSame(JsonErrorText::of('[[[1]]]', 3), $error);
        self::assertSame([[[1]]], Json::decodeValue('[[[1]]]', $error, depth: 4));
        self::assertNull($error);
        foreach ([0, -1, 2147483648] as $depth) {
            self::assertNull(Json::decodeValue('[]', $error, depth: $depth));
            self::assertNotNull($error);
        }
    }

    public function testDecodeValuePreservesObjectModeAndLargeIdentifiers(): void
    {
        $value = Json::decodeValue('{"id":10929894908679319855}', $error, false, flags: JSON_BIGINT_AS_STRING);
        self::assertNull($error);
        self::assertInstanceOf(\stdClass::class, $value);
        self::assertSame('10929894908679319855', $value->id);
    }

    // -------------------------------------------------------------------------
    // encodeStored and decodeStored
    // -------------------------------------------------------------------------

    public function testStoredJsonKeepsTheBytesOfEveryStringAndKey(): void
    {
        $value = ['path' => "/m/Film \xE9.mkv", 'list' => ["\xFF/é 日 \u{2028}", ["k\xFE" => "\"\\\n"]], 'n' => 1.5, 'none' => null, 'ok' => true];
        $encoded = Json::encodeStored($value);

        self::assertNotNull($encoded);
        self::assertStringContainsString("\"/m/Film \xE9.mkv\"", $encoded);
        self::assertSame($value, Json::decodeStored($encoded, $error));
        self::assertNull($error);
    }

    public function testStoredJsonOfValidTextIsTheUsualJson(): void
    {
        $value = ['path' => '/m/Amélie', 'o' => new \stdClass()];

        self::assertSame(Json::encodeValue($value), Json::encodeStored($value));
        self::assertSame(['a' => "\u{2028}"], Json::decodeStored('{"a":"\u2028"}', $error));
    }

    /** A group whose items SQL joined can hold an escape another writer wrote beside raw bytes. */
    public function testAnEscapePastLatin1SurvivesBesideRawBytes(): void
    {
        self::assertSame(["\u{65E5}", "\xE9"], Json::decodeStored("[\"\\u65e5\",\"\xE9\"]", $error));
    }

    public function testStoredJsonDecodesToObjectsWhenAsked(): void
    {
        $decoded = Json::decodeStored("{\"o\":{},\"p\":\"\xE9\"}", $error, false);

        self::assertInstanceOf(\stdClass::class, $decoded);
        self::assertSame("\xE9", $decoded->p);
        self::assertSame("{\"o\":{},\"p\":\"\xE9\"}", Json::encodeStored($decoded));
    }

    public function testStoredJsonRefusesWhatNoJsonHolds(): void
    {
        self::assertNull(Json::encodeStored(['value' => INF]));
        self::assertNull(Json::decodeStored('{broken', $error));
        self::assertNotNull($error);
        self::assertNull(Json::decodeStored("{broken\xE9", $error));
        self::assertNotNull($error);
        self::assertSame([], Json::decodeStoredArrayOrEmpty('{broken'));
        self::assertSame(["\xE9"], Json::decodeStoredArrayOrEmpty("[\"\xE9\"]"));
    }

    public function testSqliteReadsTheSameBytes(): void
    {
        $db = new \SQLite3(':memory:');
        $statement = $db->prepare('SELECT value FROM json_each(:json)');
        self::assertNotFalse($statement);
        $statement->bindValue(':json', (string) Json::encodeStored(["/m/Film \xE9.mkv"]), SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);

        self::assertSame(["/m/Film \xE9.mkv"], $result->fetchArray(SQLITE3_NUM));
    }
}
