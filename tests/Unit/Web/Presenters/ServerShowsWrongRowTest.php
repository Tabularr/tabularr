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
use Tests\Support\Web\CheckedViewRenderer;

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

        self::assertSame([['Not known', HeldEpisode::UNCOMPARED]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    /** Plex shows only an IMDb episode, which no match of Tabularr names, so nothing compares the two. */
    public function testAFileShownOnlyByAProviderTabularrHoldsNoMatchOfIsNotCompared(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['imdb' => ['tt9']], paths: ['/tv/S01E01.mkv']));

        self::assertSame([['Not known', HeldEpisode::UNCOMPARED]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    /**
     * The dialog gives the reason of a file Tabularr knows that Plex shows under another episode ID:
     * nothing compares the two. It never says that the file's match waits for a person, which it does not.
     */
    public function testTheDialogSaysNothingComparesAKnownFileShownUnderAnotherId(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Episode 1', ids: ['tmdb' => ['77']], paths: ['/tv/S01E01.mkv']));

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/server-shows-wrong-modal.php', [
            'preview' => $preview, 'serverName' => 'Plex', 'typeLabel' => 'Plex', 'art' => null, 'rightText' => '',
        ]);

        self::assertStringContainsString('Files Tabularr Cannot Check in Plex', $html);
        self::assertStringContainsString('data-server-shows-uncompared', $html);
        self::assertStringContainsString('Tabularr knows which episode some of these files hold, but Plex shows them under episode IDs that no match of Tabularr names, so Tabularr cannot check them.', $html);
        self::assertStringNotContainsString('data-server-shows-to-check', $html);
        self::assertStringNotContainsString('wait for a person', $html);
    }

    /**
     * OPEN_PICKS 534 2: Emby shows each file by its file name with no episode ID, so the dialog lists
     * every file as Not known, and says in one sentence why, which it did not.
     */
    public function testTheDialogSaysWhyAServerThatShowsNoEpisodeIdsCannotBeChecked(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, '', 'The Amber Gate', paths: ['/tv/S01E01.mkv'], byFile: true));

        self::assertSame([['Not known', '']], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/server-shows-wrong-modal.php', [
            'preview' => $preview, 'serverName' => 'Lab Emby', 'typeLabel' => 'Emby', 'art' => null, 'rightText' => '',
        ]);

        self::assertStringContainsString('Files Tabularr Cannot Check in Emby', $html);
        self::assertStringContainsString('data-server-shows-no-ids', $html);
        self::assertStringContainsString('Emby shows no episode ID for these files, so Tabularr cannot check which episode it shows for them.', $html);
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
