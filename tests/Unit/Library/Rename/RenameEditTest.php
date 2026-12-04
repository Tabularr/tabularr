<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\RenameEdit;
use PHPUnit\Framework\TestCase;

/**
 * One edit's validation, which counts the insert bound in code points.
 */
final class RenameEditTest extends TestCase
{
    public function testAValidEditKeepsEveryField(): void
    {
        $result = RenameEdit::fromArray(['anchor' => 'end', 'offset' => 3, 'remove' => 2, 'insert' => 'x'], 1);

        self::assertTrue($result->isSuccess());
        self::assertSame(['anchor' => 'end', 'offset' => 3, 'remove' => 2, 'insert' => 'x'], $result->getValue()->toArray());
    }

    public function testAMissingInsertIsADelete(): void
    {
        $result = RenameEdit::fromArray(['anchor' => 'start', 'offset' => 0, 'remove' => 1], 1);

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue()->insert);
    }

    public function testTheInsertBoundCountsCodePoints(): void
    {
        $edit = ['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => str_repeat("\u{1F600}", RenameEdit::MAX_INSERT_LENGTH)];
        self::assertTrue(RenameEdit::fromArray($edit, 1)->isSuccess());

        $edit['insert'] .= "\u{1F600}";
        $result = RenameEdit::fromArray($edit, 4);
        self::assertTrue($result->isFailure());
        self::assertSame('Edit 4 inserts more than 255 characters.', $result->getMessage());
    }

    public function testAnInsertThatIsNotUtf8IsRefused(): void
    {
        $result = RenameEdit::fromArray(['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => "\xff"], 2);

        self::assertTrue($result->isFailure());
        self::assertSame('Edit 2 must insert text.', $result->getMessage());
    }

    public function testAFloatPositionIsRefused(): void
    {
        $result = RenameEdit::fromArray(['anchor' => 'start', 'offset' => 1.0, 'remove' => 0, 'insert' => ''], 1);

        self::assertTrue($result->isFailure());
        self::assertSame('Edit 1 must have a position and a length of 0 or more.', $result->getMessage());
    }
}
