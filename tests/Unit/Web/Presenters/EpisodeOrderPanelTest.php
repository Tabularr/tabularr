<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeState;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\Web\Presenters\EpisodeFitText;
use App\Web\Presenters\EpisodeOrderPanel;
use PHPUnit\Framework\TestCase;

/** The episode order choice on a series' Order tab: its options, the one chosen, and what the stored episodes hold. */
final class EpisodeOrderPanelTest extends TestCase
{
    public function testTheOptionsLeadWithAutomaticAndGroupTheArrangementsByOrder(): void
    {
        $panel = $this->panel($this->state('aired', 'Aired', 'media_manager'), null);

        self::assertSame(
            [
                ['', ['auto', 'aired:', 'absolute:']],
                ['DVD', ['dvd:g-usa']],
                ['Alternate', ['alternate:g-arc']],
            ],
            array_map(static fn(array $group): array => [$group['group'], array_column($group['options'], 'value')], $panel->groups),
        );
        self::assertSame('auto', $panel->selected);
        self::assertSame(["TMDB's episodes are in the Aired order (matches Sonarr)."], $panel->status, 'Sonarr named only the kind of order its files are in.');
    }

    /** TVDB names its order "Aired Order", so the line says the word order once. */
    public function testAnOrderWhoseNameEndsInOrderSaysTheWordOnce(): void
    {
        $panel = EpisodeOrderPanel::build(7, 'thetvdb', 'TVDB', $this->state('aired', 'Aired Order', 'media_manager'), new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::MediaManager), null);

        self::assertSame(["TVDB's episodes are in the Aired Order (matches Sonarr)."], $panel->status);
    }

    public function testAPersonsChoiceIsSelectedAndAnOrderLackingFilesSaysSo(): void
    {
        $chosen = new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::User, 'USA Blu-ray', 'g-usa');
        $state = $this->state('dvd', 'USA Blu-ray', 'user', missing: 3);

        $panel = $this->panel($state, $chosen);

        self::assertSame('dvd:g-usa', $panel->selected);
        self::assertSame(
            ["TMDB's episodes are in the USA Blu-ray order (your choice).", "Of 120 episodes on disk, 3 have another number there."],
            $panel->status,
        );
    }

    public function testAnOrderNotOfferedSaysAiredIsUsed(): void
    {
        $automatic = new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaManager, '2009 Series');

        $panel = EpisodeOrderPanel::build(7, 'themoviedb', 'TMDB', $this->state('aired', 'Aired', 'media_manager', fellBack: true), $automatic, null);

        self::assertSame("TMDB offers no Alternate order named 2009 Series, so its Aired order is used.", $panel->status[1]);
    }

    /** A group set in the media server that the provider lacks says which order is used in its place. */
    public function testTheFallbackOfAGroupOfTheMediaServerIsNamedByTheStatus(): void
    {
        $rest = new ResolvedEpisodeOrder(EpisodeOrder::Dvd, EpisodeOrderSource::MediaManager);
        $automatic = new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaServer, 'Seasons', 'g-gone', $rest);

        $panel = EpisodeOrderPanel::build(7, 'themoviedb', 'TMDB', $this->state('dvd', 'DVD Order', 'media_server', fellBack: true), $automatic, null);

        self::assertSame(["TMDB's episodes are in the DVD Order.", 'TMDB offers no Alternate order named Seasons, so its DVD order is used.'], $panel->status, 'The media server did not give the order in use.');

        $named = EpisodeOrderPanel::build(7, 'themoviedb', 'TMDB', $this->state('alternate', 'Seasons', 'media_server', request: 'id:g-arc'), $automatic, null);
        self::assertSame(["TMDB's episodes are in the Seasons order (from the media server)."], $named->status, 'The media server named this episode group by its id.');
        $kind = EpisodeOrderPanel::build(7, 'themoviedb', 'TMDB', $this->state('dvd', 'DVD', 'media_server'), $rest, null);
        self::assertSame(["TMDB's episodes are in the DVD order (matches the media server)."], $kind->status);
    }

    public function testEpisodesNeverFetchedSayItYet(): void
    {
        self::assertSame(["TMDB has not fetched this series' episodes yet."], $this->panel($this->state('', '', ''), null)->status);
    }

    public function testAPostedValueNamesOnlyAnOfferedOrder(): void
    {
        $offered = $this->state('aired', 'Aired', 'default')->offered;

        self::assertNull(EpisodeOrderPanel::orderFor('auto', $offered));
        self::assertSame('g-arc', (EpisodeOrderPanel::orderFor('alternate:g-arc', $offered) ?: null)?->id);
        self::assertFalse(EpisodeOrderPanel::orderFor('alternate:g-gone', $offered));
        self::assertFalse(EpisodeOrderPanel::orderFor('dvd:', $offered), 'TMDB has no DVD numbering of its own.');
    }

    public function testAFileToReviewIsNoFileWithAnotherNumber(): void
    {
        self::assertSame(
            ["TMDB's episodes are in the Aired order.", 'Of 120 episodes on disk, 1 needs a review.'],
            $this->panel($this->state('aired', 'Aired', 'person', review: 1), null)->status,
        );
        self::assertSame('Of 6 episodes on disk, 1 has another number there, 2 need a review, and 1 is not matched to an episode there.', EpisodeFitText::sentence(2, 1, 1, 2));
    }

    private function panel(MetadataProviderEpisodeState $state, ?ResolvedEpisodeOrder $chosen): EpisodeOrderPanel
    {
        return EpisodeOrderPanel::build(7, 'themoviedb', 'TMDB', $state, new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::MediaManager), $chosen);
    }

    private function state(string $order, string $name, string $source, int $missing = 0, bool $fellBack = false, int $review = 0, string $request = ''): MetadataProviderEpisodeState
    {
        return new MetadataProviderEpisodeState('/tv/Show', $order, $name, $source, $fellBack, [
            new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Story Arcs', 'g-arc'),
            new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'USA Blu-ray', 'g-usa'),
        ], $order === '' ? '' : '2026-11-13 12:00:00', '', 120 - $missing - $review, $missing, 0, $review, $request);
    }
}
