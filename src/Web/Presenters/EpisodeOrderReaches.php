<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\Plexmatch\PlexmatchFacts;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchRule;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The panels under an Episode Matching card's season table once a person clicked an order's name:
 * one for each place that order has to reach, in this order: Tabularr, each Plex server, each
 * Jellyfin and Emby server, so the media servers stand together, .plexmatch Files where Plex shows
 * the series, the files on disk, and the provider the order comes from. A server's panel also says what the server shows of the series
 * now, because nothing about the series stands outside the panels. Each panel reads only what the
 * row holds, so drawing them asks nothing more of the database or of a server.
 */
final class EpisodeOrderReaches
{
    /** The values of TheTVDB's Aired order on a line, which the decider counts for a series that ended. */
    private const string AIRED = 'aired:';

    /**
     * The panels of the order on the row's line `$card`, or none when the row has no such line.
     *
     * @param string|null $today The configured zone's today, which says whether Plex still offers TVDB's orders, or null for today.
     * @return list<EpisodeOrderReach>
     */
    public static function of(EpisodeOrderReviewRow $row, int $card, DateFormatter $dates, ?string $today = null): array
    {
        $line = $row->lines[$card] ?? null;
        if ($line === null) {
            return [];
        }
        $tvdb = $row->isTvdb($line);
        $panels = [self::tabularr($row, $card)];
        $plex = array_values(array_filter(self::servers($row), static fn(EpisodeOrderUser $server): bool => $server->kind === EpisodeOrderUser::SHOW_ORDER));
        foreach ($plex as $server) {
            $panels[] = self::plex($row, $server, $line, $card, $tvdb, $dates, $today);
        }
        foreach (self::servers($row) as $server) {
            if ($server->kind !== EpisodeOrderUser::SHOW_ORDER) {
                $panels[] = self::displayOrder($row, $server, $line, $card);
            }
        }
        if ($plex !== []) {
            $panels[] = self::plexmatch($row, $card, $dates, $today);
        }
        $panels[] = self::files($row, $card);
        $panels[] = self::provider($row, $line, $tvdb);

        return $panels;
    }

    /**
     * The tip that stands once before the first card of a page and says to click an order's name,
     * which names the places the panels of the page's cards stand for: Tabularr, the type of each
     * media server that holds one of the series, such as Plex or Jellyfin, the files, and the
     * provider of each order a card lists. A page on which no media server holds a series names
     * none, so the tip never names Plex when Plex holds none of them.
     *
     * @param list<EpisodeOrderReviewRow> $rows the series of the page
     */
    public static function hint(array $rows): string
    {
        $servers = [];
        $providers = [];
        foreach ($rows as $row) {
            array_push(
                $servers,
                ...array_map(static fn(EpisodeOrderUser $server): string => $server->typeLabel !== '' ? $server->typeLabel : $server->name, self::servers($row)),
                ...array_map(static fn(EpisodeServerShows $server): string => $server->typeLabel, $row->servers),
            );
            array_push($providers, ...array_map(static fn(EpisodeOrderLine $line): string => $line->provider, $row->lines));
        }
        $places = array_values(array_unique(array_filter(['Tabularr', ...$servers, 'your files', ...$providers], static fn(string $place): bool => $place !== '')));

        return 'Click an order\'s name on a card to see what it would do in ' . ListWords::joined($places) . '.';
    }

    /**
     * What the decider would be told of the series, from what Tabularr stored of its Plex servers:
     * how many hold it, whether one reads NFO files, which order they show it in and whether that
     * order fits, and whether an order they list fits. The .plexmatch panel offers its button only
     * where {@see PlexmatchRule} plans a file for these facts. A TVDB order Plex lists counts as
     * one that fits only before {@see EpisodeOrderLine::OFFERED_UNTIL_DAY}, as the decider counts it,
     * because from that day on Tabularr sets none of them in Plex.
     *
     * @param string $today The day the card is drawn on, as `YYYY-MM-DD`.
     */
    public static function plexmatchFacts(EpisodeOrderReviewRow $row, string $today): PlexmatchFacts
    {
        $plex = array_values(array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER));
        $current = $plex[0]->line ?? null;
        $line = $current === null ? null : $row->lines[$current] ?? null;
        $tvdb = $line !== null && $row->isTvdb($line);
        $fits = static fn(?EpisodeOrderLine $one): ?bool => match (true) {
            $one === null => null,
            $row->isTvdb($one) => $row->status === 'ended' && $one->value === self::AIRED && $one->score !== null && $one->fitsEvery(),
            $one->score === null => null,
            default => $one->fitsEvery(),
        };
        $currentFits = $fits($line);
        $fittingListed = '';
        $unread = $currentFits === null;
        foreach ($plex as $server) {
            foreach ($server->lists as $listed) {
                $one = $listed === null ? null : $row->lines[$listed] ?? null;
                $listedFits = $one !== null && $row->isTvdb($one) && $today >= EpisodeOrderLine::OFFERED_UNTIL_DAY ? false : $fits($one);
                if ($listedFits === true && $fittingListed === '' && $one !== null) {
                    $fittingListed = $one->name();
                }
                $unread = $unread || $listedFits === null;
            }
        }

