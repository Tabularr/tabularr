<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use App\Web\Services\SubtitleManager\SubtitleTreeVideo;
use PHPUnit\Framework\TestCase;

final class SubtitleTreeVideoTest extends TestCase
{
    public function testTheSummaryCountsSubtitles(): void
    {
        self::assertSame('No subtitles', self::video([])->summary());
        self::assertSame('1 subtitle', self::video([self::track(false)])->summary());
        self::assertSame('2 subtitles', self::video([self::track(false), self::track(true)])->summary());
    }

    public function testOnlyAVideoWithATextSubtitleHasTextToRead(): void
    {
        self::assertFalse(self::video([])->hasText());
        self::assertFalse(self::video([self::track(true)])->hasText());
        self::assertTrue(self::video([self::track(true), self::track(false)])->hasText());
    }

    /** @param list<SubtitleTreeTrack> $tracks */
    private static function video(array $tracks): SubtitleTreeVideo
    {
        return new SubtitleTreeVideo(4, 'S01E04', 'The Tide Table', 'Show - S01E04.mkv', $tracks, false, false);
    }

    private static function track(bool $imageBased): SubtitleTreeTrack
    {
        return new SubtitleTreeTrack('k', '4-a', false, '', 3, '', ['en'], 'English', false, false, false, false, 'SRT', 600, $imageBased, false, [], []);
    }
}
