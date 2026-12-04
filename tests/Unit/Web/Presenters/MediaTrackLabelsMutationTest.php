<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MediaTrackLabels;
use PHPUnit\Framework\TestCase;

/** Track labels normalize codecs and reject incomplete video dimensions. */
final class MediaTrackLabelsMutationTest extends TestCase
{
    /** Video labels normalize codec text and reject incomplete dimensions. */
    public function testVideoCodecsIgnoreWhitespaceAndCase(): void
    {
        self::assertSame('MPEG-4', MediaTrackLabels::videoCodec(' mpeg-4 visual '));
        self::assertSame('Unlisted', MediaTrackLabels::videoCodec(' Unlisted '));
        self::assertSame('', MediaTrackLabels::videoCodec(null));
        foreach ([[0, 1080], [1920, 0], [null, 1080], [1920, null], [-1, 1080]] as [$width, $height]) {
            self::assertSame('HEVC', MediaTrackLabels::video('HEVC', $width, $height));
        }
    }

    /** Subtitle codec identifiers outrank display formats after normalization. */
    public function testSubtitleCodecIdsTakePriorityAndNormalizeTheirInput(): void
    {
        self::assertSame('SRT', MediaTrackLabels::subtitle('ASS', ' s_text/utf8 '));
        self::assertSame('SRT', MediaTrackLabels::subtitle(' subrip ', 'unknown'));
        self::assertSame('Teletext', MediaTrackLabels::subtitle(' Teletext ', 'unknown'));
        self::assertSame('', MediaTrackLabels::subtitle(null));
    }
}
