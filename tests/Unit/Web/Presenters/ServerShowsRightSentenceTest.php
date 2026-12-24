<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\ServerShowsRightSentence;
use PHPUnit\Framework\TestCase;

/**
 * The sentence under the dialog of the files a media server shows wrong, which says what has the
 * server show them as the right episode: an order the server lists in which every file is at its own
 * number, the one the card's panel of that server offers Set on, and where the server lists none,
 * the Tabularr task that does, or the step in the server. Plex, Jellyfin, and Emby all get it.
 */
final class ServerShowsRightSentenceTest extends TestCase
{
    public function testAnOrderTheServerListsWithEveryFileAtItsNumberIsNamed(): void
    {
        self::assertSame('Setting TMDB DVD in Plex shows these files as the right episode.', ServerShowsRightSentence::of(self::row([self::tabularr(1), self::plex(1, [0, 1])]), 'plex_main', new DateFormatter()));
    }

    public function testWherePlexListsNoSuchOrderItNamesTheHintsOrWhatToDoInPlex(): void
    {
        self::assertSame('Write .plexmatch Files writes a .plexmatch file that tells Plex the episode of each of these files.', ServerShowsRightSentence::of(self::row([self::tabularr(1), self::plex(1, [1])]), 'plex_main', new DateFormatter()));
        self::assertSame(
            NameMark::fromStars('*Rename Files to Episode Order* renames these files to the episode numbers of the order Tabularr uses, so Plex shows them right. If Plex matched the series to the wrong show, choose Fix Match on the series in Plex.'),
            ServerShowsRightSentence::of(self::row([self::tabularr(1), self::plex(1, [1], readsNfo: true)]), 'plex_main', new DateFormatter()),
            'A library that reads NFO files gets no hints, and the rename puts the files right.',
        );
    }

    /**
     * Where the order Plex shows has every file at its own number and Plex still shows files wrong,
     * Plex lists those episodes at other numbers than the provider, as with A Million Little Things,
     * so no order is named even where Tabularr counts another as having every file at its number,
     * and the hints for exactly those files are.
     */
    public function testWhereTheOrderShownHasEveryFileAtItsNumberOnlyTheHintsAreNamed(): void
    {
        self::assertSame('Write .plexmatch Files writes a .plexmatch file that tells Plex the episode of each of these files.', ServerShowsRightSentence::of(self::row([self::tabularr(0), self::plex(0, [0, 1])]), 'plex_main', new DateFormatter()));
    }

    public function testJellyfinAndEmbyGetTheirOwnWords(): void
    {
        foreach (['Jellyfin', 'Emby'] as $type) {
            $listed = ServerShowsRightSentence::of(self::row([self::tabularr(1), self::display($type, 1, [0, 1], [0 => 'order:dvd', 1 => 'library'])]), 'display_1', new DateFormatter());
            self::assertSame('Setting TMDB DVD in ' . $type . ' shows these files as the right episode.', $listed, $type);

            $none = ServerShowsRightSentence::of(self::row([self::tabularr(1), self::display($type, 1, [1], [1 => 'library'])]), 'display_1', new DateFormatter());
            self::assertSame(NameMark::fromStars('*Rename Files to Episode Order* renames these files to the episode numbers of the order Tabularr uses, so ') . $type . ' shows them right.', $none, $type);

            $shownRight = ServerShowsRightSentence::of(self::row([self::tabularr(0), self::display($type, 0, [0, 1], [0 => 'library', 1 => 'order:aired'])]), 'display_1', new DateFormatter());
            self::assertSame([
                'Jellyfin' => "Refresh the series' metadata in Jellyfin, and choose to replace all of it.",
                // A refresh in Emby looks each episode up by the wrong ID it holds, so the two files stayed wrong (lab guest 1782, 2026-12-23).
                'Emby'     => 'Choose Identify on the series in Emby, and choose the same series again, so Emby matches its episodes anew.',
            ][$type], $shownRight, 'Where the order shown has every file at its number, the server matches its episodes again.');
        }
    }

    /**
     * A server finds a file named by its air date by that date and not by its number, so no order is said to
     * put it right. Two episodes of one day are one episode there in every order (lab guest 1346, 2026-12-15,
     * Frasier S11E23 and S11E24, still wrong after Set TVDB Aired). The hints and the rename give the file its number.
     */
    public function testNoOrderIsSaidToPutAFileNamedByItsAirDateRight(): void
    {
        $of = static fn(EpisodeOrderUser $plex): string => ServerShowsRightSentence::of(self::row([self::tabularr(1), $plex]), 'plex_main', new DateFormatter(), byAirDate: true);

        self::assertSame('Write .plexmatch Files writes a .plexmatch file that tells Plex the episode of each of these files.', $of(self::plex(1, [0, 1])));
        self::assertSame(NameMark::fromStars('*Rename Files to Episode Order* renames these files to the episode numbers of the order Tabularr uses, so Plex shows them right.'), $of(self::plex(1, [0, 1], readsNfo: true)));
    }

    /**
     * The rename gives the files the numbers of the order Tabularr uses, so it is named only where the
     * order the server shows numbers their episodes alike. Tabularr used TMDB's aired order of Firefly
     * and Emby TVDB's, and three of the renamed files still stood at other episodes in Emby.
     */
    public function testTheRenameIsNamedOnlyWhereTheServersOrderNumbersTheFilesAlike(): void
    {
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 10], new EpisodeOrderScore(7, 3, 0, 0, null), true);
        $row = new EpisodeOrderReviewRow(1, 'Some Show', 2020, '/tv/Some Show', 'ended', EpisodeOrderGroup::Needs, [1 => 10], [self::aired(), $tvdb], '', '', '', true, tmdbService: 'themoviedb', tmdbId: '7', usedBy: [self::tabularr(0), self::display('Emby', 1, [1], [1 => 'library'])]);
        $asked = [];
        $says = static function (?bool $alike) use ($row, &$asked): string {
            return ServerShowsRightSentence::of($row, 'display_1', new DateFormatter(), numberedAlike: $alike === null ? null : static function (EpisodeOrderLine $used, EpisodeOrderLine $shown) use ($alike, &$asked): bool {
                $asked[] = [$used->service, $shown->service];

                return $alike;
            });
        };

        self::assertStringContainsString('so Emby shows them right.', $says(true));
        self::assertSame([['themoviedb', 'thetvdb']], $asked);
        self::assertSame($says(false), $says(null), 'What nothing can tell is not promised.');
        self::assertStringContainsString('lists for this series has every file at its own episode number.', $says(false));
    }

    /** A server the row lacks gets no sentence. */
    public function testAServerTheRowLacksGetsNone(): void
    {
        self::assertSame('', ServerShowsRightSentence::of(self::row([self::tabularr(0), self::plex(0, [0, 1])]), 'another', new DateFormatter()));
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
            true,
            tmdbService: 'themoviedb',
            tmdbId: '1396',
            servers: [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')],
            usedBy: $usedBy,
        );
    }
}
