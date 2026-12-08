<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaServer\MetadataLocks\LockedCounts;
use App\MediaServer\MetadataLocks\TitleLocks;
use App\Web\Presenters\LockUndoButton;
use App\Web\Presenters\TitleLockText;
use PHPUnit\Framework\TestCase;

final class TitleLockTextTest extends TestCase
{
    public function testTheSentenceNamesTheFieldsWhatTheyAreOfAndTheDay(): void
    {
        self::assertSame('Tabularr locked the titles and summaries of 34 episodes on 2026-11-24.', TitleLockText::sentence(new TitleLocks('plex', 'Attic', '', 34, 34, 34, 0, false), '2026-11-24'));
        self::assertSame('Tabularr locked the titles of 34 episodes, 2 seasons, and the series.', TitleLockText::sentence(new TitleLocks('plex', 'Attic', '', 37, 0, 34, 2, true), ''));
        self::assertSame('Tabularr locked the summary of 1 episode.', TitleLockText::sentence(new TitleLocks('plex', 'Attic', '', 0, 1, 1, 0, false), ''));
        self::assertSame('Tabularr locked the title and summary of the movie.', TitleLockText::sentence(new TitleLocks('plex', 'Attic', '', 1, 1, 0, 0, false, movie: true), ''));
    }

    /** The Unlock of the Sources tab names the server whose source it stands under, because Jellyfin and Emby have locks too. */
    public function testTheUnlockConfirmNamesItsServer(): void
    {
        self::assertSame('Only the locks Tabularr set are taken away. The text stays until Jellyfin\'s next refresh.', TitleLockText::unlockConfirm('jellyfin'));
        self::assertSame('Only the locks Tabularr set are taken away. The text stays until Plex\'s next refresh.', TitleLockText::unlockConfirm('plex'));
    }

    public function testUndoAsksWithTheNumberOfSeriesAndSaysWhatItLeaves(): void
    {
        $counts = new LockedCounts(35, 2, 4120, 4080, ['show' => 35, 'episode' => 4083, 'movie' => 2]);
        self::assertSame('Unlock what this run locked in 35 series and 2 movies?', LockUndoButton::question($counts));
        self::assertSame('4,120 titles and 4,080 summaries of 35 series, 4,083 episodes, and 2 movies are unlocked. Locks that were there before stay. The text stays until each media server\'s next refresh.', LockUndoButton::detail($counts));
        self::assertStringStartsWith('The title of 1 episode is unlocked.', LockUndoButton::detail(new LockedCounts(1, 0, 1, 0, ['episode' => 1])));
        self::assertSame('Unlock what this run locked in 1 movie?', LockUndoButton::question(new LockedCounts(0, 1, 1, 1, ['movie' => 1])));
    }
}
