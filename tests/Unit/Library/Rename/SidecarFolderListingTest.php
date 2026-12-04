<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\SidecarFolderListing;
use PHPUnit\Framework\TestCase;

/** Pins how one rename run's folder listing follows the moves the run makes. */
final class SidecarFolderListingTest extends TestCase
{
    public function testAFolderNotListedYetHasNoNames(): void
    {
        self::assertNull((new SidecarFolderListing())->names('/media/Movies'));
    }

    public function testAMoveLeavesItsOldFolderAndEntersItsNewOneInByteOrder(): void
    {
        $listing = new SidecarFolderListing();
        $listing->remember('/media/A', ['Movie.en.srt', 'Movie.mkv', 'Other.mkv']);
        $listing->remember('/media/B', ['Zed.mkv']);

        $listing->moved('/media/A/Movie.mkv', '/media/A/Film.mkv');
        $listing->moved('/media/A/Movie.en.srt', '/media/B/Film.en.srt');

        self::assertSame(['Film.mkv', 'Other.mkv'], $listing->names('/media/A'));
        self::assertSame(['Film.en.srt', 'Zed.mkv'], $listing->names('/media/B'));
    }

    public function testAMoveIntoAFolderNotListedYetLeavesItUnlisted(): void
    {
        $listing = new SidecarFolderListing();
        $listing->remember('/media/A', ['Movie.mkv']);

        $listing->moved('/media/A/Movie.mkv', '/media/C/Movie.mkv');

        self::assertSame([], $listing->names('/media/A'));
        self::assertNull($listing->names('/media/C'));
    }
}
