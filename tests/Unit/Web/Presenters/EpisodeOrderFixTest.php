<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderFix;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\EpisodeServerShows;
use PHPUnit\Framework\TestCase;

/**
 * EPISODE-MATCHING-WRONG-FILE-DIALOG item 1, and 487-EPISODE-ORDER-DIALOG-AND-TEXT 1 (f): Set
 * Episode Order, opened on the order a media server shows a series in now, shows what fixes the
 * files the server shows as the wrong episode where it is used. An order the server lists in which
 * every file is at its own number, the one the card's panel of that server offers Set on, carries a
 * tag in the New Order menu. Where the server lists none, the menu ends with a note, a Tabularr task
 * that fixes them is a button with its tooltip, and a step in the server is one sentence. Plex,
 * Jellyfin, and Emby all get it.
 */
final class EpisodeOrderFixTest extends TestCase
{
    public function testAnOrderTheServerListsWithEveryFileAtItsNumberFixesThem(): void
    {
        $fix = EpisodeOrderFix::of(self::row([self::tabularr(1), self::plex(1, [0, 1])]), 'plex_main', new DateFormatter());

        self::assertNotNull($fix);
        self::assertSame(self::dvd()->plexWish(ExternalIdScheme::Tmdb), $fix->wish);
        self::assertNotSame('', $fix->wish, "The menu tags the order the card's Set in Plex would set.");
        self::assertSame(['', null, ''], [$fix->note, $fix->task, $fix->step], 'Choosing the order is all a person does.');
    }

    public function testWherePlexListsNoSuchOrderItOffersTheHintsOrSaysWhatToDoInPlex(): void
    {
        $fix = EpisodeOrderFix::of(self::row([self::tabularr(1), self::plex(1, [1])]), 'plex_main', new DateFormatter());

        self::assertNotNull($fix);
        self::assertSame('', $fix->wish);
        self::assertSame('No order Plex Main lists for this series has every file at its own episode number.', $fix->note);
        self::assertSame(EpisodeOrderWayAction::WritePlexmatch, $fix->task);
        self::assertSame('Writes a .plexmatch file that tells Plex the episode of each of these files.', $fix->taskTip);
        self::assertSame('', $fix->step);

        $nfo = EpisodeOrderFix::of(self::row([self::tabularr(1), self::plex(1, [1], readsNfo: true)]), 'plex_main', new DateFormatter());
        self::assertSame(EpisodeOrderWayAction::Rename, $nfo?->task, 'A library that reads NFO files gets no hints, and the rename fixes the files.');
        self::assertSame('Renames these files to the episode numbers of the order Tabularr uses, so Plex shows them right.', $nfo->taskTip);
        self::assertSame('If Plex matched the series to the wrong show, choose Fix Match on the series in Plex.', $nfo->step);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG: where the order Plex shows has every file at its own number
     * and Plex still shows files wrong, Plex lists those episodes at other numbers than the provider,
     * as with A Million Little Things, so no order is offered even where Tabularr counts another as
     * fitting, and the hints for exactly those files are.
     */
    public function testWhereTheOrderShownFitsAndPlexShowsFilesWrongOnlyTheHintsFixThem(): void
    {
        $fix = EpisodeOrderFix::of(self::row([self::tabularr(0), self::plex(0, [0, 1])]), 'plex_main', new DateFormatter());

        self::assertSame(['', 'No order Plex Main lists shows these files as the right episode.', EpisodeOrderWayAction::WritePlexmatch], [$fix?->wish, $fix?->note, $fix?->task]);
    }

    public function testJellyfinAndEmbyGetTheirOwnSetAndTheirOwnWords(): void
    {
        foreach (['Jellyfin', 'Emby'] as $type) {
            $listed = EpisodeOrderFix::of(self::row([self::tabularr(1), self::display($type, 1, [0, 1], [0 => 'order:dvd', 1 => 'library'])]), 'display_1', new DateFormatter());
            self::assertSame('order:dvd', $listed?->wish, $type);

            $none = EpisodeOrderFix::of(self::row([self::tabularr(1), self::display($type, 1, [1], [1 => 'library'])]), 'display_1', new DateFormatter());
            self::assertSame('No order ' . $type . ' Den lists for this series has every file at its own episode number.', $none?->note, $type);
            self::assertSame([EpisodeOrderWayAction::Rename, 'Renames these files to the episode numbers of the order Tabularr uses, so ' . $type . ' shows them right.', ''], [$none->task, $none->taskTip, $none->step], $type . ' has no Fix Match, so only the rename is offered.');

            $fits = EpisodeOrderFix::of(self::row([self::tabularr(0), self::display($type, 0, [0, 1], [0 => 'library', 1 => 'order:aired'])]), 'display_1', new DateFormatter());
            self::assertSame([null, "Refresh the series' metadata in " . $type . ', and choose to replace all of it.'], [$fits?->task, $fits?->step], 'Where the order shown fits, the server reads its episodes again.');
        }
    }

    /** A server the row lacks has no fix. */
    public function testAServerTheRowLacksHasNone(): void
    {
        self::assertNull(EpisodeOrderFix::of(self::row([self::tabularr(0), self::plex(0, [0, 1])]), 'another', new DateFormatter()));
    }

    private static function dvd(): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), false, best: true);
    }

    private static function aired(): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 10], new EpisodeOrderScore(7, 3, 0, 0, null), false);
    }

    private static function tabularr(int $line): EpisodeOrderUser
    {
        return new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $line);
    }

    /** @param list<int|null> $lists */
    private static function plex(int $line, array $lists, bool $readsNfo = false): EpisodeOrderUser
    {
        return (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', $line))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', $lists, true, $readsNfo, connectionKey: 'plex_main');
    }

    /**
     * @param list<int> $lists
     * @param array<int, string> $wishes
     */
    private static function display(string $type, int $line, array $lists, array $wishes): EpisodeOrderUser
    {
        return (new EpisodeOrderUser(strtolower($type), $type . ' Den', $type . ' Den shows this series.', $line))
            ->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, $type, $lists, true, wishes: $wishes, connectionKey: 'display_1');
    }

    /** @param list<EpisodeOrderUser> $usedBy */
    private static function row(array $usedBy): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Dark',
            2017,
            '/tv/Dark',
            'ended',
            EpisodeOrderGroup::Switch,
            [1 => 10],
            [self::dvd(), self::aired()],
            'tmdbAiring',
            '',
            '',
            false,
            true,
            tmdbService: 'themoviedb',
            tmdbId: '1396',
            servers: [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')],
            usedBy: $usedBy,
        );
    }
}
