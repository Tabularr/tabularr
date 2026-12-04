<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Http\RequestJson;
use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * JSON inside a field or a parameter of a request is decoded under the limits of a request body.
 *
 * Mirrors: src/Core/Http/RequestJson.php
 */
final class RequestJsonTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** An object of `$members` members, each a short key and the number 1. */
    private static function objectOf(int $members): string
    {
        $pairs = [];
        for ($index = 0; $index < $members; $index++) {
            $pairs[] = '"k' . $index . '":1';
        }

        return '{' . implode(',', $pairs) . '}';
    }

    public function testAValueWithinTheLimitsDecodesAsJsonDecodesIt(): void
    {
        $value = '{"a":[1,2,{"b":"c"}],"d":null}';

        self::assertSame(Json::decodeValue($value, $expected), RequestJson::decodeValue($value, $error));
        self::assertNull($error);
        self::assertSame(['a' => [1, 2, ['b' => 'c']], 'd' => null], RequestJson::decodeObjectOrEmpty($value));
        self::assertSame([1, 2], RequestJson::decodeArrayOrEmpty('[1,2]'));
    }

    public function testAnObjectAtTheMemberLimitDecodes(): void
    {
        $decoded = RequestJson::decodeValue(self::objectOf(SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS), $error);

        self::assertNull($error);
        self::assertIsArray($decoded);
        self::assertCount(SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS, $decoded);
    }

    public function testAnObjectPastTheMemberLimitIsNotDecodedInAnyShape(): void
    {
        $value = '[' . self::objectOf(SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS + 1) . ']';

        self::assertNull(RequestJson::decodeValue($value, $error));
        self::assertSame('An object in the value has more than 20,000 members, the most Tabularr reads in one object, so it was not read.', $error);
        self::assertNull(RequestJson::decodeStored($value, $storedError));
        self::assertSame($error, $storedError);
        self::assertSame([], RequestJson::decodeArrayOrEmpty($value));
        self::assertSame([], RequestJson::decodeObjectOrEmpty(self::objectOf(SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS + 1)));
    }

    /** A list has no keys, so a long list of ids is read whatever its length. */
    public function testALongListIsNotHeldToTheMemberLimit(): void
    {
        $ids = range(1, 3 * SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS);

        self::assertSame($ids, RequestJson::decodeArrayOrEmpty('[' . implode(',', $ids) . ']'));
    }

    public function testJsonThatDoesNotParseKeepsItsOwnError(): void
    {
        self::assertNull(RequestJson::decodeValue('{"a":', $error));
        self::assertSame(JsonErrorText::of('{"a":'), $error);
    }

    /** A value whose decoded form would not fit in the memory left is refused before decoding, so the process does not end. */
    public function testAValueThatNeedsMoreMemoryThanIsLeftIsNotDecoded(): void
    {
        $script = $this->createTemporaryDirectory('request-json') . '/heavy.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];
            $value = str_repeat('[[[[]]]],', 400_000) . '[]';
            $decoded = App\Core\Http\RequestJson::decodeValue('[' . $value . ']', $error);
            echo json_encode(['decoded' => $decoded !== null, 'error' => $error]);
            PHP);
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=64M', $script, dirname(__DIR__, 4) . '/vendor/autoload.php']);
        $process->mustRun();

        self::assertSame(
            ['decoded' => false, 'error' => 'The value needs more memory to read than Tabularr has left, so it was not read.'],
            json_decode($process->getOutput(), true),
        );
    }

    /**
     * JSON writes a NUL byte as `\u0000`, which no typed read of the field sees, so the decode
     * leaves such a text out, whatever reads the JSON: a tag set, a preset, a settings file, or a
     * list of file names.
     */
    public function testATextWithAnEscapedNulByteIsLeftOutOfTheDecodedValue(): void
    {
        InputNulByteRefusals::take();

        self::assertSame(['names' => ['a.mkv', 'c.mkv'], 'to' => '/m'], RequestJson::decodeValue('{"names":["a.mkv","b\u0000.mkv","c.mkv"],"to":"/m","from":"/m\u0000"}', $error));
        self::assertNull($error);
        self::assertSame(['to' => '/m'], RequestJson::decodeObjectOrEmpty('{"to":"/m","from":"/m\u0000"}'));
        self::assertSame(['/m'], RequestJson::decodeArrayOrEmpty('["/m","/n\u0000"]'));
        self::assertSame(['a' => '/m'], RequestJson::decodeStored((string) Json::encodeStored(['a' => '/m', 'b' => "/n\0"]), $storedError));
        self::assertEquals((object) ['to' => '/m'], RequestJson::decodeValue('{"to":"/m","from":"/m\u0000"}', $objectError, false));

        $taken = InputNulByteRefusals::take();
        self::assertCount(6, $taken);
        self::assertSame(['a' => "x\0"], RequestJson::decodeValue('{"a":"x\u0000"}', $keptError, keepNulBytes: true), 'A caller that refuses the byte itself gets the text as it came.');
        self::assertSame([], InputNulByteRefusals::take());
        self::assertStringStartsWith('A value in JSON a request carried at `names[1]`, b\0.mkv, holds a NUL byte', $taken[0]->getMessage());
    }
}
