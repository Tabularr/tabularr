<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Splitting\ExactCutTracks;
use PHPUnit\Framework\TestCase;

/** A file with a track FFmpeg does not write into Matroska keeps the keyframe cut, and the reason names the track. */
final class ExactCutTracksTest extends TestCase
{
    public function testTheReasonNamesTheTrackByItsPlaceAmongThoseOfItsKind(): void
    {
        $refusal = static fn(array ...$streams): ?string => ExactCutTracks::refusal(array_map(static fn(array $stream): array => ['codec_type' => $stream[0], 'codec_name' => $stream[1]], array_values($streams)));
        $exact = NameMark::of('Exact Cuts');

        self::assertSame("because subtitle track 2 of this file is teletext, which $exact cannot cut", $refusal(['video', 'h264'], ['audio', 'ac3'], ['subtitle', 'dvb_subtitle'], ['subtitle', 'dvb_teletext']));
        self::assertSame("because audio track 1 of this file is Blu-ray PCM, which $exact cannot cut", $refusal(['video', 'h264'], ['audio', 'pcm_bluray'], ['subtitle', 'dvb_teletext']));
        self::assertSame("because data track 1 of this file is SCTE-35, which $exact cannot cut", $refusal(['video', 'h264'], ['data', 'scte_35']));
        self::assertSame("because data track 1 of this file is of a kind $exact cannot cut", $refusal(['video', 'h264'], ['audio', 'ac3'], ['data', 'bin_data']));
        self::assertNull($refusal(['video', 'hevc'], ['audio', 'aac_latm'], ['audio', 'truehd'], ['audio', 'pcm_s16le'], ['subtitle', 'hdmv_pgs_subtitle'], ['subtitle', 'dvb_subtitle'], ['attachment', 'ttf']));
    }
}
