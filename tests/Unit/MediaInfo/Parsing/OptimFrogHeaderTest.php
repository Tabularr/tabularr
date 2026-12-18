<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Parsing\OptimFrogHeader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The header of an OptimFROG file, read from the first 32 bytes of real files that the official
 * 5.100 encoders `ofr` and `off` wrote on lab guest 1499 on 2026-12-18, from 7.5-second WAV files.
 */
final class OptimFrogHeaderTest extends TestCase
{
    /** @return iterable<string, array{string, int, int, int, int, bool}> */
    public static function realHeaders(): iterable
    {
        yield '16-bit stereo, 44.1 kHz' => ['4f465220110000 00fc170a0000000301 44ac0000 82250a6400', 2, 44_100, 330_750, 16, false];
        yield '8-bit unsigned mono, 22.05 kHz' => ['4f465220110000 00ff8502000000000022560000 82250a6400', 1, 22_050, 165_375, 8, false];
        yield '24-bit stereo, 96 kHz' => ['4f465220110000 0000f9150000000501 00770100 82250a6400', 2, 96_000, 720_000, 24, false];
        yield '32-bit stereo, 48 kHz' => ['4f465220110000 0080fc0a0000000701 80bb0000 82250a6400', 2, 48_000, 360_000, 32, false];
        yield '16-bit mono, 8 kHz' => ['4f465220110000 0060ea00000000030040 1f0000 82250a6400', 1, 8_000, 60_000, 16, false];
        yield '32-bit float stereo, 48 kHz' => ['4f465258110000 0080fc0a0000000801 80bb0000 82250a1400', 2, 48_000, 360_000, 32, true];
        yield '32-bit float mono, 48 kHz' => ['4f465258110000 00407e05000000080080 bb0000 82250a1400', 1, 48_000, 360_000, 32, true];
    }

    #[DataProvider('realHeaders')]
    public function testTheHeaderOfARealFileGivesItsSound(string $hex, int $channels, int $rate, int $samples, int $bits, bool $float): void
    {
        $header = OptimFrogHeader::parse((string) hex2bin(str_replace(' ', '', $hex)) . "HEAD\x5c\0\0");

        self::assertNotNull($header);
        self::assertSame($channels, $header->channels);
        self::assertSame($rate, $header->samplingRate);
        self::assertSame($samples, $header->samplingCount);
        self::assertSame($bits, $header->bitDepth);
        self::assertSame($float, $header->float);
        self::assertSame('5.100', $header->encoderVersion);
        self::assertEqualsWithDelta(7.5, $header->duration(), 0.000_001);
        self::assertSame(0, $header->id3v2Size);
    }

    public function testAnId3v2TagBeforeTheHeaderIsPassedOver(): void
    {
        $tag = 'ID3' . "\x04\x00\x00" . "\x00\x00\x01\x00" . str_repeat("\0", 128);
        $header = OptimFrogHeader::parse($tag . (string) hex2bin('4f46522011000000fc170a000000030144ac000082250a6400'));

        self::assertNotNull($header);
        self::assertSame(138, $header->id3v2Size);
        self::assertSame(330_750, $header->samplingCount);
    }

    public function testTheTwelveByteHeaderOfOlderEncodersHasNoVersion(): void
    {
        $header = OptimFrogHeader::parse((string) hex2bin('4f4652200c000000fc170a000000030144ac0000'));

        self::assertNotNull($header);
        self::assertNull($header->encoderVersion);
        self::assertSame(44_100, $header->samplingRate);
    }

    public function testTheSampleCountsHighBytesCountForAFileOfManyHours(): void
    {
        // 2^32 + 2 samples of two channels.
        $header = OptimFrogHeader::parse((string) hex2bin('4f4652200f000000020000000100030144ac00008225'));

        self::assertNotNull($header);
        self::assertSame(2_147_483_649, $header->samplingCount);
    }

    public function testBytesThatAreNotAnOptimFrogHeaderGiveNone(): void
    {
        self::assertNull(OptimFrogHeader::parse('fLaC' . str_repeat("\0", 40)));
        self::assertNull(OptimFrogHeader::parse('OFR ' . "\x11\0\0\0" . 'short'));
        self::assertNull(OptimFrogHeader::parse((string) hex2bin('4f46522011000000fc170a0000000301000000008225')));
        self::assertNull(OptimFrogHeader::parse(''));
    }
}
