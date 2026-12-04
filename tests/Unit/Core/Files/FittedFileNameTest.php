<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FittedFileName;
use App\Core\Files\NameLengthUnit;
use App\Core\Utils\MountMapResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A working file's name fits one filesystem name whatever the length of its source's name, in
 * bytes, which every file system holds. A name a person keeps is measured in the unit the folder
 * it is written to counts: UTF-16 units on a local Windows drive, as NTFS counts, and UTF-8 bytes
 * on a network share and on every other host.
 */
final class FittedFileNameTest extends TestCase
{
    private const string EPISODE = 'Ground Control to Psychoelectric Girl (2011) - S01E11 - 011 - [Bluray-1080p][10bit][x265][FLAC 2.0][JA] - This Summer is '
        . 'about Basketball and Espers and Futons and Astronomical Observations and Festivals and Baseball and Meme and -GROUPONE';

    public function testAShortNameIsThePrefixTheStemAndTheSuffix(): void
    {
        self::assertSame('.Movie (2020)_track2_[en].ass', FittedFileName::fit('.', 'Movie (2020)', '_track2_[en].ass'));
    }

    /** The 243-character episode name made a 256-character subtitle name, which mkvextract could not create. */
    public function testALongNameIsCutToFitWithItsPrefixAndSuffixKept(): void
    {
        $name = FittedFileName::fit('.', self::EPISODE, '_track2_[en].ass');

        self::assertSame(FittedFileName::MAX_LENGTH, strlen($name));
        self::assertStringStartsWith('.Ground Control to Psychoelectric Girl (2011) - S01E11', $name);
        self::assertMatchesRegularExpression('/~[0-9a-f]{8}_track2_\[en\]\.ass$/', $name);
    }

    public function testTwoLongNamesSharingTheirStartNameTwoFiles(): void
    {
        $other = str_replace('-GROUPONE', '-OTHER', self::EPISODE);

        self::assertNotSame(
            FittedFileName::fit('.', self::EPISODE, '_track2_[en].ass'),
            FittedFileName::fit('.', $other, '_track2_[en].ass'),
        );
    }

    public function testACutNeverSplitsACharacter(): void
    {
        $name = FittedFileName::fit('.', str_repeat('語', 120), '_audio_track1_[ja].flac');

        self::assertLessThanOrEqual(FittedFileName::MAX_LENGTH, strlen($name));
        self::assertTrue(mb_check_encoding($name, 'UTF-8'));
    }

    public function testANameThatFitsIsNotRefused(): void
    {
        self::assertSame('', FittedFileName::refusal('subtitle', '/library/Show/' . str_repeat('a', 248) . '.en.srt', NameLengthUnit::Bytes));
    }

    /** The 254-character Interseasons Gardeners episode gives a 257-byte `.en.ass` sidecar. */
    public function testANamePast255BytesIsRefusedNamingTheFile(): void
    {
        $path = '//nas/media/Show/Season 01/' . str_repeat('a', 250) . '.en.ass';

        self::assertSame(
            'The subtitle would be written as ' . $path . ', whose name is 257 bytes, past the 255 a file name can hold. '
            . 'Shorten the video\'s name, then run the task again.',
            FittedFileName::refusal('subtitle', $path, NameLengthUnit::Bytes),
        );
    }

    /** Bytes rather than characters where the folder counts bytes, because ext4 holds 255 bytes, which 85 such characters fill. */
    public function testANameIsMeasuredInBytesWhereTheFolderCountsBytes(): void
    {
        self::assertStringContainsString('whose name is 262 bytes', FittedFileName::refusal('subtitle', '/tv/Show/' . str_repeat('語', 85) . '.en.ass', NameLengthUnit::Bytes));
    }

    /**
     * NTFS counts a name in UTF-16 units, so a name of 248 letters of two or three bytes fits on a
     * local Windows drive, where the count in bytes refused it at 124 or 85 letters.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesWithinNtfsUnits(): iterable
    {
        yield 'Cyrillic, two bytes a letter' => [str_repeat('Ж', 248) . '.en.ass'];
        yield 'Japanese, three bytes a letter' => [str_repeat('語', 248) . '.en.ass'];
    }

    #[DataProvider('namesWithinNtfsUnits')]
    public function testOnALocalWindowsDriveANameIsMeasuredInUtf16Units(string $name): void
    {
        self::assertSame(255, FittedFileName::length($name, NameLengthUnit::Utf16Units));
        self::assertTrue(FittedFileName::fits($name, NameLengthUnit::Utf16Units));
        self::assertSame('', FittedFileName::refusal('subtitle', 'C:\\Show\\' . $name, NameLengthUnit::Utf16Units));
        self::assertFalse(FittedFileName::fits($name, NameLengthUnit::Bytes));
        self::assertStringContainsString(
            'whose name is 256 characters, past the 255',
            FittedFileName::refusal('subtitle', 'C:\\Show\\x' . $name, NameLengthUnit::Utf16Units),
        );
    }

    /** A character past the basic plane is two UTF-16 units, and a cut counted in units never splits one. */
    public function testACutInUnitsKeepsWholeCharacters(): void
    {
        foreach (['語', '😀', 'Ж'] as $letter) {
            $cut = FittedFileName::cut(str_repeat($letter, 300), 255, NameLengthUnit::Utf16Units);

            self::assertTrue(mb_check_encoding($cut, 'UTF-8'), $letter);
            self::assertLessThanOrEqual(255, MountMapResolver::utf16Length($cut), $letter);
            self::assertGreaterThanOrEqual(254, MountMapResolver::utf16Length($cut), $letter . ': the cut keeps every whole character that fits');
        }
    }

    /**
     * A working name is cut in bytes on every host, because it may be written to a network share
     * whose server holds 255 bytes, and bytes are never fewer than the units NTFS counts.
     */
    public function testAWorkingNameIsCutInBytesOnEveryHost(): void
    {
        foreach (['語', '😀', 'Ж'] as $letter) {
            $name = FittedFileName::fit('.', str_repeat($letter, 300), '_audio_track1_[ja].flac');

            self::assertTrue(mb_check_encoding($name, 'UTF-8'), $letter);
            self::assertLessThanOrEqual(255, strlen($name), $letter);
            self::assertStringEndsWith('_audio_track1_[ja].flac', $name);
        }
    }

    /** A name that is not UTF-8 is counted in bytes in every unit, because only a Linux file system holds one. */
    public function testANameThatIsNotUtf8IsMeasuredInBytesEverywhere(): void
    {
        $name = str_repeat("\xff", 10);

        self::assertSame(10, FittedFileName::length($name, NameLengthUnit::Utf16Units));
        self::assertSame(10, FittedFileName::length($name, NameLengthUnit::Bytes));
    }
}
