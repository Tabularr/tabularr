<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The guard of the rules for the panels under an Episode Matching card's season table,
 * which METADATA_PROVIDERS.md "The rules of an Episode Matching card" states: a panel is about its
 * card's order only, so it never names another order and never carries a button that sets or writes
 * another order, and it never repeats a count the season table or the warning above it shows. Set
 * Episode Order opens only to change an order, so no panel, cell, or line of a warning opens it on
 * the order a server already shows, and a server's count opens the dialog of the files it shows wrong instead.
 *
 * It draws the panels of every order of many cards, with Tabularr, Sonarr, Plex, Jellyfin, and Emby
 * each on one order or another, servers that show files wrong, not matched, missing, and not known, a Sonarr that
 * names files otherwise, a rename the task would stop, and orders of TMDB and TheTVDB, and checks each panel against its card. The
 * counts are chosen apart from each other, so a count a panel says is one the table shows only when
 * the panel repeats it.
 */
final class EpisodeOrderCardRulesTest extends TestCase
{
    /** A date the panel of a TVDB order Plex uses names, which holds digits that count nothing. */
    private const string DATE = '~\b(?:January|February|March|April|May|June|July|August|September|October|November|December) \d{1,2}, \d{4}\b~';

    public function testNoPanelNamesAnotherOrderCarriesItsButtonOrRepeatsACountTheCardShows(): void
    {
        $dates = new DateFormatter();
        $checked = 0;
        foreach (self::cards() as $label => $row) {
            $shown = self::countsShown($row);
            foreach (array_keys($row->lines) as $card) {
                foreach ($row->reaches($card, $dates) as $panel) {
                    $where = $panel->name . ' on ' . $row->lines[$card]->name() . ' of ' . $label;
                    $words = self::words($panel);
                    foreach ($row->lines as $index => $line) {
                        if ($index !== $card) {
                            self::assertStringNotContainsString($line->name(), $words, $where . ' names another order.');
                        }
                    }
                    self::assertTrue(self::actsOnTheCardsOrder($row, $card, $panel), $where . ' carries a button for another order: ' . ($panel->action->value ?? '') . ' ' . $panel->wish);
                    $repeated = array_values(array_intersect(self::countsIn($words), $shown));
                    self::assertSame([], $repeated, $where . ' repeats a count the card shows: "' . $words . '"');
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(500, $checked);
    }

    /**
     * Set Episode Order opens only to change an order: no panel of any order, no cell of the season
     * table, and no server's line in the warning above it opens the dialog on the order a server
     * already shows, and each server's count of files it shows wrong, not matched, missing, or not known opens
     * the dialog of the files that server shows wrong.
     */
    public function testNothingOnACardOpensSetEpisodeOrderOnTheOrderAServerAlreadyShows(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $shownWrong = 0;
        foreach (self::cards() as $label => $row) {
            if (!str_starts_with($label, 'wrong') || $row->managedBy === 'Sonarr') {
                continue;
            }
            foreach ([null, ...array_keys($row->lines)] as $card) {
                $html = $renderer->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $card === null ? '' : $row->cardOrderOf($card)]);
                $where = ($card === null ? 'the closed card' : $row->lines[$card]->name()) . ' of ' . $label;
                self::assertStringNotContainsString('data-set-order-wish="now"', $html, $where . ' opens Set Episode Order on the order a server shows now.');
                preg_match_all('~<button[^>]*data-action="set-episode-order\.open-dialog"[^>]*>~', $html, $opens);
                foreach ($opens[0] as $button) {
                    preg_match('~data-set-order-connection="([^"]*)"~', $button, $connection);
                    $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey === ($connection[1] ?? ''));
                    self::assertNotNull($card, $where . ' opens Set Episode Order with no order chosen: ' . $button);
                    self::assertNotSame($card, $server?->line, $where . ' opens Set Episode Order on the order ' . ($server->name ?? 'a server') . ' already shows: ' . $button);
                }
                $shownWrong += substr_count($html, '/server-shows-wrong?connection=');
            }
        }
        self::assertGreaterThan(100, $shownWrong, 'A count of a server that shows files wrong opens the dialog of those files.');
    }

