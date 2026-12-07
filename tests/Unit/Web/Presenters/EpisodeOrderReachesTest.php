<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\MediaServer\Plexmatch\PlexmatchFacts;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchRule;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReaches;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\EpisodeServerShows;
use PHPUnit\Framework\TestCase;

/**
 * OWNER-ORDER-CARD-ONE-ORDER: an Episode Matching card opens with no order chosen and says its
 * finding in one sentence, and the order a person clicks gets one panel for each place it has to
 * reach, each saying only Done, a button, Not needed, or Not possible with its reason, naming no
 * other order.
 */
final class EpisodeOrderReachesTest extends TestCase
{
    private const string BEFORE_TVDB_STOP = '2026-11-01';

    private const string AFTER_TVDB_STOP = '2026-12-07';

    public function testAClosedCardSaysWhichOrderHasEveryFileOrHowCloseTheClosestComes(): void
    {
        self::assertSame('TMDB DVD has all 10 files at the same episode number.', (string) self::row([self::dvd(), self::aired(), self::tvdb()])->finding());
        self::assertSame(
            'No order has every file at the same episode number, and the closest, TMDB Aired, has 7 of the 10.',
            (string) self::row([self::aired(best: true), self::tvdb(new EpisodeOrderScore(6, 4, 0, 0, null))])->finding(),
        );
        self::assertSame(
            'TVDB Aired has all 10 files at the same episode number.',
            (string) self::row([self::aired(best: true), self::tvdb()])->finding(),
            'TheTVDB\'s order is named where no TMDB order has every file.',
        );
        self::assertSame('', (string) self::row([])->finding(), 'A series with no counted order says nothing.');
    }

