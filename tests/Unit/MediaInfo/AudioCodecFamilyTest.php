<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\MediaInfo\AudioCodecFamily;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaInfo\AudioCodecRows;

/**
 * Real MediaInfo rows and conflicting fields pin family precedence.
 * @phpstan-import-type AudioCodecRow from AudioCodecRows
 */
final class AudioCodecFamilyTest extends TestCase
{
    /** @param AudioCodecRow $row */
    #[DataProviderExternal(AudioCodecRows::class, 'cases')]
    public function testRecordedFamily(array $row): void
    {
        self::assertSame($row['family'], AudioCodecFamily::resolve($row['format'], $row['format_commercial_if_any'], $row['codec_id'], $row['format_profile']));
    }

    public function testCommercialThenCodecIdThenFormat(): void
    {
        self::assertSame('eac3', AudioCodecFamily::resolve('AC-3', ' Dolby Digital Plus ', 'A_AC3'));
        self::assertSame('eac3', AudioCodecFamily::resolve('AC-3', null, ' a_eac3 '));
        self::assertSame('ac3', AudioCodecFamily::resolve('AC-3', 'Dolby Digital', 'A_EAC3'));
        self::assertSame('ac3', AudioCodecFamily::resolve('AC-3', 'Unknown', 'Unknown'));
        self::assertSame('eac3', AudioCodecFamily::resolve('AC-3', 'Dolby Digital Plus with Dolby Atmos', 'A_AC3'));
        self::assertSame('ac3', AudioCodecFamily::resolve('AC-3', 'AC-3 Dolby Surround EX'));
        self::assertSame('libmp3lame', AudioCodecFamily::resolve('MPEG Audio', codecId: '3', profile: 'Layer 3'));
        self::assertNull(AudioCodecFamily::resolve('MPEG Audio', codecId: '3'));
        self::assertNull(AudioCodecFamily::resolve('Future Audio'));
        self::assertNull(AudioCodecFamily::resolve(null));
    }
}
