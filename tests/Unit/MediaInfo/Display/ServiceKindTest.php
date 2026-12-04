<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Display;

use App\MediaInfo\Display\ServiceKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServiceKindTest extends TestCase
{
    public function testContainsMatchesExactSpaceSeparatedAbbreviations(): void
    {
        self::assertTrue(ServiceKind::contains('CM HI C O', 'HI'));
        self::assertTrue(ServiceKind::contains('CM HI C O', 'C'));
        self::assertFalse(ServiceKind::contains('CM HI C O', 'VI'));
        self::assertFalse(ServiceKind::contains('CM', 'C'));
    }

    public function testContainsHandlesBlankValuesAndRepeatedWhitespace(): void
    {
        self::assertTrue(ServiceKind::contains("HI\tVI  C", 'VI'));
        self::assertFalse(ServiceKind::contains(null, 'HI'));
        self::assertFalse(ServiceKind::contains('   ', 'HI'));
    }

    public function testContainsReadsTheSlashSeparatedValueOfMediaInfo2605(): void
    {
        self::assertTrue(ServiceKind::contains('CM / O', 'O'));
        self::assertFalse(ServiceKind::contains('CM / O', 'C'));
    }

    /** @return iterable<string, array{?string, string, bool}> */
    public static function trackFlagReports(): iterable
    {
        yield 'Matroska from 26.05' => ['26.05', 'mkv', true];
        yield 'Matroska from a later release' => ['26.10', 'mkv', true];
        yield 'Matroska from a later year' => ['27.01', 'mkv', true];
        yield 'Matroska from 26.01' => ['26.01', 'mkv', false];
        yield 'Matroska from 25.04' => ['25.04', 'mkv', false];
        yield 'MP4 from 23.11' => ['23.11', 'mp4', true];
        yield 'M4V from 23.11' => ['23.11', 'M4V', true];
        yield 'ffprobe on Matroska' => ['ffprobe N-123391-g5074d9f06e-20260311', 'mkv', false];
        yield 'ffprobe on MP4' => ['ffprobe 7.1', 'mp4', false];
        yield 'no version' => [null, 'mp4', false];
        yield 'a blank version' => ['  ', 'mkv', false];
    }

    #[DataProvider('trackFlagReports')]
    public function testReportsTrackFlagsByVersionAndContainer(?string $version, string $container, bool $expected): void
    {
        self::assertSame($expected, ServiceKind::reportsTrackFlags($version, $container));
    }
}
