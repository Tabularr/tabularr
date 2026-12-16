<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;

/**
 * The Episode Matching cards the guards of the card's law check, and the one answer to whether a
 * panel's button acts for the card's order alone, which `EpisodeOrderCardRulesTest` asks of each
 * panel and `EpisodeOrderCardDrawnTest` of each drawn button.
 */
final class EpisodeOrderCards
{
    /**
     * Whether the panel's button acts for the card's order alone, asked of every action by name with
     * no default, so a new action fails here until it says why it acts for the card's order. Set in
     * Tabularr stands only where Tabularr does not number the series by the card's order yet. A Set
     * opens on the card's own order for a server that does not show it yet. Write .plexmatch Files is
     * written only where every Plex server shows the card's order. The rename and Open in Sonarr stand
     * only under the order Tabularr or Sonarr numbers the series by. Open on TMDB or TVDB opens the
     * card's order on its site. Fetch Other Orders stands only on an order Tabularr has not counted
     * yet, and Refresh in Plex only on a TMDB order of a Plex server that has not listed TMDB's
     * orders and does not show the card's order. A panel with no action carries no button.
     */
    public static function actsOnTheCardsOrder(EpisodeOrderReviewRow $row, int $card, EpisodeOrderReach $panel): bool
    {
        $line = $row->lines[$card];
        $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey !== '' && $user->connectionKey === $panel->connection);
        $tabularr = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $manager = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === '' && $user->logo !== EpisodeOrderUser::TABULARR);
        $plex = array_filter($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        $notShown = $server !== null && ($server->line !== $card || $server->state === EpisodeOrderUser::FAILED);

        return match ($panel->action) {
            null                                    => true,
            EpisodeOrderPanelAction::UseOrder       => $panel->place === EpisodeOrderReach::TABULARR && ($tabularr?->line !== $card || $tabularr->state === EpisodeOrderUser::FAILED),
            EpisodeOrderPanelAction::SetInPlex      => $notShown && $panel->wish !== ''
                && in_array($panel->wish, array_filter([$line->plexWish($row->isTvdb($line) ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb), $server->wishes[$card] ?? '']), true),
            EpisodeOrderPanelAction::WritePlexmatch => $panel->off !== '' || ($plex !== [] && array_all($plex, static fn(EpisodeOrderUser $user): bool => $user->line === $card)),
            EpisodeOrderPanelAction::CorrectOnSite  => $panel->url === self::siteOf($row, $card),
            EpisodeOrderPanelAction::Rename         => $panel->off !== '' || $tabularr?->line === $card,
            EpisodeOrderPanelAction::FetchOrders    => $line->score === null,
            EpisodeOrderPanelAction::OpenInManager  => $manager?->line === $card && $panel->url === $manager->url,
            EpisodeOrderPanelAction::RefreshInPlex  => $server?->kind === EpisodeOrderUser::SHOW_ORDER && !$server->listsRead && $notShown && !$row->isTvdb($line),
        };
    }

    /** The page on its provider's site where the card's order is corrected. */
    private static function siteOf(EpisodeOrderReviewRow $row, int $card): string
    {
        $line = $row->lines[$card];
        $group = explode(':', $line->value, 2)[1] ?? '';
        $series = 'https://www.themoviedb.org/tv/' . rawurlencode($row->tmdbId);

        return match (true) {
            $row->isTvdb($line)                                => $row->tvdbUrl,
            $line->value === EpisodeOrderReviewRow::TMDB_AIRED => $series . '/seasons',
            $group !== ''                                      => $series . '/episode_group/' . rawurlencode($group),
            default                                            => $row->episodeGroupsUrl(),
        };
    }

    /**
     * Cards of one series with each app on one order or another.
     *
     * @return iterable<string, EpisodeOrderReviewRow>
     */
    public static function cards(): iterable
    {
        $lines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 30], new EpisodeOrderScore(30, 0, 0, 0, null), false, best: true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(23, 4, 2, 1, null), false),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(19, 7, 0, 4, null), true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 29], new EpisodeOrderScore(29, 0, 0, 1, null), true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Absolute', 'absolute:', [1 => 30], null, false),
        ];
        // A copy of one episode's file named for another episode sends that episode to review on every
        // order, and each media server counts the copy as not known, as a series with copies shows them.
        $copyLines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 30], new EpisodeOrderScore(29, 0, 1, 0, null), false, best: true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(22, 4, 3, 1, null), false),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(18, 7, 1, 4, null), true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 29], new EpisodeOrderScore(28, 0, 1, 1, null), true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Absolute', 'absolute:', [1 => 30], null, false),
        ];
        $wishes = [0 => 'order:dvd', 1 => 'order:aired', 4 => 'order:absolute'];
        $servers = [
            'right'   => [new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin'), new EpisodeServerShows(8, 'Attic', 'emby', 30, 0, 0, false, 'Emby')],
            'wrong'   => [new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 6, 3, true, 'Plex', notHeld: 5), new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin', unknown: 11), new EpisodeServerShows(8, 'Attic', 'emby', 30, 13, 0, false, 'Emby', specials: 17)],
            'unread'  => [],
            'copies'  => [new EpisodeServerShows(2, 'Plex Main', 'plex', 31, 0, 0, true, 'Plex', unknown: 1), new EpisodeServerShows(7, 'Den', 'jellyfin', 31, 0, 0, false, 'Jellyfin', unknown: 1), new EpisodeServerShows(8, 'Attic', 'emby', 31, 0, 0, false, 'Emby', unknown: 1)],
        ];
        foreach ($servers as $shows => $held) {
            foreach ([0, 1, 2, 4] as $tabularr) {
                foreach ([0, 1, 2, 3, null] as $plex) {
                    foreach ([0, 1, 3] as $display) {
                        foreach ([0, 12] as $toRename) {
                            $users = [
                                new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $tabularr),
                                new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', 2, typeLabel: 'Sonarr', url: 'http://sonarr.local/series/dark', opens: 'Sonarr', connectionName: 'Sonarr 4K'),
                                (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', $plex))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0, 1, 2, 3, 4], $shows !== 'unread', connectionKey: 'plex_main'),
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
                                    $shows === 'copies' ? $copyLines : $lines,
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
                                    toChoose: $managedBy === '' ? [5, 6] : [],
                                );
                            }
                        }
                    }
                }
            }
        }
    }
}