    public function testAClosedCardSaysWhenTheSeriesShowsRightEverywhere(): void
    {
        $right = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(0), self::plex(0, [0, 1])], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')]);
        $wrong = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(0), self::plex(1, [0, 1])], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')]);

        self::assertSame('TMDB DVD has all 10 files at the same episode number, and the series shows right in Tabularr and on every media server.', (string) $right->finding());
        self::assertSame('TMDB DVD has all 10 files at the same episode number.', (string) $wrong->finding());
    }

    public function testThePanelsStandInTheOrderOfThePlacesTheOrderHasToReach(): void
    {
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::sonarr(2), self::plex(1, [0, 1]), self::jellyfin(1)]);

        self::assertSame(
            ['Tabularr', 'Plex Main', 'Jellyfin', '.plexmatch Files', 'Files on Disk', 'TMDB'],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->name, $row->reaches(0, new DateFormatter(), self::AFTER_TVDB_STOP)),
        );
        self::assertSame(
            ['Tabularr', 'Jellyfin', 'Files on Disk', 'TMDB'],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->name, self::row([self::dvd(), self::aired()], [self::tabularr(1), self::jellyfin(1)])->reaches(0, new DateFormatter())),
            'Only a series Plex shows has a .plexmatch panel.',
        );
        self::assertSame([], self::row([self::dvd()])->reaches(4, new DateFormatter()), 'An order the series no longer has has no panels.');
    }

    public function testTabularrIsDoneOnItsOrderAndOffersSetInTabularrOnAnother(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];

        self::assertSame([EpisodeOrderReach::DONE, null], self::state(self::row($lines, [self::tabularr(0)]), 0, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::UseOrder], self::state(self::row($lines, [self::tabularr(1)]), 0, 0));
        self::assertSame([EpisodeOrderReach::WORKING, null], self::state(self::row($lines, [self::tabularr(0, EpisodeOrderUser::WAITING)]), 0, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::UseOrder], self::state(self::row($lines, [self::tabularr(0, EpisodeOrderUser::FAILED)]), 0, 0), 'A fetch that failed offers Set in Tabularr again.');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, null], self::state(self::row($lines, [self::tabularr(0)]), 2, 0), 'Episode Matching sets no TVDB order in Tabularr.');
    }

    public function testEachPlexIsDoneSetOrNotPossibleWithWhy(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $panel = static fn(EpisodeOrderUser $plex, int $card, string $today = self::AFTER_TVDB_STOP): EpisodeOrderReach => self::row($lines, [self::tabularr(1), $plex])->reaches($card, new DateFormatter(), $today)[1];

        self::assertSame(EpisodeOrderReach::DONE, $panel(self::plex(0, [0, 1]), 0)->state);
        $set = $panel(self::plex(1, [0, 1]), 0);
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::SetInPlex], [$set->state, $set->action]);
        self::assertNotSame('', $set->wish, 'Set in Plex opens with the card\'s order chosen.');
        self::assertSame('Plex does not list this order for this series. Choose an order Plex lists to set it in Plex.', $panel(self::plex(1, [1]), 0)->why);
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $panel(self::plex(1, [1]), 0)->state);
        self::assertSame(EpisodeOrderReach::WORKING, $panel(self::plex(0, [0, 1], EpisodeOrderUser::WAITING), 0)->state);
        self::assertStringStartsWith('Plex lists TMDB\'s orders for a series only after it refreshes the series', $panel(self::plex(1, [], listsRead: false), 0)->why);
        self::assertSame('Plex stopped offering TVDB\'s orders on December 3, 2026.', $panel(self::plex(1, [0, 1, 2]), 2)->why);
        self::assertSame(EpisodeOrderReach::ACTION, $panel(self::plex(1, [0, 1, 2]), 2, self::BEFORE_TVDB_STOP)->state, 'Before the day Plex still offers TVDB\'s orders.');
    }

    public function testJellyfinIsDoneOnItsDisplayOrderAndSaysWhereToChooseAnother(): void
    {
        $lines = [self::dvd(), self::aired()];

        self::assertSame(EpisodeOrderReach::DONE, self::row($lines, [self::jellyfin(0)])->reaches(0, new DateFormatter())[1]->state);
        $other = self::row($lines, [self::jellyfin(1)])->reaches(0, new DateFormatter())[1];
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $other->state);
        self::assertSame('Tabularr cannot set the order Jellyfin shows. Open the series in Jellyfin, choose Edit metadata in its menu, and choose this order under Display order.', $other->why);
    }

    /**
     * Write Them Anyway queued a run that wrote nothing where Plex lists an order that fits
     * (PlexmatchRefusal::AnotherOrderFits). The panel says Not needed there with no button.
     */
    public function testThePlexmatchPanelSaysNotNeededWherePlexListsAnOrderThatFits(): void
    {
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::plex(1, [0, 1])]);
        $panel = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertSame(PlexmatchRefusal::AnotherOrderFits, PlexmatchRule::refusal(self::facts($row))?->refusal);
        self::assertSame([EpisodeOrderReach::NOT_NEEDED, null], [$panel->state, $panel->action]);
        self::assertSame('Plex lists an order that has every file at its own episode number, so Tabularr writes no .plexmatch file.', $panel->why);
    }

    public function testThePlexmatchPanelOffersItsButtonOnlyOnTheOrderPlexShows(): void
    {
        $row = self::row([self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))], [self::tabularr(0), self::plex(0, [0, 1])]);

        $shown = self::named($row->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::WritePlexmatch], [$shown->state, $shown->action]);
        $other = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'The hints use the order Plex shows the series in, and that is not this order.'], [$other->state, $other->why]);
    }

    /**
     * The proof of the panel's promise: over every mix of the orders Plex shows and lists, their
     * counts, and the libraries' NFO reading, the panel offers Write .plexmatch Files only where
     * {@see PlexmatchRule}, which the decider asks too, plans a file.
     */
    public function testThePlexmatchPanelNeverOffersAButtonWhereTheDeciderWouldRefuse(): void
    {
        $scores = [new EpisodeOrderScore(10, 0, 0, 0, null), new EpisodeOrderScore(7, 3, 0, 0, null), new EpisodeOrderScore(4, 6, 0, 0, null), null];
        $offered = 0;
        foreach ($scores as $first) {
            foreach ($scores as $second) {
                foreach ([0, 1, 2] as $shown) {
                    foreach ([[0], [1], [0, 1], [0, 1, null]] as $lists) {
                        foreach ([false, true] as $readsNfo) {
                            $lines = [self::line('Aired', 'aired:', $first, best: true), self::line('DVD', 'dvd:', $second), self::tvdb()];
                            $row = self::row($lines, [self::tabularr(0), self::plex($shown, $lists, readsNfo: $readsNfo)]);
                            foreach ([0, 1, 2] as $card) {
                                $panel = self::named($row->reaches($card, new DateFormatter()), '.plexmatch Files');
                                if ($panel->action === null) {
                                    continue;
                                }
                                $offered++;
                                self::assertNull(PlexmatchRule::refusal(self::facts($row)), 'A button where the decider refuses.');
                                self::assertSame($shown, $card, 'A button for an order Plex does not show.');
                            }
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(0, $offered, 'Some mix offers the button.');
    }

    public function testTheFilesAreRenamedOnlyToTheOrderTabularrUses(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::Rename], self::state(self::row($lines, [self::tabularr(0)]), 0, 1));
        self::assertSame('Set this order in Tabularr first, because a rename gives the files the numbers of the order Tabularr uses.', self::row($lines, [self::tabularr(1)])->reaches(0, new DateFormatter())[1]->why);
        self::assertSame('Sonarr manages this series and would rename the files back.', self::row($lines, [self::tabularr(0)], managedBy: 'Sonarr')->reaches(0, new DateFormatter())[1]->why);
        self::assertSame([EpisodeOrderReach::NOT_NEEDED, null], self::state(self::row([self::dvd()], [self::tabularr(0)]), 0, 1));
    }

    public function testTheProviderPanelLinksToWhereTheOrderIsCorrected(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null)), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $row = self::row($lines, [self::tabularr(0)]);
        $at = static fn(int $card): EpisodeOrderReach => $row->reaches($card, new DateFormatter())[2];

        self::assertSame('https://www.themoviedb.org/tv/1396/seasons', $at(0)->url);
        self::assertSame('https://www.themoviedb.org/tv/1396/episode_group/5eb730', $at(1)->url);
        self::assertSame(['TVDB', 'https://thetvdb.com/series/dark'], [$at(2)->name, $at(2)->url]);
        self::assertSame(EpisodeOrderReach::NOT_NEEDED, self::row([self::dvd()], [self::tabularr(0)])->reaches(0, new DateFormatter())[2]->state);
    }

    public function testNoPanelNamesAnOrderButTheCards(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $row = self::row($lines, [self::tabularr(1), self::sonarr(2), self::plex(2, [0, 1, 2]), self::jellyfin(1)]);
        foreach ([0, 1, 2] as $card) {
            foreach ($row->reaches($card, new DateFormatter(), self::AFTER_TVDB_STOP) as $panel) {
                foreach ($lines as $index => $line) {
                    if ($index !== $card) {
                        self::assertStringNotContainsString($line->name(), $panel->why, $panel->name . ' on ' . $lines[$card]->name());
                    }
                }
            }
        }
    }

    public function testEverythingIsDoneWhereTheOrderShowsRightEverywhere(): void
    {
        $row = self::row([self::dvd(), self::aired()], [self::tabularr(0), self::plex(0, [0, 1]), self::jellyfin(0)]);

        self::assertSame(
            [EpisodeOrderReach::DONE, EpisodeOrderReach::DONE, EpisodeOrderReach::DONE, EpisodeOrderReach::NOT_NEEDED, EpisodeOrderReach::NOT_NEEDED, EpisodeOrderReach::NOT_NEEDED],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->state, $row->reaches(0, new DateFormatter())),
        );
    }

    private static function facts(EpisodeOrderReviewRow $row): PlexmatchFacts
    {
        return EpisodeOrderReaches::plexmatchFacts($row);
    }

    /** @return array{string, EpisodeOrderWayAction|null} */
    private static function state(EpisodeOrderReviewRow $row, int $card, int $index): array
    {
        $panel = $row->reaches($card, new DateFormatter())[$index];

        return [$panel->state, $panel->action];
    }

    /** @param list<EpisodeOrderReach> $panels */
    private static function named(array $panels, string $name): EpisodeOrderReach
    {
        $panel = array_find($panels, static fn(EpisodeOrderReach $one): bool => $one->name === $name);
        self::assertNotNull($panel, $name);

        return $panel;
    }

    private static function dvd(?EpisodeOrderScore $score = null): EpisodeOrderLine
    {
        return self::line('DVD', 'dvd:5eb730', $score ?? new EpisodeOrderScore(10, 0, 0, 0, null), best: true);
    }

    private static function aired(bool $best = false): EpisodeOrderLine
    {
        return self::line('Aired', 'aired:', new EpisodeOrderScore(7, 3, 0, 0, null), best: $best);
    }

    private static function tvdb(?EpisodeOrderScore $score = null): EpisodeOrderLine
    {
        return new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 10], $score ?? new EpisodeOrderScore(10, 0, 0, 0, null), true);
    }

    private static function line(string $label, string $value, ?EpisodeOrderScore $score, bool $best = false): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', $label, $value, [1 => 10], $score, false, best: $best);
    }

    private static function tabularr(int $line, string $state = ''): EpisodeOrderUser
    {
        return new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $line, $state);
    }

    private static function sonarr(int $line): EpisodeOrderUser
    {
        return new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', $line);
    }

    /** @param list<int|null> $lists */
    private static function plex(int $line, array $lists, string $state = '', bool $listsRead = true, bool $readsNfo = false): EpisodeOrderUser
    {
        return (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', $line, $state))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', $lists, $listsRead, $readsNfo);
    }

    private static function jellyfin(int $line): EpisodeOrderUser
    {
        return (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series.', $line))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin');
    }

    /**
     * @param list<EpisodeOrderLine> $lines
     * @param list<EpisodeOrderUser> $usedBy
     * @param list<EpisodeServerShows> $servers
     */
    private static function row(array $lines, array $usedBy = [], array $servers = [], string $managedBy = ''): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Dark',
            2017,
            '/tv/Dark',
            'ended',
            EpisodeOrderGroup::Needs,
            [1 => 10],
            $lines,
            '',
            '',
            '',
            false,
            true,
            tmdbService: 'themoviedb',
            tmdbId: '1396',
            servers: $servers,
            managedBy: $managedBy,
            tvdbUrl: 'https://thetvdb.com/series/dark',
            tvdbId: '121361',
            usedBy: $usedBy,
        );
    }
}
