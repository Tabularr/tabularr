<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Splitting\ExactCutEncoder;
use PHPUnit\Framework\TestCase;

/** The encoder an exact cut re-encodes with, set as the copied stream is set, and the files it does not cut. */
final class ExactCutEncoderTest extends TestCase
{
    public function testH264IsReencodedWithItsProfileLevelPixelFormatAndColorsAndOneKeyframe(): void
    {
        $arguments = ExactCutEncoder::arguments([
            'codec_name' => 'h264', 'profile' => 'High', 'level' => 31, 'pix_fmt' => 'yuv420p',
            'color_space' => 'bt709', 'color_transfer' => 'unknown', 'color_primaries' => 'bt709', 'color_range' => 'tv',
        ], [], 55);

        self::assertSame([
            '-c:v', 'libx264', '-preset', 'medium', '-crf', '16', '-pix_fmt', 'yuv420p',
            '-color_primaries', 'bt709', '-colorspace', 'bt709', '-color_range', 'tv',
            '-profile:v', 'high', '-level:v', '3.1', '-x264-params', 'keyint=56:min-keyint=56:scenecut=0:open-gop=0',
        ], $arguments);
    }

    public function testHevcTenBitHdr10IsReencodedWithItsMasteringDisplayLightLevelsAndParameterSetsInEachKeyframe(): void
    {
        $arguments = ExactCutEncoder::arguments(
            ['codec_name' => 'hevc', 'profile' => 'Main 10', 'level' => 93, 'pix_fmt' => 'yuv420p10le', 'color_space' => 'bt2020nc', 'color_transfer' => 'smpte2084', 'color_primaries' => 'bt2020'],
            [
                'Mastering display metadata' => [
                    'red_x' => '34000/50000', 'red_y' => '16000/50000', 'green_x' => '13250/50000', 'green_y' => '34500/50000',
                    'blue_x' => '7500/50000', 'blue_y' => '3000/50000', 'white_point_x' => '15635/50000', 'white_point_y' => '16450/50000',
                    'min_luminance' => '1/10000', 'max_luminance' => '10000000/10000',
                ],
                'Content light level metadata' => ['max_content' => 1000, 'max_average' => 400],
            ],
            55,
        );

        self::assertSame(['-c:v', 'libx265', '-preset', 'medium', '-crf', '18', '-pix_fmt', 'yuv420p10le'], array_slice($arguments, 0, 8));
        self::assertContains('-profile:v', $arguments);
        self::assertSame('main10', $arguments[array_search('-profile:v', $arguments, true) + 1]);
        self::assertSame('smpte2084', $arguments[array_search('-color_trc', $arguments, true) + 1]);
        self::assertSame(
            'keyint=56:min-keyint=56:scenecut=0:open-gop=0:repeat-headers=1:log-level=error:level-idc=3.1:master-display=G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1):hdr10=1:max-cll=1000,400',
            $arguments[array_search('-x265-params', $arguments, true) + 1],
        );
    }

    public function testAFileOfAnotherCodecInterlacedOrOfAnotherProfileKeepsTheCutACopyMakesAndSaysWhy(): void
    {
        self::assertNull(ExactCutEncoder::refusal(['codec_name' => 'hevc', 'profile' => 'Main', 'field_order' => 'progressive']));
        self::assertNull(ExactCutEncoder::refusal(['codec_name' => 'h264', 'profile' => 'High 10']));
        self::assertSame(
            'because ' . NameMark::of('Exact Cuts') . ' re-encodes only H.264 and H.265 video, and the video of this file is VP9',
            ExactCutEncoder::refusal(['codec_name' => 'vp9', 'profile' => 'Profile 0']),
        );
        self::assertSame(
            'because the video of this file is interlaced, which ' . NameMark::of('Exact Cuts') . ' does not re-encode',
            ExactCutEncoder::refusal(['codec_name' => 'h264', 'profile' => 'High', 'field_order' => 'tt']),
        );
        self::assertSame(
            'because ' . NameMark::of('Exact Cuts') . ' does not re-encode H.265 video of the Rext profile',
            ExactCutEncoder::refusal(['codec_name' => 'hevc', 'profile' => 'Rext']),
        );
    }
}
