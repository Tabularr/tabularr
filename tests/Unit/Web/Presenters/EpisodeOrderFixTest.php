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
use App\Web\Presenters\EpisodeServerShows;
use PHPUnit\Framework\TestCase;

/**
 * EPISODE-MATCHING-WRONG-FILE-DIALOG item 1: Set Episode Order, opened on the order a media server
 * shows a series in now, says at its top what fixes the files the server shows as the wrong
 * episode. It is an order the server lists in which every file is at its own number, the one the
 * card's panel of that server offers Set on, or, where the server lists none, that no order fixes
 * them there and what a person can do in the server instead. Plex, Jellyfin, and Emby all get it.
 */
final class EpisodeOrderFixTest extends TestCase
{
    public function testAnOrderTheServerListsWithEveryFileAtItsNumberFixesThem(): void
    {
        $row = self::row([self::tabularr(1), self::plex(1, [0, 1])]);

        $fix = EpisodeOrderFix::of($row, 'plex_main', 3, new DateFormatter());

        self::assertNotNull($fix);
        self::assertSame('TMDB DVD', $fix->order);
        self::assertSame(self::dvd()->plexWish(ExternalIdScheme::Tmdb), $fix->wish);
        self::assertNotSame('', $fix->wish, 'The button chooses the order the card\'s Set in Plex would.');
        self::assertSame('Set in Plex…', $fix->setLabel);
        self::assertSame([' has every file at its own episode number, and Plex Main lists it for this series, so in it Plex Main shows those files as the right episode.'], $fix->sentences);
        self::assertSame(' has every file at its own episode number, and Plex Main lists it for this series, so in it Plex Main shows that file as the right episode.', EpisodeOrderFix::of($row, 'plex_main', 1, new DateFormatter())?->sentences[0]);
    }

    public function testWherePlexListsNoSuchOrderItOffersTheHintsOrSaysWhatToDoInPlex(): void
    {
        $fix = EpisodeOrderFix::of(self::row([self::tabularr(1), self::plex(1, [1])]), 'plex_main', 3, new DateFormatter());

        self::assertNotNull($fix);
        self::assertSame(['', '', true], [$fix->order, $fix->wish, $fix->writesHints]);
        self::assertSame([
            'No order Plex Main lists for this series has every file at its own episode number, so no order fixes those files in Plex.',
            'Write .plexmatch Files writes a .plexmatch file into the series\' folder that tells Plex the episode of each of those files, and Plex reads it at its next scan of the folder.',
        ], $fix->sentences);

        $nfo = EpisodeOrderFix::of(self::row([self::tabularr(1), self::plex(1, [1], readsNfo: true)]), 'plex_main', 3, new DateFormatter());
        self::assertFalse($nfo?->writesHints, 'A library that reads NFO files gets no hints.');
        self::assertSame([
            'No order Plex Main lists for this series has every file at its own episode number, so no order fixes those files in Plex.',
            'Where Plex matched the series to the wrong show, Fix Match on the series in Plex matches it again.',
            'A file shows right in Plex once its name holds the number its episode has in the order Plex Main shows, and Rename Files to Episode Order on the series\' card renames the files to the numbers of the order Tabularr uses.',
        ], $nfo->sentences);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG: where the order Plex shows has every file at its own number
     * and Plex still shows files wrong, Plex lists those episodes at other numbers than the provider,
     * as with A Million Little Things, so no order is offered even where Tabularr counts another as
     * fitting, and the hints for exactly those files are.
     */
    public function testWhereTheOrderShownFitsAndPlexShowsFilesWrongOnlyTheHintsFixThem(): void
    {
        $fix = EpisodeOrderFix::of(self::row([self::tabularr(0), self::plex(0, [0, 1])]), 'plex_main', 2, new DateFormatter());

        self::assertSame(['', true], [$fix?->order, $fix?->writesHints]);
        self::assertSame([
            'Every file has its own episode number in the order Plex Main shows, but Plex Main lists the episodes of those files at other numbers, so no order Plex Main lists fixes them.',
            'Write .plexmatch Files writes a .plexmatch file into the series\' folder that tells Plex the episode of each of those files, and Plex reads it at its next scan of the folder.',
        ], $fix?->sentences);
    }

    public function testJellyfinAndEmbyGetTheirOwnSetAndTheirOwnWords(): void
    {
        foreach (['Jellyfin', 'Emby'] as $type) {
            $listed = EpisodeOrderFix::of(self::row([self::tabularr(1), self::display($type, 1, [0, 1], [0 => 'order:dvd', 1 => 'library'])]), 'display_1', 2, new DateFormatter());
            self::assertSame(['TMDB DVD', 'order:dvd', 'Set in ' . $type . '…'], [$listed?->order, $listed?->wish, $listed?->setLabel], $type);

            $none = EpisodeOrderFix::of(self::row([self::tabularr(1), self::display($type, 1, [1], [1 => 'library'])]), 'display_1', 2, new DateFormatter());
            self::assertSame([
                'No order ' . $type . ' Den lists for this series has every file at its own episode number, so no order fixes those files in ' . $type . '.',
                'A file shows right in ' . $type . ' once its name holds the number its episode has in the order ' . $type . ' Den shows, and Rename Files to Episode Order on the series\' card renames the files to the numbers of the order Tabularr uses.',
            ], $none?->sentences, $type . ' has no Fix Match, so only the rename is said.');
        }
    }

    /** A server the row lacks has no fix. */
    public function testAServerTheRowLacksHasNone(): void
    {
        self::assertNull(EpisodeOrderFix::of(self::row([self::tabularr(0), self::plex(0, [0, 1])]), 'another', 1, new DateFormatter()));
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
