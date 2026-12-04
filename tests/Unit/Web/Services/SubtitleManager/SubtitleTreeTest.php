<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Web\Services\SubtitleManager\SubtitleTree;
use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use App\Web\Services\SubtitleManager\SubtitleTreeVideo;
use PHPUnit\Framework\TestCase;

final class SubtitleTreeTest extends TestCase
{
    public function testTheTreeCountsFilesAndSubtitles(): void
    {
        $tree = new SubtitleTree([self::video([self::track()]), self::video([])], [], [], false, 1000, []);

        self::assertSame(1, $tree->sourceCount());
        self::assertSame('2 files · 1 subtitle', $tree->summary());
        self::assertSame('1 file · 0 subtitles', (new SubtitleTree([self::video([])], [], [], false, 1000, []))->summary());
        self::assertSame('1 file · 2 subtitles', (new SubtitleTree([self::video([self::track(), self::track()])], [], [], false, 1000, []))->summary());
    }

    public function testTheTreeGroupsBothHeaderCounts(): void
    {
        $videos = array_fill(0, 1234, self::video([self::track()]));
        $tree = new SubtitleTree($videos, [], [], false, 2000, []);

        self::assertSame(1234, $tree->sourceCount());
        self::assertSame('1,234 files · 1,234 subtitles', $tree->summary());
    }

    public function testAnImageBasedSubtitleCountsWhereItIsAndAsImageBased(): void
    {
        $tree = new SubtitleTree([self::video([self::track(), self::track(imageBased: true)]), self::video([self::track(external: true)])], [], [], false, 1000, []);

        self::assertSame(['external' => 1, 'embedded' => 2, 'image_based' => 1], $tree->kindCounts());
        self::assertSame(['external' => 0, 'embedded' => 0, 'image_based' => 0], (new SubtitleTree([self::video([])], [], [], false, 1000, []))->kindCounts());
    }

    /** @param list<SubtitleTreeTrack> $tracks */
    private static function video(array $tracks): SubtitleTreeVideo
    {
        return new SubtitleTreeVideo(4, 'S01E04', 'The Tide Table', 'Show - S01E04.mkv', $tracks, false, false);
    }

    private static function track(bool $external = false, bool $imageBased = false): SubtitleTreeTrack
    {
        return new SubtitleTreeTrack('k', '4-a', $external, '', 3, '', 'en', 'English', false, false, false, false, 'SRT', 600, $imageBased, false, [], []);
    }
}
