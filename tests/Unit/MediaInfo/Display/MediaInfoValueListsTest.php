<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Display;

use App\MediaInfo\Display\MediaInfoValueLists;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use PHPUnit\Framework\TestCase;

final class MediaInfoValueListsTest extends TestCase
{
    public function testTheChannelLayoutsHoldTheLayoutFixIncompatibleAacFixes(): void
    {
        self::assertArrayHasKey(FfmpegProcessor::AAC_INCOMPATIBLE_LAYOUT, MediaInfoValueLists::CHANNEL_LAYOUTS);
        self::assertSame('Stereo', MediaInfoValueLists::CHANNEL_LAYOUTS['L R']);
    }

    public function testEveryLayoutIsMediaInfoSpeakerNotationAndEveryNameIsShort(): void
    {
        foreach (MediaInfoValueLists::CHANNEL_LAYOUTS as $layout => $name) {
            self::assertMatchesRegularExpression('/^(?:[A-Z][A-Za-z]*)(?: [A-Z][A-Za-z]*)*$/', $layout);
            self::assertLessThanOrEqual(4, count(explode(' ', $name)), $name);
        }
    }

    public function testTheLevelsCoverEveryHevcLevelInAscendingOrder(): void
    {
        foreach (['1', '2', '2.1', '3', '3.1', '4', '4.1', '5', '5.1', '5.2', '6', '6.1', '6.2'] as $hevc) {
            self::assertContains($hevc, MediaInfoValueLists::FORMAT_LEVELS);
        }
        $numeric = array_map(static fn(string $level): float => (float) $level, MediaInfoValueLists::FORMAT_LEVELS);
        $sorted = $numeric;
        sort($sorted);

        self::assertSame($sorted, $numeric);
        self::assertNotContains('4.0', MediaInfoValueLists::FORMAT_LEVELS, 'MediaInfo writes a whole level without .0');
    }
}
