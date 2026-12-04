<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\CueLossGuard;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use PHPUnit\Framework\TestCase;

final class CueLossGuardTest extends TestCase
{
    public function testAnEmptyResultIsRefusedWhateverTheInput(): void
    {
        self::assertSame(FixPreview::REFUSED_EMPTY, CueLossGuard::refusal(1, 0));
        self::assertSame(FixPreview::REFUSED_EMPTY, CueLossGuard::refusal(400, 0));
    }

    /** One cue of one is a forced subtitle of one sign, and a short input may lose most of its cues. */
    public function testAShortInputMayKeepAnyShareShortOfNone(): void
    {
        self::assertNull(CueLossGuard::refusal(1, 1));
        self::assertNull(CueLossGuard::refusal(10, 1));
    }

    public function testALongerInputMustKeepHalfItsCues(): void
    {
        self::assertSame('The fix would keep 1 of 400 cues.', CueLossGuard::refusal(400, 1));
        self::assertSame('The fix would keep 5 of 11 cues.', CueLossGuard::refusal(11, 5));
        self::assertNull(CueLossGuard::refusal(11, 6), 'six of eleven is more than half');
        self::assertNull(CueLossGuard::refusal(12, 6), 'exactly half is kept');
        self::assertNull(CueLossGuard::refusal(400, 380));
    }
}
