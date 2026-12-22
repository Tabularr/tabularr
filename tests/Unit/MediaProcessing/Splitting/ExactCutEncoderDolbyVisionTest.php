<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\ExactCutEncoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Dolby Vision files at the edge of what Exact Cuts re-encodes: a profile 8 record with an
 * enhancement layer, one on a codec other than H.265, and one on a stream that names no level.
 */
#[CoversClass(ExactCutEncoder::class)]
final class ExactCutEncoderDolbyVisionTest extends TestCase
{
    public function testAProfileEightRecordWithAnEnhancementLayerKeepsTheKeyframeCut(): void
    {
        self::assertNull(ExactCutEncoder::refusal(self::stream(), self::record()));
        self::assertStringContainsString('enhancement layer', (string) ExactCutEncoder::refusal(self::stream(), self::record(enhancementLayer: 1)));
    }

    public function testAProfileEightRecordOnH264KeepsTheKeyframeCut(): void
    {
        $stream = ['codec_name' => 'h264', 'profile' => 'High'] + self::stream();

        self::assertNull(ExactCutEncoder::refusal($stream));
        self::assertStringContainsString('Dolby Vision profile 8', (string) ExactCutEncoder::refusal($stream, self::record()));
    }

    /** x265 writes Dolby Vision only with a buffer and a rate, so a stream with no level gets those of level 5.1. */
    public function testAStreamWithNoLevelIsGivenTheBufferOfLevelFiveOne(): void
    {
        $arguments = implode(' ', ExactCutEncoder::arguments(self::stream(), self::record(), 30));

        self::assertStringContainsString('vbv-maxrate=40000:vbv-bufsize=40000', $arguments);
        self::assertStringContainsString('-dolbyvision 1', $arguments);
    }

    /** @return array<string, mixed> */
    private static function stream(): array
    {
        return ['codec_name' => 'hevc', 'profile' => 'Main 10', 'pix_fmt' => 'yuv420p10le', 'field_order' => 'progressive'];
    }

    /** @return array<string, array<string, mixed>> */
    private static function record(int $enhancementLayer = 0): array
    {
        return [ExactCutEncoder::DOLBY_VISION => ['dv_profile' => 8, 'el_present_flag' => $enhancementLayer]];
    }
}
