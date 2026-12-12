<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ServerShowsWrongRow;
use PHPUnit\Framework\TestCase;

/**
 * The dialog of the files a media server shows wrong and the cell a kept read counts judge a file
 * by the rule the cell of a sync's count uses, {@see \App\Library\EpisodeGuard\ShownEpisodeRepository::shownKnown()}:
 * a file is right only where the server shows it by the ID a proved match of that provider names.
 * Each file here holds The Amber Gate, which TMDB's match proves by its name.
 */
final class ServerShowsWrongRowTest extends TestCase
{
    /** The control: Plex shows TMDB's episode 1, which the proved match names, so nothing is listed. */
    public function testAFileShownByTheIdItsProvedMatchNamesIsRight(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['tmdb' => ['1']], paths: ['/tv/S01E01.mkv']));

        self::assertSame([], ServerShowsWrongRow::listOf($preview));
        self::assertTrue(self::kept($preview)->allCorrect());
    }

    /**
     * Plex shows only TVDB's episode, whose match waits for a person, so nothing compared what Plex
     * shows with what Tabularr knows, and the file is not known because its match waits.
     */
    public function testAFileShownOnlyByAnIdOfAProviderWhoseMatchWaitsIsNotKnown(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['tvdb' => ['901']], paths: ['/tv/S01E01.mkv']));

        $rows = ServerShowsWrongRow::listOf($preview);
        self::assertSame([['Not known', HeldEpisode::TO_CHECK]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], $rows));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    /** Plex shows another TMDB episode under a title that names none, so it is not known whether it is right. */
    public function testAFileShownAsAnotherEpisodeOfItsProvedProviderIsNotKnown(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Episode 1', ids: ['tmdb' => ['77']], paths: ['/tv/S01E01.mkv']));

        self::assertSame([['Not known', '']], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    private static function preview(ServerEpisode $now): OrderPreview
    {
        $held = new HeldEpisode('The Amber Gate', ['The Amber Gate'], ['2024-01-01'], ['tmdb' => ['1']], 1, provedIds: ['tmdb' => ['1']], whyNot: ['tvdb' => HeldEpisode::TO_CHECK]);
        $show = new ServerShow('70', 'plex://show/1', 'Some Show', 2024, '7', 'TV', 'tmdbAiring', [], '', null, 1);
        $plan = new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['70' => [new PlannedEpisode($now, $held, $now, [])]]);

        return new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', $plan);
    }

    private static function kept(OrderPreview $preview): EpisodeServerShows
    {
        self::assertNotNull($preview->plan);

        return EpisodeServerShows::ofKeptRead($preview->plan, 'Plex', 'Plex');
    }
}
