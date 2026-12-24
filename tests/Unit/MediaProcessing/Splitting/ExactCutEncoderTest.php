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

    /**
     * Dolby Vision profile 8 has an HDR10, SDR, or HLG picture beneath its metadata, which libx265
     * re-encodes with the metadata of each frame when FFmpeg is told to, and x265 takes Dolby Vision
     * only with a buffer and a rate set, here the most the stream's level allows on the Main tier.
     */
    public function testDolbyVisionProfile8IsReencodedWithTheMetadataOfEachFrameAndTheLevelsBuffer(): void
    {
        $stream = ['codec_name' => 'hevc', 'profile' => 'Main 10', 'level' => 153, 'pix_fmt' => 'yuv420p10le'];

        $arguments = ExactCutEncoder::arguments($stream, self::dolbyVision(8, 1), 55);

        // Measured on every re-encoded frame over HDR10 (1), SDR (2), and HLG (4).
        foreach ([1, 2, 4] as $compatibility) {
            self::assertNull(ExactCutEncoder::refusal($stream, self::dolbyVision(8, $compatibility)));
        }
        self::assertSame('1', $arguments[array_search('-dolbyvision', $arguments, true) + 1]);
        self::assertStringContainsString(':vbv-maxrate=40000:vbv-bufsize=40000', $arguments[array_search('-x265-params', $arguments, true) + 1]);
        self::assertNotContains('-dolbyvision', ExactCutEncoder::arguments($stream, [], 55));
    }

    /**
     * A profile 5 file has no HDR10 picture beneath its metadata, so a profile FFmpeg cannot set for
     * the re-encode would show those seconds in the wrong colors, and a profile 7 file has an
     * enhancement layer a re-encode of the base layer cannot hold, so each keeps the keyframe cut.
     * The file x265 reads HDR10+ metadata from holds one window and no share of bright pixels, so a file with more keeps
     * the keyframe cut too, as does one in H.264, whose encoder writes none.
     */
    public function testDolbyVisionProfile5And7AndHdr10PlusKeepTheCutACopyMakesAndSayWhy(): void
    {
        $stream = ['codec_name' => 'hevc', 'profile' => 'Main 10'];

        self::assertSame(
            'because the video of this file is Dolby Vision profile 5, whose colors ' . NameMark::of('Exact Cuts') . ' cannot keep in the seconds it re-encodes',
            ExactCutEncoder::refusal($stream, self::dolbyVision(5, 0)),
        );
        self::assertSame(
            'because the video of this file is Dolby Vision profile 7, whose enhancement layer ' . NameMark::of('Exact Cuts') . ' cannot keep in the seconds it re-encodes',
            ExactCutEncoder::refusal($stream, self::dolbyVision(7, 6, true)),
        );
        self::assertSame(
            'because the video of this file is Dolby Vision profile 4, which ' . NameMark::of('Exact Cuts') . ' does not re-encode',
            ExactCutEncoder::refusal($stream, self::dolbyVision(4, 2)),
        );
        $cannot = 'because ' . NameMark::of('Exact Cuts') . ' cannot keep the HDR10+ metadata of this file in the seconds it re-encodes';
        self::assertNull(ExactCutEncoder::refusal($stream, [ExactCutEncoder::HDR10_PLUS => ['num_windows' => 1, 'fraction_bright_pixels' => '0/1000']]));
        self::assertSame($cannot, ExactCutEncoder::refusal($stream, [ExactCutEncoder::HDR10_PLUS => ['num_windows' => 2, 'fraction_bright_pixels' => '0/1000']]));
        self::assertSame($cannot, ExactCutEncoder::refusal($stream, [ExactCutEncoder::HDR10_PLUS => ['num_windows' => 1, 'fraction_bright_pixels' => '3/1000']]));
        self::assertSame($cannot, ExactCutEncoder::refusal(['codec_name' => 'h264', 'profile' => 'High 10'], [ExactCutEncoder::HDR10_PLUS => ['num_windows' => 1]]));
    }

    /** A VOB or an MPG file can hold frames with no time, which a copy that chooses frames by their times cannot tell apart, and a transport stream names one for each. */
    public function testAProgramStreamKeepsTheCutACopyMakesAndSaysWhy(): void
    {
        $stream = ['codec_name' => 'h264', 'profile' => 'High'];

        self::assertSame(
            'because this file is an MPEG program stream, such as a VOB or an MPG file, which can hold frames with no time of their own, and ' . NameMark::of('Exact Cuts') . ' finds a frame by its time',
            ExactCutEncoder::refusal($stream, [], 'mpeg'),
        );
        self::assertNull(ExactCutEncoder::refusal($stream, [], 'mpegts'));
        self::assertNull(ExactCutEncoder::refusal($stream));
    }

    /**
     * The Dolby Vision configuration record as ffprobe reports it in a stream's side data.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function dolbyVision(int $profile, int $compatibility, bool $enhancementLayer = false): array
    {
        return ['DOVI configuration record' => [
            'side_data_type' => 'DOVI configuration record', 'dv_profile' => $profile, 'dv_level' => 6, 'rpu_present_flag' => 1,
            'el_present_flag' => $enhancementLayer ? 1 : 0, 'bl_present_flag' => 1, 'dv_bl_signal_compatibility_id' => $compatibility,
        ]];
    }
}
