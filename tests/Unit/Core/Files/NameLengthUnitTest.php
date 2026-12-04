<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\NameLengthUnit;
use PHPUnit\Framework\TestCase;

/**
 * {@see NameLengthUnit} counts a name as the folder's file system does: UTF-16 units, as NTFS
 * counts on a local Windows drive, or UTF-8 bytes, as ext4 counts behind a Samba share.
 */
final class NameLengthUnitTest extends TestCase
{
    public function testAnAlphabetOfTwoOrThreeBytesIsOneUnitALetter(): void
    {
        self::assertSame(10, NameLengthUnit::Utf16Units->length('Война.mkv' . 'x'));
        self::assertSame(15, NameLengthUnit::Bytes->length('Война.mkv' . 'x'));
        self::assertSame(3, NameLengthUnit::Utf16Units->length('語語語'));
        self::assertSame(9, NameLengthUnit::Bytes->length('語語語'));
    }

    /** A character past the basic plane is two UTF-16 units and four bytes. */
    public function testACharacterPastTheBasicPlaneIsTwoUnits(): void
    {
        self::assertSame(2, NameLengthUnit::Utf16Units->length('😀'));
        self::assertSame(4, NameLengthUnit::Bytes->length('😀'));
    }

    public function testANameThatIsNotUtf8IsCountedInBytesInEitherUnit(): void
    {
        self::assertSame(3, NameLengthUnit::Utf16Units->length("a\xffb"));
        self::assertSame(3, NameLengthUnit::Bytes->length("a\xffb"));
    }

    public function testALengthIsNamedWithTheNounOfItsUnit(): void
    {
        self::assertSame('256 characters', NameLengthUnit::Utf16Units->measure(256));
        self::assertSame('256 bytes', NameLengthUnit::Bytes->measure(256));
        self::assertSame('1 byte', NameLengthUnit::Bytes->measure(1));
    }
}
