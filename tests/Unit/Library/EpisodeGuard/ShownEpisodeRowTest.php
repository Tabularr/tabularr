<?php

declare(strict_types=1);

namespace Tests\Unit\Library\EpisodeGuard;

use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ShownEpisodeRow::class)]
final class ShownEpisodeRowTest extends TestCase
{
    /** A server that matched the file to no episode and names it after the file shows the file's name. */
    public function testAFileTheServerMatchedToNoEpisodeShowsItsFileName(): void
    {
        self::assertTrue(self::row(ShownEpisodeKind::Unmatched, 'Pilot', 'Pilot.mkv')->showsFileName());
        self::assertTrue(self::row(ShownEpisodeKind::Unmatched, 'Pilot.mkv', 'Pilot.mkv')->showsFileName());
        self::assertFalse(self::row(ShownEpisodeKind::Unmatched, 'Episode 4', 'Pilot.mkv')->showsFileName());
    }

    /**
     * A server that matched the file to another episode shows that episode's title, even when the
     * title is the file's base name, as a file named Pilot.mkv shown as another episode titled Pilot.
     */
    public function testAFileTheServerMatchedToAnotherEpisodeShowsThatEpisodesTitle(): void
    {
        self::assertFalse(self::row(ShownEpisodeKind::Another, 'Pilot', 'Pilot.mkv')->showsFileName());
    }

    public function testNothingShownOrNoFileIsNoFileName(): void
    {
        self::assertFalse(self::row(ShownEpisodeKind::Unmatched, '', 'Pilot.mkv')->showsFileName());
        self::assertFalse(self::row(ShownEpisodeKind::Unmatched, 'Pilot', '')->showsFileName());
    }

    private static function row(ShownEpisodeKind $kind, string $shows, string $fileName): ShownEpisodeRow
    {
        return new ShownEpisodeRow(1, 2, 'Star Harbor', 2024, 'emby', 'Emby Main', 3, '7', '702', $kind, 1, 1, 'Salt and Copper', $shows, null, '2026-12-03 12:00:00', $fileName);
    }
}