        return new PlexmatchFacts(
            count($plex),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->readsNfo),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $current),
            $currentFits,
            $line?->name() ?? '',
            $fittingListed,
            !$tvdb,
            $unread,
            self::plexShownWrong($row),
        );
    }

    /** How many files the Plex servers that hold the series show as the wrong episode or as no episode. */
    public static function plexShownWrong(EpisodeOrderReviewRow $row): int
    {
        $plex = array_map(static fn(EpisodeOrderUser $user): int => $user->connectionId, array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER));

        return array_sum(array_map(static fn(EpisodeServerShows $shows): int => in_array($shows->connectionId, $plex, true) ? $shows->wrong() : 0, $row->servers));
    }

    /**
     * Tabularr's panel, the same for an order of TMDB and of TheTVDB: Done on the order Tabularr
     * numbers the series by, Working while it fetches the episodes in the order a person set, and
     * otherwise Set in Tabularr, which saves the order as the Episode Order of the series' Metadata
     * Choices.
     */
    private static function tabularr(EpisodeOrderReviewRow $row, int $card): EpisodeOrderReach
    {
        $name = 'Tabularr';
        $user = self::tabularrUser($row);
        if ($user !== null && $user->line === $card) {
            return match ($user->state) {
                EpisodeOrderUser::WAITING => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::WORKING, 'Tabularr fetches the episodes of this series in this order.'),
                EpisodeOrderUser::FAILED  => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::ACTION, $user->why, EpisodeOrderWayAction::UseOrder),
                default                   => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::DONE, self::noCount($row->lines[$card], '') === null ? 'Tabularr numbers this series by this order, which has ' . self::atNumber($row->lines[$card]) . ' at the same episode number' . self::elsewhere($row->lines[$card]) . '.' : 'Tabularr numbers this series by this order.'),
            };
        }
        $no = self::noCount($row->lines[$card], 'what this order would do');
        if ($no !== null) {
            return $no[0] === EpisodeOrderReach::NOT_COUNTED
                ? new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, $no[0], $no[1] . ' Fetch Other Orders counts them.', EpisodeOrderWayAction::FetchOrders)
                : new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, $no[0], $no[1]);
        }

        return new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::ACTION, 'Tabularr would number this series by this order, which has ' . self::atNumber($row->lines[$card]) . ' at the same episode number' . self::elsewhere($row->lines[$card]) . '.', EpisodeOrderWayAction::UseOrder);
    }

    /** The end of Tabularr's sentence that says how many files are at another number, and how many of those are specials, or '' when none is. */
    private static function elsewhere(EpisodeOrderLine $line): string
    {
        $elsewhere = $line->elsewhere();

        return $elsewhere === '' ? '' : ', and ' . $elsewhere;
    }

    /** How many of the files an order has at the same episode number, counted as the season table counts them, such as "7 of the 10 files" or "all 10 files". */
    private static function atNumber(EpisodeOrderLine $line): string
    {
        $total = $line->total();
        $fitting = $line->score?->fitting() ?? 0;

        return match (true) {
            $total === 1 && $fitting === 1 => 'the file',
            $fitting === $total            => 'all ' . CountFormatter::format($total) . ' files',
            default                        => CountFormatter::format($fitting) . ' of the ' . CountFormatter::withNoun($total, 'file', 'files'),
        };
    }

    /**
     * The state and reason of a panel whose order has no counts to advise from, or null for an order
     * that has them: one not counted yet, which Fetch Other Orders counts, and one of a series with
     * only specials on disk, which no order counts, so its total is 0 in every order. `$what` ends
     * the reason, saying what Tabularr cannot tell, such as "what this order would do", and an empty
     * `$what` asks only whether the order has counts.
     *
     * @return array{string, string}|null
     */
    private static function noCount(EpisodeOrderLine $line, string $what): ?array
    {
        return match (true) {
            $line->score === null => [EpisodeOrderReach::NOT_COUNTED, 'Tabularr has not counted your files in this order yet, so it cannot tell ' . $what . '.'],
            $line->total() === 0  => [EpisodeOrderReach::NOT_POSSIBLE, 'Every file of this series on disk is a special, and Tabularr counts no special in an order, so it cannot tell ' . $what . '.'],
            default               => null,
        };
    }

    /** What a media server shows of the series now, the server's own row of the facts, or null for one that holds none of its files. */
    private static function shows(EpisodeOrderReviewRow $row, EpisodeOrderUser $server): ?EpisodeServerShows
    {
        return array_find($row->servers, static fn(EpisodeServerShows $shows): bool => $shows->connectionId === $server->connectionId);
    }

    /**
     * A server's panel with what the server shows of the series now under its state. Where it shows
     * files as the wrong episode, the card makes the sentence a button that opens the server's Set
     * Episode Order on the order it shows the series in now, which marks those files.
     */
    private static function withFact(EpisodeOrderReach $panel, ?EpisodeServerShows $shows): EpisodeOrderReach
    {
        return $shows === null ? $panel : $panel->withFact($shows->name . ' ' . $shows->sentence() . '.', $shows->wrong() > 0);
    }

    /**
     * A Plex server's panel. Set in Plex says what Plex would show in the card's order, counted as
     * the season table counts the order's files, says before its button when that is fewer files
     * than Plex shows right now, and where Plex shows TheTVDB's order and the card's order has
     * every file at its number, says why to set it while Plex still shows every file right. Where
     * Plex has not listed TMDB's orders for the series yet, the panel offers Tabularr's own refresh
     * of the series in Plex.
     */
    private static function plex(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, EpisodeOrderLine $line, int $card, bool $tvdb, DateFormatter $dates, ?string $today): EpisodeOrderReach
    {
        $shows = self::shows($row, $server);
        $panel = static fn(string $state, string $why = '', ?EpisodeOrderWayAction $action = null, string $wish = '', bool $predicts = false, string $after = ''): EpisodeOrderReach => self::withFact(
            new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, $state, $why, $action, $server->logo, $wish, connection: $server->connectionKey, typeLabel: $server->typeLabel !== '' ? $server->typeLabel : 'Plex', predicts: $predicts, after: $after),
            $shows,
        );
        $set = static function (string $failed, string $wish) use ($panel, $server, $line, $shows, $row, $dates, $today, $tvdb): EpisodeOrderReach {
            $no = self::noCount($line, 'what ' . $server->name . ' would show in it');
            if ($no !== null) {
                return $panel($no[0], $no[1]);
            }
            $would = $server->name . ' would show ' . self::atNumber($line) . ' as the right episode.';
            $right = $shows === null ? null : $shows->files - $shows->wrong();
            $fewer = $right !== null && ($line->score?->fitting() ?? 0) < $right;
            $now = $server->line !== null && $row->isTvdb($row->lines[$server->line]) && $line->fitsEvery() && $shows !== null && $shows->wrong() === 0
                ? rtrim(EpisodeOrderLine::tvdbInPlexTooltip($dates, $today), '.') . ', so set this order while Plex still shows every file as the right episode.'
                : '';
            $reach = $failed !== ''
                ? $panel(EpisodeOrderReach::ACTION, $failed, EpisodeOrderWayAction::SetInPlex, $wish)
                : $panel(EpisodeOrderReach::ACTION, $would, EpisodeOrderWayAction::SetInPlex, $wish, $server->connectionKey !== '', $now);

            $warn = implode(' ', array_filter([
                $fewer ? $server->name . ' would show fewer files as the right episode in this order than it shows now.' : '',
                self::hintsOfAnother($row, $line->plexOrderId($tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb)),
            ], static fn(string $part): bool => $part !== ''));

            return $warn !== '' ? $reach->withWarn($warn) : $reach;
        };
        if ($server->line === $card && $server->state === '') {
            if ($shows === null || $shows->wrong() === 0) {
                return $panel(EpisodeOrderReach::DONE);
            }
            $gone = $tvdb && ($today ?? $dates->today()) >= EpisodeOrderLine::OFFERED_UNTIL_DAY ? ', which Plex no longer offers,' : '';
            $other = self::otherFitting($row, $card, static function (int $index, EpisodeOrderLine $one) use ($row, $server, $dates, $today): string {
                $isTvdb = $row->isTvdb($one);
                if ($isTvdb) {
                    return ($today ?? $dates->today()) >= EpisodeOrderLine::OFFERED_UNTIL_DAY ? '' : $one->plexWish(ExternalIdScheme::Tvdb);
                }

                return $server->listsRead && in_array($index, $server->lists, true) ? $one->plexWish(ExternalIdScheme::Tmdb) : '';
            });

            return self::showsWrong($server->name, 'Plex', $gone, $shows, $other, 'Choose Refresh Metadata from the series\' menu in Plex, which reads its episodes again.', $panel);
        }
        if ($server->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::WORKING, $server->line === $card ? 'Tabularr sets this order in ' . $server->typeLabel . '.' : self::beingSet($row, $server));
        }
        $failed = $server->line === $card && $server->state === EpisodeOrderUser::FAILED ? $server->why : '';
        $wish = $line->plexWish($tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb);
        if ($tvdb) {
            return ($today ?? $dates->today()) >= EpisodeOrderLine::OFFERED_UNTIL_DAY || $wish === ''
                ? $panel(EpisodeOrderReach::NOT_POSSIBLE, EpisodeOrderLine::tvdbInPlexTooltip($dates, $today))
                : $set($failed, $wish);
        }
        if (!$server->listsRead) {
            // Tabularr asks Plex for the refresh itself where it knows the server's connection, as Set Episode Order's Refresh in Plex does.
            return $server->connectionKey !== ''
                ? $panel(EpisodeOrderReach::ACTION, 'Plex lists TMDB\'s orders for a series only after it refreshes the series. Refresh in Plex asks Plex to do that, and the next sync of ' . $server->name . ' reads the orders it lists.', EpisodeOrderWayAction::RefreshInPlex)
                : $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Plex lists TMDB\'s orders for a series only after it refreshes the series, so choose Refresh Metadata from the series\' menu in Plex, and the next sync of ' . $server->name . ' reads the orders it lists.');
        }
        if (!in_array($card, $server->lists, true) || $wish === '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not list this order for this series. Choose an order Plex lists to set it in Plex.');
        }

        return $set($failed, $wish);
    }

    /**
     * The sentence that says Set in Plex empties the hints of the `.plexmatch` Tabularr wrote, where
     * they give the files the episodes of another order than the one the Set sets, because Plex
     * keeps those episodes after the order changes. '' where Tabularr's file holds no other order.
     */
    private static function hintsOfAnother(EpisodeOrderReviewRow $row, string $orderId): string
    {
        if ($row->hintsOrder === '' || $row->hintsOrder === $orderId) {
            return '';
        }
        $named = array_find($row->lines, static fn(EpisodeOrderLine $one): bool => !$row->isTvdb($one) && $one->plexOrderId(ExternalIdScheme::Tmdb) === $row->hintsOrder);

        return 'Tabularr wrote a .plexmatch file that gives the files of this series their episodes in ' . ($named?->name() ?? 'another order')
            . ', and Plex keeps those episodes in another order, so Set in Plex empties that file and has Plex scan the series\' folder again.';
    }

    /**
     * Why a media server's panel is busy on an order other than the one Tabularr sets the series to
     * there now, because a second Set on the same server would run against the first.
     */
    private static function beingSet(EpisodeOrderReviewRow $row, EpisodeOrderUser $server): string
    {
        $setting = $server->line === null ? null : $row->lines[$server->line] ?? null;

        return $server->name . ' is being set to show this series in ' . ($setting === null ? 'another order' : $setting->name()) . ', so it can be set to this order once that run ends.';
    }

    /**
     * A Jellyfin or Emby server's panel. Set in Jellyfin or Set in Emby opens Set Episode Order on
     * that server with the card's order chosen, for an order the server lists for the series, which
     * {@see EpisodeOrderUser::$wishes} names, and says what the server would show in it, counted as
     * the season table counts the order's files, because such a server numbers each episode by its
     * file. Such a server offers under Display order only the orders of the provider it reads the
     * series' episodes from, so a server that reads them from the other provider says where that
     * is chosen, and so does a server that already shows the display order the card's order needs,
     * such as Aired for both providers' aired orders, because a Set would change nothing. A TMDB
     * episode group is set only where Jellyfin shows TMDB's one group of its kind, because the
     * Display order names a kind of order and no other answer of the server says which group it shows.
     */
    private static function displayOrder(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, EpisodeOrderLine $line, int $card): EpisodeOrderReach
    {
        $shows = self::shows($row, $server);
        $type = $server->typeLabel !== '' ? $server->typeLabel : $server->name;
        $panel = static fn(string $state, string $why = '', ?EpisodeOrderWayAction $action = null, string $wish = ''): EpisodeOrderReach => self::withFact(
            new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, $state, $why, $action, $server->logo, $wish, connection: $server->connectionKey, typeLabel: $type),
            $shows,
        );
        if ($server->line === $card && $server->state === '') {
            if ($shows === null || $shows->wrong() === 0) {
                return $panel(EpisodeOrderReach::DONE);
            }
            $current = $server->wishes[$card] ?? '';
            $other = self::otherFitting($row, $card, static fn(int $index, EpisodeOrderLine $one): string => ($server->readsFrom === '' || $server->readsFrom === $one->provider) && ($server->wishes[$index] ?? '') !== $current
                ? $server->wishes[$index] ?? ''
                : '');

            return self::showsWrong($server->name, $type, '', $shows, $other, 'Refresh the series\' metadata in ' . $type . ' and choose to replace all of it, which reads its episodes again.', $panel);
        }
        if ($server->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::WORKING, $server->line === $card ? 'Tabularr sets this order in ' . $type . '.' : self::beingSet($row, $server));
        }
        $group = (explode(':', $line->value, 2)[1] ?? '') !== '' && !$row->isTvdb($line);
        if ($server->readsFrom !== '' && $server->readsFrom !== $line->provider) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, $type . ' reads the episodes of this series from ' . $server->readsFrom . ', so its display orders are ' . $server->readsFrom . '\'s. To show it in a ' . $line->provider . ' order, put ' . $line->provider . ' first among the episode metadata downloaders of its library in ' . $type . ', and refresh the series.'
                . ($group ? '' : ' Tabularr can then set this order in ' . $type . '.'));
        }
        $wish = $server->wishes[$card] ?? '';
        // TMDB's and TVDB's aired orders are the one Aired display order, so while the server shows one of them a Set on the other would change nothing.
        if ($wish !== '' && $server->line !== null && $server->line !== $card && ($server->wishes[$server->line] ?? '') === $wish) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, $type . ' already shows this series in the display order this order needs, and in that display order it shows the order of the provider it reads the series\' episodes from. To show it in a ' . $line->provider . ' order, put ' . $line->provider . ' first among the episode metadata downloaders of its library in ' . $type . ', and refresh the series.');
        }
        if ($wish !== '') {
            $no = self::noCount($line, 'what ' . $server->name . ' would show in it');
            if ($no !== null) {
                return $panel($no[0], $no[1]);
            }
            $failed = $server->line === $card && $server->state === EpisodeOrderUser::FAILED ? $server->why : '';
            $right = $shows === null ? null : $shows->files - $shows->wrong();
            $reach = $failed !== ''
                ? $panel(EpisodeOrderReach::ACTION, $failed, EpisodeOrderWayAction::SetInPlex, $wish)
                : $panel(EpisodeOrderReach::ACTION, $server->name . ' would show ' . self::atNumber($line) . ' as the right episode.', EpisodeOrderWayAction::SetInPlex, $wish)->predicting($server->connectionKey !== '');
            // Emby keeps a watched mark on the episode number, and its Absolute order gives the files
            // of a later season the numbers of season one's (lab, 2026-12-07).
            if ($type === 'Emby' && str_starts_with($line->value, 'absolute:') && count(array_filter(array_keys($row->onDisk), static fn(int $season): bool => $season >= 1)) > 1) {
                return $reach->withWarn('Emby keeps a watched mark on the episode number, and in Absolute the files of later seasons take the numbers of season one, so their marks move to other files and Emby hides some of the files as duplicates.');
            }

            return $right !== null && ($line->score?->fitting() ?? 0) < $right
                ? $reach->withWarn($server->name . ' would show fewer files as the right episode in this order than it shows now.')
                : $reach;
        }

        return $panel(EpisodeOrderReach::NOT_POSSIBLE, match (true) {
            !$server->listsRead => 'Tabularr has not read the orders ' . $type . ' offers for this series yet, and the next sync of ' . $server->name . ' reads them.',
            $group && $type === 'Jellyfin' => 'Jellyfin\'s Display order names a kind of order, such as DVD, and shows TMDB\'s group of that kind, so Tabularr sets one of TMDB\'s groups there only when it is the one DVD or Absolute group TMDB has for this series.',
            $group              => $type . '\'s Display order names a kind of order, such as DVD, and not one of TMDB\'s episode groups, and nothing ' . $type . ' answers says which group of the kind it shows, so Tabularr does not set this order in ' . $type . '.',
            default             => $type . ' does not list this order under Display order for this series.',
        });
    }

    /**
     * The first order of the row other than the card's that has every file at its number and that
     * the server can be set to, which `$wishOf` says by giving the order's wish, '' where it cannot,
     * with that wish, or null.
     *
     * @param \Closure(int, EpisodeOrderLine): string $wishOf
     * @return array{EpisodeOrderLine, string}|null
     */
    private static function otherFitting(EpisodeOrderReviewRow $row, int $card, \Closure $wishOf): ?array
    {
        foreach ($row->lines as $index => $one) {
            $wish = $index === $card || !$one->fitsEvery() ? '' : $wishOf($index, $one);
            if ($wish !== '') {
                return [$one, $wish];
            }
        }

        return null;
    }

    /**
     * The panel of a server that shows the series in the card's order and shows some of its files as
     * the wrong episode, which is never Done: it points to another order the server lists that has
     * every file at its number, with that order's Set, or says what a person does in the server.
     *
     * @param string $gone What the sentence says of the order after its name, such as that Plex no longer offers it, '' for nothing.
     * @param array{EpisodeOrderLine, string}|null $other The order to point to and its wish.
     * @param \Closure(string, string=, ?EpisodeOrderWayAction=, string=): EpisodeOrderReach $panel
     */
    private static function showsWrong(string $name, string $type, string $gone, EpisodeServerShows $shows, ?array $other, string $inServer, \Closure $panel): EpisodeOrderReach
    {
        $shown = $name . ' shows this series in this order' . $gone . ' and ' . $shows->sentence() . ' in it';
        if ($other === null) {
            return $panel(EpisodeOrderReach::CHECK, $shown . ', and ' . $name . ' lists no other order that has every file at its number. ' . $inServer);
        }
        [$line, $wish] = $other;

        return $panel(
            EpisodeOrderReach::ACTION,
            $shown . '. ' . $name . ' lists ' . $line->name() . ', which has ' . self::atNumber($line) . ' at the same episode number, so set ' . $line->name() . ' in ' . $type . '.',
            EpisodeOrderWayAction::SetInPlex,
            $wish,
        );
    }

    /**
     * Write .plexmatch Files, offered only where every Plex library shows the series in the card's
     * order, some files have other numbers in it, Tabularr is sure of their episodes, and
     * {@see PlexmatchRule} plans a file, so the button never queues a run that writes nothing.
     *
     * It is also offered where the order has every file at its own number and Plex still shows files
     * of it as the wrong episode, because Plex then lists those episodes at other numbers than the
     * provider does and no order Plex lists places them right. The hints are then for exactly those
     * files, at the numbers Plex lists their episodes at. Where Plex lists another order that has
     * every file at its own number, that order fixes the files rather than hints, so the panel names
     * it and leads to its Set in Plex. Not needed is said only while Plex shows every file right, and
     * an order without counts gets no advice.
     */
    private static function plexmatch(EpisodeOrderReviewRow $row, int $card, DateFormatter $dates, ?string $today): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why, ?EpisodeOrderWayAction $action = null): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::PLEXMATCH, '.plexmatch Files', $state, $why, $action);
        $line = $row->lines[$card];
        $no = self::noCount($line, 'whether Plex needs hints for it');
        if ($no !== null) {
            return $panel($no[0], $no[1]);
        }
        $shownWrong = self::plexShownWrong($row);
        if ($line->fitsEvery() && $shownWrong === 0) {
            return $panel(EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order, so Plex needs no hints for it.');
        }
        $facts = self::plexmatchFacts($row, $today ?? $dates->today());
        if ($line->fitsEvery()) {
            return self::plexmatchShownWrong($row, $card, $facts, $shownWrong, $panel, $dates, $today);
        }
        if ($facts->ordersDiffer) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The Plex libraries that hold this series show it in different orders, and one file cannot hold the numbers of both.');
        }
        $plex = array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        if (array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->orderUnread)) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr has not read the order Plex shows this series in yet, so it cannot tell whether hints would help. Get Latest from Plex reads it.');
        }
        if (array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $card)) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The hints use the order Plex shows the series in, and that is not this order.');
        }
        $refusal = PlexmatchRule::refusal($facts)?->refusal;
        if ($refusal !== null) {
            return match ($refusal) {
                PlexmatchRefusal::AnotherOrderFits => $shownWrong > 0
                    ? self::plexmatchAnotherFits($row, $card, $facts, $dates, $today)
                    : $panel(EpisodeOrderReach::NOT_NEEDED, 'Plex lists an order that has every file at its own episode number, so Tabularr writes no .plexmatch file.'),
                PlexmatchRefusal::OrderFits => $panel(EpisodeOrderReach::NOT_NEEDED, 'Plex lists an order that has every file at its own episode number, so Tabularr writes no .plexmatch file.'),
                PlexmatchRefusal::ReadsNfo => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'A Plex library that holds this series reads NFO files, which a .plexmatch file turns off.'),
                PlexmatchRefusal::NotTmdbOrder => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The hints hold TMDB\'s numbers, and this is not one of TMDB\'s orders.'),
                default => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The files are not counted in every order Plex lists yet, so Tabularr cannot tell whether one of them has every file at its own episode number. Fetch Other Orders counts them.'),
            };
        }
        $score = $line->score;
        $sure = $score === null ? 0 : $score->fitting() + $score->other;
        if ($score === null || $sure === 0 || $score->other === 0) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr is not sure of the episode in any file at another number yet, so the hints would hold nothing. Check the files in Compare Episodes first.');
        }
        $others = array_values(array_unique(array_map(static fn(EpisodeServerShows $server): string => $server->name, array_filter($row->servers, static fn(EpisodeServerShows $server): bool => !$server->readsHints))));
        $why = 'The hints give Plex the episode of ' . ($sure === $line->total() ? ($sure === 1 ? 'the file' : 'each of the ' . CountFormatter::format($sure) . ' files') : CountFormatter::format($sure) . ' of the ' . CountFormatter::format($line->total()) . ' files, the ones Tabularr is sure of') . '.';

        return $panel(EpisodeOrderReach::ACTION, $others === [] ? $why : $why . ' Only Plex reads them.', EpisodeOrderWayAction::WritePlexmatch);
    }

    /**
     * The .plexmatch panel where Plex shows the series in the card's order with files wrong and lists
     * another order that has every file at its own number: the hints are not what fixes the files,
     * that order is, so the panel names it and offers its Set in Plex, on the first Plex server that
     * holds the series. Where Tabularr cannot set that order in Plex, such as one of TVDB's orders
     * once Plex stopped offering them, the panel says so.
     */
    private static function plexmatchAnotherFits(EpisodeOrderReviewRow $row, int $card, PlexmatchFacts $facts, DateFormatter $dates, ?string $today): EpisodeOrderReach
    {
        [$server, $other] = self::plexFitting($row, $card, $dates, $today);
        if ($server === null || $other === null) {
            return new EpisodeOrderReach(EpisodeOrderReach::PLEXMATCH, '.plexmatch Files', EpisodeOrderReach::NOT_POSSIBLE, 'Plex lists ' . $facts->fittingListed . ', which has every file at its own episode number, so Tabularr writes no .plexmatch file, and Tabularr cannot set that order in Plex.');
        }
        [$line, $wish] = $other;

        return new EpisodeOrderReach(
            EpisodeOrderReach::PLEXMATCH,
            '.plexmatch Files',
            EpisodeOrderReach::ACTION,
            'Plex lists ' . $line->name() . ', which has ' . self::atNumber($line) . ' at the same episode number, so set ' . $line->name() . ' in Plex rather than write hints.',
            EpisodeOrderWayAction::SetInPlex,
            wish: $wish,
            connection: $server->connectionKey,
            typeLabel: 'Plex',
        );
    }

    /**
     * The first Plex server that holds the series, with the first order other than the card's that has
     * every file at its own number and that Tabularr can set in that server, and that order's wish,
     * or nulls.
     *
     * @return array{EpisodeOrderUser|null, array{EpisodeOrderLine, string}|null}
     */
    private static function plexFitting(EpisodeOrderReviewRow $row, int $card, DateFormatter $dates, ?string $today): array
    {
        $server = array_values(array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER))[0] ?? null;
        $other = $server === null ? null : self::otherFitting($row, $card, static function (int $index, EpisodeOrderLine $one) use ($row, $server, $dates, $today): string {
            if ($row->isTvdb($one)) {
                return ($today ?? $dates->today()) >= EpisodeOrderLine::OFFERED_UNTIL_DAY ? '' : $one->plexWish(ExternalIdScheme::Tvdb);
            }

            return in_array($index, $server->lists, true) ? $one->plexWish(ExternalIdScheme::Tmdb) : '';
        });

        return [$server, $other];
    }

    /**
     * The .plexmatch panel of an order that has every file at its own number while Plex shows files of
     * it as the wrong episode: Write Files where every Plex library shows the series in this order
     * and none reads NFO files, with the hints for exactly those files.
     *
     * @param \Closure(string, string, ?EpisodeOrderWayAction=): EpisodeOrderReach $panel
     */
    private static function plexmatchShownWrong(EpisodeOrderReviewRow $row, int $card, PlexmatchFacts $facts, int $shownWrong, \Closure $panel, DateFormatter $dates, ?string $today): EpisodeOrderReach
    {
        $plex = array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        $files = $shownWrong === 1 ? 'the file' : 'the ' . CountFormatter::format($shownWrong) . ' files';
        // Another order Plex lists may place the files right where this one does not, and Plex's panel offers its Set, so the hints come after it.
        $other = self::plexFitting($row, $card, $dates, $today)[1];
        $hints = $other === null
            ? 'Every file has its own episode number in this order, but Plex lists the episodes of ' . $files . ' it shows as the wrong episode at other numbers, so no order Plex lists places ' . ($shownWrong === 1 ? 'it' : 'them') . ' right. The hints tell Plex the episode of ' . ($shownWrong === 1 ? 'that file' : 'each of those files') . ' alone.'
            : 'Every file has its own episode number in this order, but Plex shows ' . CountFormatter::withNoun($shownWrong, 'file', 'files') . ' as the wrong episode. Plex lists ' . $other[0]->name() . ', which has every file at its number too, so set ' . $other[0]->name() . ' in Plex first. Where Plex still shows the ' . CountFormatter::noun($shownWrong, 'file', 'files') . ' wrong there, the hints tell Plex the episode of ' . ($shownWrong === 1 ? 'that file' : 'each of those files') . ' alone.';

        return match (true) {
            $facts->ordersDiffer => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The Plex libraries that hold this series show it in different orders, and one file cannot hold the numbers of both.'),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->orderUnread) => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr has not read the order Plex shows this series in yet, so it cannot tell whether hints would help. Get Latest from Plex reads it.'),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $card) => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The hints use the order Plex shows the series in, and that is not this order.'),
            $facts->readsNfo => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'A Plex library that holds this series reads NFO files, which a .plexmatch file turns off.'),
            default => $panel(EpisodeOrderReach::ACTION, $hints, EpisodeOrderWayAction::WritePlexmatch),
        };
    }

    /**
     * The Files on Disk panel. Rename Files to Episode Order gives the files the numbers of the order
     * Tabularr numbers the series by, TMDB's or TVDB's, so it is offered on that order alone, once
     * Tabularr has its episodes, and says before its button which media servers that show the series
     * in another order would show fewer files right after it.
     */
    private static function files(EpisodeOrderReviewRow $row, int $card): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why, ?EpisodeOrderWayAction $action = null): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::FILES, 'Files on Disk', $state, $why, $action);
        $line = $row->lines[$card];
        $no = self::noCount($line, 'whether a rename would help');
        if ($no !== null) {
            return $panel($no[0], $no[1]);
        }
        if ($line->fitsEvery()) {
            return $panel(EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.');
        }
        if ($row->managedBy !== '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, $row->managedBy . ' manages this series and would rename the files back.');
        }
        $user = self::tabularrUser($row);
        if ($user !== null && $user->line === $card && $user->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::NOT_YET, 'Tabularr fetches the episodes of this series in this order, and Rename Files is offered once it has them.');
        }
        if ($user === null || $user->line !== $card || $user->state !== '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Set this order in Tabularr first, because a rename gives the files the numbers of the order Tabularr uses.');
        }
        $other = $line->score->other ?? 0;
        $rename = $panel(EpisodeOrderReach::ACTION, $other > 0 ? 'It gives ' . CountFormatter::withNoun($other, 'file', 'files') . ' the numbers of this order.' : 'It gives the files the numbers of this order.', EpisodeOrderWayAction::Rename);
        $fewer = self::fewerAfterRename($row, $card, $line);
        if ($fewer === []) {
            return $rename;
        }

        return $rename->withWarn(count($fewer) === 1
            ? $fewer[0] . ' shows this series in another order, so it would show fewer files as the right episode after the rename than it shows now. Set this order in it too.'
            : ListWords::joined($fewer) . ' show this series in another order, so they would show fewer files as the right episode after the rename than they show now. Set this order in them too.');
    }

    /**
     * The names of the media servers that show the series in another order than the card's and would
     * show fewer files as the right episode once the rename gives the files the numbers of the card's
     * order. A file the server shows right now and the rename gives a new number is right in the
     * server only where the two orders number its episode alike, so a server that shows more files
     * right now than the card's order has at their number would show fewer, as Set in Plex's warning
     * counts it.
     *
     * @return list<string>
     */
    private static function fewerAfterRename(EpisodeOrderReviewRow $row, int $card, EpisodeOrderLine $line): array
    {
        $names = [];
        foreach (self::servers($row) as $server) {
            $shows = self::shows($row, $server);
            if ($server->line === null || $server->line === $card || $shows === null) {
                continue;
            }
            if ($shows->files - $shows->wrong() > ($line->score?->fitting() ?? 0)) {
                $names[] = $server->name;
            }
        }

        return array_values(array_unique($names));
    }

    private static function provider(EpisodeOrderReviewRow $row, EpisodeOrderLine $line, bool $tvdb): EpisodeOrderReach
    {
        $name = $line->provider;
        $no = self::noCount($line, 'whether ' . $name . ' needs a correction');
        if ($no !== null) {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, $no[0], $no[1]);
        }
        if ($line->fitsEvery()) {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.');
        }
        if ($tvdb) {
            return $row->tvdbUrl === ''
                ? new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_POSSIBLE, 'This series has no TVDB ID.')
                : new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::ACTION, 'Correct the episodes of this order on TVDB, so it has every file at its own number.', EpisodeOrderWayAction::CorrectOnSite, url: $row->tvdbUrl, linkLabel: 'Opens this series on TVDB');
        }
        if ($row->tmdbId === '') {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_POSSIBLE, 'This series has no TMDB ID.');
        }
        $groupId = explode(':', $line->value, 2)[1] ?? '';
        $series = 'https://www.themoviedb.org/tv/' . rawurlencode($row->tmdbId);
        [$why, $url, $label] = match (true) {
            $line->value === EpisodeOrderReviewRow::TMDB_AIRED => ['Correct the episodes of this series on TMDB, so this order has every file at its own number.', $series . '/seasons', 'Opens the seasons of this series on TMDB'],
            $groupId !== ''                                    => ['Correct this episode group on TMDB, so it has every file at its own number.', $series . '/episode_group/' . rawurlencode($groupId), 'Opens this episode group on TMDB'],
            default                                            => ['Correct this order on TMDB, so it has every file at its own number.', $row->episodeGroupsUrl(), 'Opens the episode groups of this series on TMDB'],
        };

        return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::ACTION, $why, EpisodeOrderWayAction::CorrectOnSite, url: $url, linkLabel: $label);
    }

    /** Tabularr's own icon among the apps that use an order of the series, or null. */
    private static function tabularrUser(EpisodeOrderReviewRow $row): ?EpisodeOrderUser
    {
        return array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
    }

    /**
     * The media servers that show the series, in the order of their icons.
     *
     * @return list<EpisodeOrderUser>
     */
    private static function servers(EpisodeOrderReviewRow $row): array
    {
        return array_values(array_filter($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== ''));
    }
}
