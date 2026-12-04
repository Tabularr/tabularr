<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\AudioCodecMatcher;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Codec family choices cover variants while typed format names stay exact. */
final class AudioCodecMatcherTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, ?string, string, bool}> */
    public static function cases(): iterable
    {
        yield 'DTS core family' => ['DTS', null, null, 'dca', true];
        yield 'DTS MA family' => ['DTS XLL', 'DTS-HD Master Audio', null, 'DTS', true];
        yield 'DTS X family' => ['DTS XLL X', 'DTS-HD MA + DTS:X', null, 'dca', true];
        yield 'DTS MA exact long' => ['DTS XLL', 'DTS-HD Master Audio', null, 'dts-hd master audio', true];
        yield 'DTS MA exact short' => ['DTS XLL', 'DTS-HD Master Audio', null, 'DTS-HD MA', true];
        yield 'DTS core is not MA' => ['DTS', null, null, 'DTS-HD MA', false];
        yield 'DTS X is not MA' => ['DTS XLL X', 'DTS-HD MA + DTS:X', null, 'DTS-HD MA', false];
        yield 'TrueHD' => ['MLP FBA', 'Dolby TrueHD', null, 'truehd', true];
        yield 'TrueHD Atmos family' => ['MLP FBA', 'Dolby TrueHD with Dolby Atmos', null, 'TrueHD', true];
        yield 'TrueHD Atmos exact' => ['MLP FBA', 'Dolby TrueHD with Dolby Atmos', null, 'TrueHD Atmos', true];
        yield 'TrueHD is not Atmos' => ['MLP FBA', 'Dolby TrueHD', null, 'TrueHD Atmos', false];
        yield 'EAC3' => ['E-AC-3', 'Dolby Digital Plus', null, 'eac3', true];
        yield 'EAC3 JOC family' => ['E-AC-3 JOC', 'Dolby Digital Plus with Dolby Atmos', null, 'E-AC-3', true];
        yield 'DD+ Atmos exact' => ['E-AC-3 JOC', 'Dolby Digital Plus with Dolby Atmos', null, 'DD+ Atmos', true];
        yield 'Blu-ray DD+ with an AC-3 core' => ['AC-3', 'Dolby Digital Plus', 'Blu-ray Disc', 'eac3', true];
        yield 'Blu-ray DD+ is not AC-3' => ['AC-3', 'Dolby Digital Plus', 'Blu-ray Disc', 'ac3', false];
        yield 'Blu-ray DD+ exact' => ['AC-3', 'Dolby Digital Plus', 'Blu-ray Disc', 'DD+', true];
        yield 'AC3' => ['AC-3', 'Dolby Digital', null, 'ac3', true];
        yield 'AC3 is not EAC3' => ['AC-3', 'Dolby Digital', null, 'eac3', false];
        yield 'MP3 profile' => ['MPEG Audio', null, 'Layer 3', 'libmp3lame', true];
        yield 'MP3 display name' => ['MPEG Audio', null, 'Layer 3', 'MP3', true];
        yield 'AAC' => ['AAC', null, null, 'aac', true];
        yield 'unknown exact' => ['Future Audio', null, null, 'future audio', true];
        yield 'unknown family' => ['Future Audio', null, null, 'dca', false];
    }

    #[DataProvider('cases')]
    public function testFamilyAndExactNames(string $format, ?string $commercial, ?string $profile, string $choice, bool $expected): void
    {
        $track = new TrackSnapshot(null, StreamKind::Audio, 1, 0, 'en', 'eng', '', $format, 2, '', '', [], formatCommercial: $commercial, formatProfile: $profile);
        self::assertSame($expected, AudioCodecMatcher::matches($track, [$choice]));
        self::assertFalse(AudioCodecMatcher::matches($track, []));
    }
}
