<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\RenameEdit;
use App\Library\Rename\RenameEditList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The edit list's bounds and its JSON shape, with the refusals `rename-edits.js` shares.
 */
final class RenameEditListTest extends TestCase
{
    /**
     * Each refusal with its edits as the JSON the dialog posts.
     *
     * The fixture decodes to objects so that `{"0": edit}` stays an object rather than a list.
     *
     * @return array<string, array{string, string}>
     */
    public static function invalidVectors(): array
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/rename-edit-vectors.json');
        self::assertIsString($json);
        $decoded = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $decoded);
        self::assertIsArray($decoded->invalid);
        self::assertGreaterThanOrEqual(10, count($decoded->invalid));
        $out = [];
        foreach ($decoded->invalid as $case) {
            self::assertInstanceOf(\stdClass::class, $case);
            self::assertIsString($case->label);
            self::assertInstanceOf(\stdClass::class, $case->edits);
            self::assertIsString($case->error);
            $out[$case->label] = [json_encode($case->edits, JSON_THROW_ON_ERROR), $case->error];
        }

        return $out;
    }

    #[DataProvider('invalidVectors')]
    public function testSharedRefusal(string $editsJson, string $error): void
    {
        $result = RenameEditList::fromJson($editsJson);

        self::assertTrue($result->isFailure());
        self::assertSame($error, $result->getMessage());
    }

    /** A backslash separates folders on Windows, and on Linux and macOS it is part of a name. The browser reads the same case. */
    public function testABackslashIsRefusedOnWindowsAlone(): void
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/rename-edit-vectors.json'), false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $decoded);
        self::assertIsArray($decoded->invalid_on_windows);
        self::assertNotSame([], $decoded->invalid_on_windows);
        foreach ($decoded->invalid_on_windows as $case) {
            self::assertInstanceOf(\stdClass::class, $case);
            $result = RenameEditList::fromJson(json_encode($case->edits, JSON_THROW_ON_ERROR));

            self::assertSame(DIRECTORY_SEPARATOR !== '\\', $result->isSuccess());
            self::assertSame(DIRECTORY_SEPARATOR === '\\' ? $case->error : '', $result->isFailure() ? $result->getMessage() : '');
        }
    }

    public function testTheLargestExactIntegerIsAPosition(): void
    {
        $edit = ['anchor' => 'start', 'offset' => RenameEdit::MAX_COUNT, 'remove' => RenameEdit::MAX_COUNT, 'insert' => ''];

        self::assertTrue(RenameEditList::fromArray(['items' => [$edit]])->isSuccess());
    }

    public function testTheEditCountIsBounded(): void
    {
        $edit = ['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => 'x'];

        self::assertTrue(RenameEditList::fromArray(['items' => array_fill(0, RenameEditList::MAX_EDITS, $edit)])->isSuccess());
        $over = RenameEditList::fromArray(['items' => array_fill(0, RenameEditList::MAX_EDITS + 1, $edit)]);
        self::assertTrue($over->isFailure());
        self::assertSame('A rename holds at most 200 edits.', $over->getMessage());
    }

    public function testAnEmptyFieldIsNoEdits(): void
    {
        $result = RenameEditList::fromJson('  ');

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isEmpty());
        self::assertFalse($result->getValue()->includeExtension);
    }

    public function testUnreadableJsonIsRefused(): void
    {
        foreach (['{', '"text"', '12'] as $json) {
            $result = RenameEditList::fromJson($json);
            self::assertTrue($result->isFailure(), $json);
            self::assertSame('The edits could not be read.', $result->getMessage());
        }
    }

    public function testTheListRoundTripsThroughItsArrayShape(): void
    {
        $shape = [
            'items' => [
                ['anchor' => 'start', 'offset' => 0, 'remove' => 15, 'insert' => ''],
                ['anchor' => 'end', 'offset' => 2, 'remove' => 0, 'insert' => "\u{1F600}"],
                ['anchor' => 'end', 'offset' => 0, 'remove' => 4, 'insert' => '', 'case' => 'title'],
            ],
            'include_extension' => true,
        ];

        $result = RenameEditList::fromJson((string) json_encode($shape));

        self::assertTrue($result->isSuccess());
        self::assertCount(3, $result->getValue()->edits);
        self::assertNull($result->getValue()->edits[0]->case);
        self::assertSame('title', $result->getValue()->edits[2]->case);
        self::assertSame($shape, $result->getValue()->toArray());
    }
}
