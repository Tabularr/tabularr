<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use PHPUnit\Framework\TestCase;

final class PlannedTracksTest extends TestCase
{
    public function testATrackIsPlannedByItsStreamOrder(): void
    {
        $planned = new PlannedTracks([3 => [], 7 => ['1000:abc' => 'keep']]);

        self::assertTrue($planned->includes(self::track(3)));
        self::assertTrue($planned->includes(self::track(7)));
        self::assertFalse($planned->includes(self::track(4)));
    }

    /** A track whose stream order nobody reported can never match a plan entry. */
    public function testATrackWithNoStreamOrderIsNeverPlanned(): void
    {
        $planned = new PlannedTracks([0 => ['1000:abc' => 'remove']]);

        self::assertFalse($planned->includes(self::track(null)));
        self::assertSame([], $planned->lineOverrides(self::track(null)));
    }

    public function testEachTrackCarriesItsOwnLineChoices(): void
    {
        $planned = new PlannedTracks([3 => [], 7 => ['1000:abc' => 'keep', '2000:def' => 'remove']]);

        self::assertSame([], $planned->lineOverrides(self::track(3)));
        self::assertSame(['1000:abc' => 'keep', '2000:def' => 'remove'], $planned->lineOverrides(self::track(7)));
        self::assertSame([], $planned->lineOverrides(self::track(9)));
    }

    public function testTheStreamOrdersAreListedInOrder(): void
    {
        self::assertSame([2, 5, 11], (new PlannedTracks([11 => [], 2 => [], 5 => []]))->streamOrders());
        self::assertSame([], (new PlannedTracks([]))->streamOrders());
    }

    private static function track(?int $streamOrder): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setStreamOrder($streamOrder);

        return $track;
    }
}