    /**
     * Whether the panel's button acts on the card's order alone: a Set opens on the card's own order
     * for a server that does not show it yet, the rename and Open in Sonarr
     * stand only under the order Tabularr or Sonarr numbers the series by, and the hints are written
     * only where every Plex server shows the card's order.
     */
    private static function actsOnTheCardsOrder(EpisodeOrderReviewRow $row, int $card, EpisodeOrderReach $panel): bool
    {
        $line = $row->lines[$card];
        $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey !== '' && $user->connectionKey === $panel->connection);
        $tabularr = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $manager = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === '' && $user->logo !== EpisodeOrderUser::TABULARR);
        $plex = array_filter($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);

        return match ($panel->action) {
            EpisodeOrderPanelAction::SetInPlex => $server?->line !== $card
                && in_array($panel->wish, array_filter([$line->plexWish($row->isTvdb($line) ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb), $server->wishes[$card] ?? '']), true),
            EpisodeOrderPanelAction::Rename          => $panel->off !== '' || $tabularr?->line === $card,
            EpisodeOrderPanelAction::OpenInManager   => $manager?->line === $card,
            EpisodeOrderPanelAction::WritePlexmatch  => $panel->off !== '' || ($plex !== [] && array_all($plex, static fn(EpisodeOrderUser $user): bool => $user->line === $card)),
            default                                => true,
        };
    }

    /**
     * Every count the card shows, as the season table's cells, their tooltips, and the warning above
     * the table give them: each order's files at their number and its total, the files on disk, each
     * server's counts, and the files named otherwise than Sonarr has them.
     *
     * @return list<string>
     */
    private static function countsShown(EpisodeOrderReviewRow $row): array
    {
        $texts = [];
        foreach ($row->seasonTable()['rows'] as $line) {
            $texts[] = $line['fit'];
            foreach ([$line['plexShows'], ...$line['displayShows']] as $cell) {
                array_push($texts, ...($cell['values'] ?? []));
            }
        }
        foreach ($row->servers as $server) {
            $texts[] = $server->sentence();
        }
        $texts[] = $row->toRename > 0 ? (string) $row->toRename : '';

        return array_values(array_unique(self::countsIn(implode(' ', $texts))));
    }

    /** @return list<string> */
    private static function countsIn(string $text): array
    {
        preg_match_all('~\d[\d,]*~', (string) preg_replace(self::DATE, '', $text), $found);

        return array_map(static fn(string $count): string => str_replace(',', '', $count), $found[0]);
    }

    /** Every word a panel shows or says on hover. */
    private static function words(EpisodeOrderReach $panel): string
    {
        return str_replace("\u{a0}", ' ', implode(' ', [$panel->why, $panel->warn, $panel->off, $panel->instruction, $panel->stateWords(), $panel->linkLabel]));
    }

    /**
     * Cards of one series with each app on one order or another.
     *
     * @return iterable<string, EpisodeOrderReviewRow>
     */
    private static function cards(): iterable
    {
        $lines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 30], new EpisodeOrderScore(30, 0, 0, 0, null), false, best: true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(23, 4, 2, 1, null), false),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(19, 7, 0, 4, null), true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 29], new EpisodeOrderScore(29, 0, 0, 1, null), true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Absolute', 'absolute:', [1 => 30], null, false),
        ];
        $wishes = [0 => 'order:dvd', 1 => 'order:aired', 4 => 'order:absolute'];
        $servers = [
            'right'   => [new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin'), new EpisodeServerShows(8, 'Attic', 'emby', 30, 0, 0, false, 'Emby')],
            'wrong'   => [new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 6, 3, true, 'Plex', notHeld: 5), new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin', unknown: 11), new EpisodeServerShows(8, 'Attic', 'emby', 30, 13, 0, false, 'Emby', specials: 17)],
            'unread'  => [],
        ];
        foreach ($servers as $shows => $held) {
            foreach ([0, 1, 2, 4] as $tabularr) {
                foreach ([0, 1, 2, 3, null] as $plex) {
                    foreach ([0, 1, 3] as $display) {
                        foreach ([0, 12] as $toRename) {
                            $users = [
                                new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $tabularr),
                                new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', 2, typeLabel: 'Sonarr', url: 'http://sonarr.local/series/dark', opens: 'Sonarr', connectionName: 'Sonarr 4K'),
                                (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', $plex))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0, 1, 2, 3, 4], true, connectionKey: 'plex_main'),
                                (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', $display))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 1, 4], true, wishes: $wishes, connectionKey: 'jellyfin_den'),
                                (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', $display))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0, 1, 4], true, wishes: $wishes, connectionKey: 'emby_attic'),
                            ];
                            foreach (['', 'Sonarr', 'stop'] as $managedBy) {
                                yield "{$shows}, Tabularr {$tabularr}, Plex " . ($plex ?? 'on no listed order') . ", Jellyfin and Emby {$display}, {$toRename} named otherwise, managed by '{$managedBy}'" => new EpisodeOrderReviewRow(
                                    1,
                                    'Dark',
                                    2017,
                                    '/tv/Dark',
                                    'ended',
                                    EpisodeOrderGroup::Needs,
                                    [1 => 30],
                                    $lines,
                                    '',
                                    '',
                                    '',
                                    true,
                                    tmdbService: 'themoviedb',
                                    tmdbId: '1396',
                                    servers: $held,
                                    managedBy: $managedBy === 'stop' ? '' : $managedBy,
                                    tvdbUrl: 'https://thetvdb.com/series/dark',
                                    tvdbId: '121361',
                                    usedBy: $users,
                                    toRename: $managedBy === 'Sonarr' ? $toRename : 0,
                                    renameStop: $managedBy === 'stop' ? 'Two files would both be S01E09 in this order.' : '',
                                );
                            }
                        }
                    }
                }
            }
        }
    }
}
