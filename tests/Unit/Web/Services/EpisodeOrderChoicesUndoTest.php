<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Services\EpisodeOrderChoices;
use PHPUnit\Framework\TestCase;

/**
 * What the Undo of Use on Metadata Matches says it did, from the panel of the order it chose
 * again: the refetch of the series' episodes is promised only where it was queued.
 */
final class EpisodeOrderChoicesUndoTest extends TestCase
{
    public function testAnUndoWhoseRefetchWasQueuedSaysTheProviderFetchesTheEpisodesAgain(): void
    {
        $undone = EpisodeOrderChoices::undone(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved. TMDB fetches this series\' episodes again in the background.'));

        self::assertTrue($undone->isSuccess());
        self::assertSame('Undone. Tabularr numbers this series as it did before, and TMDB fetches its episodes again in the background.', $undone->getValue());
    }

    /**
     * An Undo whose refetch could not be queued says so, as Use does, because a line that says the
     * provider fetches the episodes again tells a person to wait for something that never comes.
     * The Undo itself is done, so the page still hears that the series changed.
     */
    public function testAnUndoWhoseRefetchCouldNotBeQueuedSaysSoAndPromisesNoFetch(): void
    {
        $undone = EpisodeOrderChoices::undone(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved, but TMDB could not be asked again. This server runs no jobs. TMDB is now the series\' first source.', true));

        self::assertTrue($undone->isSuccess());
        self::assertSame('Undone, and the order chosen before is saved again, but TMDB could not be asked again. This server runs no jobs.', $undone->getValue(), 'The first source the Undo saves again is the one the series had, so no new one is named.');
    }
}
