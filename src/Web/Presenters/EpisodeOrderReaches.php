<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MediaServer\Plexmatch\PlexmatchFacts;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchRule;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The panels under an Episode Matching card's season table once a person clicked an order's name:
 * one for each place that order has to reach, in this order: Tabularr, each Plex server, each
 * Jellyfin and Emby server, so the media servers stand together, .plexmatch Files where Plex shows
 * the series, the files on disk, and the provider the order comes from. Every panel's words and
 * button are about the card's order alone, so no panel names another order or offers its Set, and
 * no panel repeats what the season table shows, such as how many files a server shows as the wrong
 * episode, which the server's own cell says. Each panel reads only what the row holds, so drawing
 * them asks nothing more of the database or of a server.
 */
final class EpisodeOrderReaches
{
    /** The values of TheTVDB's Aired order on a line, which the decider counts for a series that ended. */
    private const string AIRED = 'aired:';

    /** The status of a series that has ended, after which no new episode comes. */
    private const string ENDED = 'ended';

    /** Why the .plexmatch panel writes no hints where Plex libraries show the series in different orders, because one file cannot hold both. */
    private const string LIBRARIES_DIFFER = 'The Plex libraries that hold this series show it in different orders.';

    /** Why the .plexmatch panel cannot tell whether hints would help yet. */
    private const string ORDER_UNREAD = 'Tabularr has not read the order Plex shows this series in yet.';

    /** Why the .plexmatch panel writes no hints for an order Plex does not show, because the hints hold the numbers of the order Plex shows. */
    private const string NOT_SHOWN = 'Plex does not show this series in this order.';

    /** Why the .plexmatch panel writes no hints for a series in a library that reads NFO files. */
    private const string READS_NFO = 'A Plex library that holds this series reads NFO files, which a .plexmatch file turns off.';

    /**
     * Why a panel cannot tell yet what its order needs while Tabularr is not sure which episode some
     * files of the order hold, which ends the panel's sentence, with no count, because the panel
     * repeats nothing the card shows, and which the panel leaves out where the card's note says it
     * already. Nothing follows it, because a panel never points at what the card above it shows, such
     * as the Choose Episodes button beside Compare Episodes.
     */
    public const string NOT_SURE = ', because Tabularr is not sure which episode some files hold.';

    /**
     * The panels of the order on the row's line `$card`, or none when the row has no such line.
     *
     * @return list<EpisodeOrderReach>
     */
    public static function of(EpisodeOrderReviewRow $row, int $card, DateFormatter $dates): array
    {
        $line = $row->lines[$card] ?? null;
        if ($line === null) {
            return [];
        }
        $tvdb = $row->isTvdb($line);
        $panels = [self::tabularr($row, $card)];
        $plex = array_values(array_filter(self::servers($row), static fn(EpisodeOrderUser $server): bool => $server->kind === EpisodeOrderUser::SHOW_ORDER));
        foreach ($plex as $server) {
            $panels[] = self::plex($row, $server, $line, $card, $tvdb, $dates);
        }
        foreach (self::servers($row) as $server) {
            if ($server->kind !== EpisodeOrderUser::SHOW_ORDER) {
                $panels[] = self::displayOrder($row, $server, $line, $card);
            }
        }
        // The servers whose own panel offers to set the card's order, the only ones the Files on Disk panel tells a person to set it in.
        $settable = array_values(array_unique(array_map(
            static fn(EpisodeOrderReach $panel): string => $panel->name,
            array_filter($panels, static fn(EpisodeOrderReach $panel): bool => $panel->place === EpisodeOrderReach::SERVER && $panel->action === EpisodeOrderPanelAction::SetInPlex),
        )));
        $manager = self::manager($row, $card);
        if ($manager !== null) {
            $panels[] = $manager;
        }
        if ($plex !== []) {
            $panels[] = self::plexmatch($row, $card);
        }
        $panels[] = self::files($row, $card, $settable);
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
     * order fits, and whether every order they list is counted. The .plexmatch panel offers its
     * button only where {@see PlexmatchRule} plans a file for these facts. TVDB's Aired order counts
     * as one that fits only for a series that ended, as the decider counts it, because Plex gets no
     * new episodes from TVDB, so the next episode of a series that goes on would not fit.
     */
    public static function plexmatchFacts(EpisodeOrderReviewRow $row): PlexmatchFacts
    {
        $plex = array_values(array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER));
        $current = $plex[0]->line ?? null;
        $line = $current === null ? null : $row->lines[$current] ?? null;
        $tvdb = $line !== null && $row->isTvdb($line);
        $fits = static fn(?EpisodeOrderLine $one): ?bool => match (true) {
            $one === null => null,
            $row->isTvdb($one) => $row->status === self::ENDED && $one->value === self::AIRED && $one->score !== null && $one->fitsEvery(),
            $one->score === null => null,
            default => $one->fitsEvery(),
        };
        $currentFits = $fits($line);
        $unread = $currentFits === null;
        foreach ($plex as $server) {
            foreach ($server->lists as $listed) {
                $unread = $unread || $fits($listed === null ? null : $row->lines[$listed] ?? null) === null;
            }
        }

        return new PlexmatchFacts(
            count($plex),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->readsNfo),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $current),
            $currentFits,
            $line?->name() ?? '',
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
                EpisodeOrderUser::FAILED  => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::ACTION, $user->why, EpisodeOrderPanelAction::UseOrder),
                default                   => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::DONE, 'Tabularr numbers this series by this order.'),
            };
        }
        $no = self::noCount($row->lines[$card]);
        if ($no !== null) {
            return $no[0] === EpisodeOrderReach::NOT_COUNTED
                ? new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, $no[0], $no[1], EpisodeOrderPanelAction::FetchOrders)
                : new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, $no[0], $no[1]);
        }

        return new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::ACTION, 'Tabularr would number this series by this order.', EpisodeOrderPanelAction::UseOrder);
    }

    /**
     * What a media server would show in an order before Tabularr has read the server's own list of
     * it, such as "Plex would show every file at its own episode number.", without a count, because
     * the season table's Matches on Disk column counts them on the order's row. It says where the
     * order puts the files and never that the server shows them right, because the count rests on
     * Tabularr's matches, some of which may rest on a file's number alone, and nothing compared an
     * episode ID the server would show; the panel says how many it would show right once the Set
     * dialog has read the list, {@see OrderPrediction}.
     */
    private static function atNumber(string $server, EpisodeOrderLine $line): string
    {
        $total = $line->total();
        $fitting = $line->score?->fitting() ?? 0;

        return $server . ' would show ' . match (true) {
            $total === 1 && $fitting === 1 => 'the file at its own episode number.',
            $fitting === $total            => 'every file at its own episode number.',
            $fitting === 0                 => 'no file at its own episode number.',
            default                        => 'each file that matches this order at its own episode number.',
        };
    }

    /**
     * The state and reason of a panel whose order has no counts to advise from, or null for an order
     * that has them: one not counted yet, which Fetch Other Orders counts, and one of a series with
     * only specials on disk, which no order counts, so its total is 0 in every order.
     *
     * @return array{string, string}|null
     */
    private static function noCount(EpisodeOrderLine $line): ?array
    {
        return match (true) {
            $line->score === null => [EpisodeOrderReach::NOT_COUNTED, 'Tabularr has not counted the files in this order yet.'],
            $line->total() === 0  => [EpisodeOrderReach::NOT_POSSIBLE, 'Every file of this series on disk is a special, which no order counts.'],
            default               => null,
        };
    }

    /** What a media server shows of the series now, the server's own row of the facts, or null for one that holds none of its files. */
    private static function shows(EpisodeOrderReviewRow $row, EpisodeOrderUser $server): ?EpisodeServerShows
    {
        return array_find($row->servers, static fn(EpisodeServerShows $shows): bool => $shows->connectionId === $server->connectionId);
    }

    /**
     * A Plex server's panel. Set in Plex says what Plex would show in the card's order, without the
     * count the season table shows, from the read of Plex's own list of the order the Set dialog
     * kept, or that it has not read that list yet. What Plex gets of a TVDB order it shows the series in is said only on the
     * card of that order, because it is about the order Plex uses and not the card's. Where Plex
     * has not listed TMDB's orders for the series yet, the panel offers Tabularr's own refresh
     * of the series in Plex, or says Refresh in Plex with how where Tabularr knows no connection to
     * ask Plex with. Where Plex shows the series in the card's order, the panel says Done only where
     * it shows every file right, and otherwise says what the season table's cell counts, through
     * {@see inUse()}.
     */
    private static function plex(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, EpisodeOrderLine $line, int $card, bool $tvdb, DateFormatter $dates): EpisodeOrderReach
    {
        $shows = self::shows($row, $server);
        $panel = static fn(string $state, string $why = '', ?EpisodeOrderPanelAction $action = null, string $wish = '', bool $predicts = false): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, $state, $why, $action, $server->logo, $wish, connection: $server->connectionKey, typeLabel: $server->typeLabel !== '' ? $server->typeLabel : 'Plex', predicts: $predicts);
        $set = static function (string $failed, string $wish) use ($panel, $server, $line, $row, $dates, $tvdb): EpisodeOrderReach {
            $no = self::noCount($line);
            if ($no !== null) {
                return $panel($no[0], $no[1]);
            }
            $would = self::atNumber($server->name, $line);
            $reach = $failed !== ''
                ? $panel(EpisodeOrderReach::ACTION, $failed, EpisodeOrderPanelAction::SetInPlex, $wish)
                : $panel(EpisodeOrderReach::ACTION, $would, EpisodeOrderPanelAction::SetInPlex, $wish, $server->connectionKey !== '');

            // Plex numbers a TMDB order by its own list of it, which only the Set dialog's read counts, so the panel's line
            // from that read says how many files become right, and no count of Tabularr's own of the order is held against it.
            $warn = implode(' ', array_filter([
                $tvdb && !in_array($row->status, ['', self::ENDED], true) ? EpisodeOrderLine::tvdbContinuingCost($dates) : '',
                self::hintsOfAnother($row->hintsOrder, $line->plexOrderId($tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb)),
            ], static fn(string $part): bool => $part !== ''));

            return $warn !== '' ? $reach->withWarn($warn) : $reach;
        };
        if ($server->line === $card && $server->state === '') {
            // A server whose cell says Updating or Not read yet has no count yet, so its panel is not Done until a read finds every file right.
            if ($shows !== null && $shows->allCorrect() && !$shows->countsNothing()) {
                // One of TVDB's orders gets nothing new in Plex, so the panel of the order Plex shows says so too.
                return $panel(EpisodeOrderReach::DONE, $tvdb ? EpisodeOrderLine::tvdbShownNote($dates) : '');
            }

            return self::inUse($server, $shows, $panel, $tvdb ? $dates : null);
        }
        if ($server->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::WORKING, $server->line === $card ? 'Tabularr sets this order in ' . $server->typeLabel . '.' : $server->name . ' is being set to another order.');
        }
        $failed = $server->line === $card && $server->state === EpisodeOrderUser::FAILED ? $server->why : '';
        $wish = $line->plexWish($tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb);
        if ($tvdb) {
            // Plex lists TVDB's orders without a refresh, so a list not read yet leaves the choice to the dialog, which reads it.
            return $wish === '' || ($server->listsRead && !in_array($card, $server->lists, true))
                ? $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not list this order for this series.')
                : $set($failed, $wish);
        }
        if (!$server->listsRead) {
            // Tabularr asks Plex for the refresh itself where it knows the server's connection, as Set Episode Order's Refresh in Plex does.
            return $server->connectionKey !== ''
                ? $panel(EpisodeOrderReach::ACTION, 'Plex has not listed TMDB\'s orders for this series yet.', EpisodeOrderPanelAction::RefreshInPlex)
                : $panel(EpisodeOrderReach::REFRESH, 'Plex has not listed TMDB\'s orders for this series yet. Choose Refresh Metadata from the series\' menu in Plex.');
        }
        if (!in_array($card, $server->lists, true) || $wish === '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not list this order for this series.');
        }

        return $set($failed, $wish);
    }

    /**
     * The panel of the order a server shows the series in where it does not show every file right,
     * from the same count as the season table's cell, so the two never disagree: Not read yet where
     * Tabularr holds no read of the series there, or none since files of it were renamed because the
     * server gave no answer, and otherwise no chip and no count, because the
     * panel repeats no count the table shows, only a sentence that names the server, as the panel's
     * other sentences do. It offers no button, because the order is already set there, and the
     * table's cell opens the dialog of the files the server shows wrong. The panel of a TVDB order
     * Plex uses adds what Plex gets from TVDB, as the Done panel of that order says it, because it
     * is about the order Plex uses.
     *
     * @param \Closure(string, string=, ?EpisodeOrderPanelAction=, string=): EpisodeOrderReach $panel
     */
    private static function inUse(EpisodeOrderUser $server, ?EpisodeServerShows $shows, \Closure $panel, ?DateFormatter $tvdbDates): EpisodeOrderReach
    {
        $uses = $server->name . ' shows this series in this order.';
        $fromTvdb = $tvdbDates !== null ? ' ' . EpisodeOrderLine::tvdbNoNewData($tvdbDates) : '';
        if ($shows === null) {
            return $panel(EpisodeOrderReach::NOT_READ, $uses . ' Tabularr has not read which episode it shows for each file yet.' . $fromTvdb);
        }
        if ($shows->unread()) {
            return $panel(EpisodeOrderReach::NOT_READ, $uses . ' Tabularr has not read which episode it shows for each file since files were renamed.' . $fromTvdb);
        }

        return $panel(EpisodeOrderReach::IN_USE, $uses . $fromTvdb);
    }

    /**
     * The sentence that says Set in Plex empties the hints of the `.plexmatch` Tabularr wrote, where
     * `$hintsOrder`, the Plex order they hold the episodes of, differs from `$orderId`, the one the
     * Set sets, because Plex keeps those episodes after the order changes. It names no order,
     * because the panel is about the card's order alone. '' where Tabularr's file holds no other order.
     */
    private static function hintsOfAnother(string $hintsOrder, string $orderId): string
    {
        return $hintsOrder === '' || $hintsOrder === $orderId ? '' : 'Set in Plex empties the .plexmatch file Tabularr wrote for this series.';
    }

    /**
     * A Jellyfin or Emby server's panel, which says Done where the server shows the series in the
     * card's order and every file right, and otherwise what the season table's cell counts, as
     * Plex's does, and
     * Change in Jellyfin or Change in Emby where its sentence says what to change in the server. Set in
     * Jellyfin or Set in Emby opens Set Episode Order on that server with the card's order chosen,
     * for an order the server lists for the series, which
     * {@see EpisodeOrderUser::$wishes} names, and says what the server would show in it, counted as
     * the order's files that match, because such a server numbers each episode by its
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
        $panel = static fn(string $state, string $why = '', ?EpisodeOrderPanelAction $action = null, string $wish = ''): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, $state, $why, $action, $server->logo, $wish, connection: $server->connectionKey, typeLabel: $type);
        if ($server->line === $card && $server->state === '') {
            return $shows !== null && $shows->allCorrect() && !$shows->countsNothing() ? $panel(EpisodeOrderReach::DONE) : self::inUse($server, $shows, $panel, null);
        }
        if ($server->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::WORKING, $server->line === $card ? 'Tabularr sets this order in ' . $type . '.' : $server->name . ' is being set to another order.');
        }
        $group = (explode(':', $line->value, 2)[1] ?? '') !== '' && !$row->isTvdb($line);
        if ($server->readsFrom !== '' && $server->readsFrom !== $line->provider) {
            return $panel(EpisodeOrderReach::CHANGE, $type . ' reads the episodes of this series from ' . $server->readsFrom . '. ' . self::downloaderFirst($type, $line->provider));
        }
        $wish = $server->wishes[$card] ?? '';
        // TMDB's and TVDB's aired orders are the one Aired display order, so while the server shows one of them a Set on the other would change nothing.
        if ($wish !== '' && $server->line !== null && $server->line !== $card && ($server->wishes[$server->line] ?? '') === $wish) {
            return $panel(EpisodeOrderReach::CHANGE, $type . ' already shows this display order, with the episodes of the provider it reads this series from. ' . self::downloaderFirst($type, $line->provider));
        }
        if ($wish !== '') {
            $no = self::noCount($line);
            if ($no !== null) {
                return $panel($no[0], $no[1]);
            }
            $failed = $server->line === $card && $server->state === EpisodeOrderUser::FAILED ? $server->why : '';
            $reach = $failed !== ''
                ? $panel(EpisodeOrderReach::ACTION, $failed, EpisodeOrderPanelAction::SetInPlex, $wish)
                : $panel(EpisodeOrderReach::ACTION, self::atNumber($server->name, $line), EpisodeOrderPanelAction::SetInPlex, $wish)->predicting($server->connectionKey !== '');
            // Emby keeps a watched mark on the episode number, and its Absolute order gives the files
            // of a later season the numbers of season one's (lab, 2026-12-07).
            if ($type === 'Emby' && str_starts_with($line->value, 'absolute:') && count(array_filter(array_keys($row->onDisk), static fn(int $season): bool => $season >= 1)) > 1) {
                return $reach->withWarn(NameMark::fromStars('In *Absolute*, Emby moves the watched marks of later seasons to other files and hides some files as duplicates.'));
            }

            $fewer = self::fewerInOrder($shows, $line, $server->name);

            return $fewer !== '' ? $reach->withWarn($fewer) : $reach;
        }

        return $panel(EpisodeOrderReach::NOT_POSSIBLE, match (true) {
            !$server->listsRead => 'Tabularr has not read the orders ' . $type . ' offers for this series yet.',
            $group && $type === 'Jellyfin' => NameMark::fromStars('Tabularr sets a TMDB episode group in Jellyfin only when it is the series\' one DVD or one *Absolute* group.'),
            $group              => $type . ' cannot be set to one of TMDB\'s episode groups.',
            default             => $type . ' does not list this order under Display order for this series.',
        });
    }

    /**
     * The instruction that makes a Jellyfin or Emby server read a series' episodes from `$provider`,
     * because such a server offers under Display order only the orders of the provider it reads from.
     */
    private static function downloaderFirst(string $type, string $provider): string
    {
        return 'Put ' . $provider . ' first among the episode metadata downloaders of its library in ' . $type . ', and refresh the series.';
    }

    /**
     * Write .plexmatch Files, offered only where every Plex library shows the series in the card's
     * order, some files have other numbers in it, Tabularr is sure of their episodes, and
     * {@see PlexmatchRule} plans a file, so the button never queues a run that writes nothing.
     *
     * It is also offered where the order has every file at its own number and Plex still shows files
     * of it as the wrong episode, because Plex then lists those episodes at other numbers than the
     * provider does. The hints are then for exactly those files, at the numbers Plex lists their
     * episodes at. Another order Plex lists that has every file at its own number changes nothing
     * here, because the panel is about the card's order alone. Not needed is said only while Plex
     * shows the series in the card's order and shows every file right, and an order without counts
     * gets no advice.
     */
    private static function plexmatch(EpisodeOrderReviewRow $row, int $card): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why, ?EpisodeOrderPanelAction $action = null): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::PLEXMATCH, '.plexmatch Files', $state, $why, $action);
        $line = $row->lines[$card];
        $no = self::noCount($line);
        if ($no !== null) {
            return $panel($no[0], $no[1]);
        }
        $facts = self::plexmatchFacts($row);
        if ($line->fitsEvery()) {
            return self::plexmatchFits($row, $card, $facts, $panel);
        }
        if ($line->waitsForAPerson()) {
            return $panel(EpisodeOrderReach::NOT_KNOWN, self::waitsForAPerson($row, $line, 'Tabularr cannot tell yet whether Plex needs .plexmatch hints for this order'));
        }
        if ($facts->ordersDiffer) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, self::LIBRARIES_DIFFER);
        }
        $plex = array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        if (array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->orderUnread)) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, self::ORDER_UNREAD);
        }
        if (array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $card)) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, self::NOT_SHOWN);
        }
        $refusal = PlexmatchRule::refusal($facts)?->refusal;
        if ($refusal !== null) {
            return match ($refusal) {
                PlexmatchRefusal::OrderFits => $panel(EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.'),
                PlexmatchRefusal::ReadsNfo => $panel(EpisodeOrderReach::NOT_POSSIBLE, self::READS_NFO),
                PlexmatchRefusal::NotTmdbOrder => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The hints hold TMDB\'s numbers, and this is not one of TMDB\'s orders.'),
                default => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr has not counted the files in every order Plex lists yet.'),
            };
        }
        $score = $line->score;
        $sure = $score === null ? 0 : $score->fitting() + $score->other;
        if ($score === null || $sure === 0 || $score->other === 0) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr is not sure of the episode in any file at another number yet.');
        }
        $updating = self::updatingPlex($row);
        if ($updating !== '') {
            return $panel(EpisodeOrderReach::NOT_YET, $updating);
        }
        $others = array_values(array_unique(array_map(static fn(EpisodeServerShows $server): string => $server->name, array_filter($row->servers, static fn(EpisodeServerShows $server): bool => !$server->readsHints))));
        // The table counts the files on disk, so the sentence counts only the ones Tabularr is sure of, which it does not show.
        $why = 'The hints give Plex the episode of ' . ($sure === $line->total() ? ($sure === 1 ? 'the file' : 'every file') : 'the ' . CountFormatter::withNoun($sure, 'file', 'files') . ' Tabularr is sure of') . ($others === [] ? '' : ', and only Plex reads them') . '.';

        return $panel(EpisodeOrderReach::ACTION, $why, EpisodeOrderPanelAction::WritePlexmatch)->withOff($row->plexmatchOff);
    }

    /**
     * Why the .plexmatch panel of the order Plex shows waits while a Plex server is still applying
     * that order after Set Episode Order set it, '' once none is. The files are then moving and the
     * count Tabularr holds is the one from before the change, which the cell no longer shows, so
     * neither says which files need a hint. A Plex server that has not listed renamed files of the
     * series yet, or that gave no answer since, makes the panel wait too, because its count is the one
     * from before the rename.
     */
    private static function updatingPlex(EpisodeOrderReviewRow $row): string
    {
        $updating = array_find($row->servers, static fn(EpisodeServerShows $server): bool => $server->readsHints && $server->countsNothing());

        return match (true) {
            $updating === null    => '',
            $updating->unread()   => 'Files of this series were renamed, and Tabularr could not read ' . $updating->name . ' after that, so it cannot tell which files ' . $updating->name . ' shows wrong.',
            $updating->applying() => $updating->name . ' is still applying this order, so Tabularr cannot tell yet which files it shows wrong.',
            default               => 'Files of this series were renamed, and Tabularr has not found them in ' . $updating->name . ' yet, so it cannot tell which files ' . $updating->name . ' shows wrong.',
        };
    }

    /**
     * The .plexmatch panel of an order that has every file at its own number. Where Plex does not show
     * the series in this order it says so, as it does for an order with files at other numbers, so
     * the panel speaks of the card's order alone. Where Plex shows it, the panel is Not needed while
     * Plex shows every file right, and otherwise offers Write Files where no library reads NFO files,
     * with the hints for exactly the files Plex shows wrong. While Plex is still applying the order,
     * both wait, {@see updatingPlex()}.
     *
     * @param \Closure(string, string, ?EpisodeOrderPanelAction=): EpisodeOrderReach $panel
     */
    private static function plexmatchFits(EpisodeOrderReviewRow $row, int $card, PlexmatchFacts $facts, \Closure $panel): EpisodeOrderReach
    {
        $plex = array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        $updating = self::updatingPlex($row);
        // The In Plex cell counts the files Plex shows wrong, so the sentence leaves the count out.
        $hints = 'The hints tell Plex the episode of each file it shows wrong.';

        return match (true) {
            $facts->ordersDiffer => $panel(EpisodeOrderReach::NOT_POSSIBLE, self::LIBRARIES_DIFFER),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->orderUnread) => $panel(EpisodeOrderReach::NOT_POSSIBLE, self::ORDER_UNREAD),
            array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $card) => $panel(EpisodeOrderReach::NOT_POSSIBLE, self::NOT_SHOWN),
            $updating !== '' => $panel(EpisodeOrderReach::NOT_YET, $updating),
            $facts->shownWrong === 0 => $panel(EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.'),
            $facts->readsNfo => $panel(EpisodeOrderReach::NOT_POSSIBLE, self::READS_NFO),
            default => $panel(EpisodeOrderReach::ACTION, $hints, EpisodeOrderPanelAction::WritePlexmatch)->withOff($row->plexmatchOff),
        };
    }

    /**
     * The Files on Disk panel. Rename Files to Episode Order gives the files the numbers of the order
     * Tabularr numbers the series by, TMDB's or TVDB's, so it is offered on that order alone, once
     * Tabularr has its episodes, and says before its button which media servers that show the series
     * in another order would show fewer files right after it. It tells a person to set the order in
     * those servers too only for the ones in `$settable`, whose own panel offers the set, because a
     * panel never tells a person to do what another panel of the card says is not possible. It says
     * what the task would do, from the plan of the series the card drew with it: where the run would
     * leave every file as it is, such as when two files would take one number, it is Not possible
     * with the reason and offers no rename, and otherwise it counts the files the run renames.
     *
     * @param list<string> $settable The names of the servers whose panel offers to set the card's order.
     */
    private static function files(EpisodeOrderReviewRow $row, int $card, array $settable): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why, ?EpisodeOrderPanelAction $action = null): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::FILES, 'Files on Disk', $state, $why, $action);
        $line = $row->lines[$card];
        $no = self::noCount($line);
        if ($no !== null) {
            return $panel($no[0], $no[1]);
        }
        if ($line->fitsEvery()) {
            return $panel(EpisodeOrderReach::NOT_NEEDED, 'Every episode is at its own episode number in this order.');
        }
        if ($line->waitsForAPerson()) {
            return $panel(EpisodeOrderReach::NOT_KNOWN, self::waitsForAPerson($row, $line, 'Tabularr cannot tell yet whether the files need a rename to this order'));
        }
        if ($row->managedBy !== '') {
            // The rename stays in view, turned off, with what a person does in Sonarr to turn it on, which Tabularr never does for them.
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, $row->managedBy . ' manages this series and would rename the files back to its own episode numbers.', EpisodeOrderPanelAction::Rename)
                ->withOff('Available once ' . $row->managedBy . ' no longer manages this series.')
                ->withInstruction('To keep the files in this order, delete the series in ' . $row->managedBy . ' and leave Delete Series Folder unchecked, so its files stay.');
        }
        $user = self::tabularrUser($row);
        if ($user !== null && $user->line === $card && $user->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::NOT_YET, 'Tabularr fetches the episodes of this series in this order.');
        }
        if ($user === null || $user->line !== $card || $user->state !== '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Set this order in Tabularr first.');
        }
        if ($row->renameStop !== '') {
            // The run would leave every file of the series as it is, so the panel says why and offers no rename.
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, $row->renameStop);
        }
        $other = $row->renameFiles ?? $line->score->other ?? 0;
        $rename = $panel(EpisodeOrderReach::ACTION, $other > 0 ? 'The rename gives ' . CountFormatter::withNoun($other, 'file', 'files') . ' the episode numbers of this order.' : 'The rename gives the files the episode numbers of this order.', EpisodeOrderPanelAction::Rename);
        $fewer = self::fewerAfterRename($row, $card, $line);
        $warn = implode(' ', array_filter([
            $fewer['would'] === [] ? '' : ListWords::joined($fewer['would']) . ' would show fewer files as the right episode after the rename.',
            $fewer['may'] === [] ? '' : ListWords::joined($fewer['may']) . ' may show fewer files as the right episode after the rename, because Tabularr cannot tell which episode ' . (count($fewer['may']) === 1 ? 'it shows' : 'they show') . ' for some files.',
        ], static fn(string $part): bool => $part !== ''));
        if ($warn === '') {
            return $rename;
        }
        $named = [...$fewer['would'], ...$fewer['may']];
        $set = array_values(array_intersect($named, $settable));

        return $rename->withWarn($warn . match (true) {
            $set === []                 => '',
            count($set) < count($named) => ' Set this order in ' . ListWords::joined($set) . ' too.',
            count($set) === 1           => ' Set this order in it too.',
            default                     => ' Set this order in them too.',
        });
    }

    /**
     * The warning that a server would show fewer files as the right episode in the card's order
     * than it shows now, or '' where it would not. A file Tabularr cannot check is neither right nor
     * wrong, so where only such files could make it fewer, the warning says that it may, and why,
     * because nothing checked that it would not.
     */
    private static function fewerInOrder(?EpisodeServerShows $shows, EpisodeOrderLine $line, string $name): string
    {
        return match (self::fewer($shows, $line)) {
            'would' => $name . ' would show fewer files as the right episode in this order than it shows now.',
            'may'   => $name . ' may show fewer files as the right episode in this order than it shows now, because Tabularr cannot tell which episode it shows for some files.',
            default => '',
        };
    }

    /**
     * Whether a server that shows the files as `$shows` counts would show fewer of them right in an
     * order with the line's files at their own number: 'would' where the files it shows right now
     * outnumber them, 'may' where only the files Tabularr cannot check could, and '' otherwise.
     */
    private static function fewer(?EpisodeServerShows $shows, EpisodeOrderLine $line): string
    {
        if ($shows === null) {
            return '';
        }
        $after = $line->score?->fitting() ?? 0;

        return match (true) {
            $shows->right() > $after                   => 'would',
            $shows->right() + $shows->unknown > $after => 'may',
            default                                    => '',
        };
    }

    /**
     * The panel of the media manager that names the series' files, Sonarr, under the order it numbers
     * them by, while files of the series are named for other episodes than the ones it has them
     * under. It holds only Open in Sonarr, because the warning above the table opens Rename in Sonarr,
     * which a panel never repeats, and the warning and the season table say the rest. With no address
     * of the series in Sonarr it would offer nothing, so it does not stand, and it stands under no
     * other order, as every panel is about its card's order alone.
     */
    private static function manager(EpisodeOrderReviewRow $row, int $card): ?EpisodeOrderReach
    {
        $manager = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === '' && $user->logo !== EpisodeOrderUser::TABULARR);
        if ($manager === null || $manager->line !== $card || $row->toRename < 1 || $manager->url === '') {
            return null;
        }

        return new EpisodeOrderReach(
            EpisodeOrderReach::MANAGER,
            $manager->connectionName !== '' ? $manager->connectionName : $manager->name,
            EpisodeOrderReach::ACTION,
            action: EpisodeOrderPanelAction::OpenInManager,
            logo: $manager->logo,
            url: $manager->url,
            typeLabel: $manager->name,
        );
    }

    /**
     * The names of the media servers that show the series in another order than the card's and would
     * show fewer files as the right episode once the rename gives the files the numbers of the card's
     * order. A file the server shows right now and the rename gives a new number is right in the
     * server only where the two orders number its episode alike, so a server that shows more files
     * right now than the card's order has at their number would show fewer, as Set in Plex's warning
     * counts it, and one where only the files Tabularr cannot check could outnumber them may.
     *
     * @return array{would: list<string>, may: list<string>}
     */
    private static function fewerAfterRename(EpisodeOrderReviewRow $row, int $card, EpisodeOrderLine $line): array
    {
        $would = [];
        $may = [];
        foreach (self::servers($row) as $server) {
            $shows = self::shows($row, $server);
            if ($server->line === null || $server->line === $card || $shows === null || in_array($server->name, [...$would, ...$may], true)) {
                continue;
            }
            $fewer = self::fewer($shows, $line);
            if ($fewer === 'would') {
                $would[] = $server->name;
            } elseif ($fewer === 'may') {
                $may[] = $server->name;
            }
        }

        return ['would' => $would, 'may' => $may];
    }

    /**
     * The sentence of a panel that says Not known while files of the order wait for a person: what
     * the panel cannot tell yet about the card's order, `$cannotTell`, and why, which it leaves out
     * where the card's note above the table says so already,
     * {@see EpisodeOrderReviewRow::noteSaysFilesWait()}, because a panel never repeats the note but
     * still says in one sentence what it waits to tell.
     */
    private static function waitsForAPerson(EpisodeOrderReviewRow $row, EpisodeOrderLine $line, string $cannotTell): string
    {
        return $cannotTell . ($row->noteSaysFilesWait($line) ? '.' : self::NOT_SURE);
    }

    private static function provider(EpisodeOrderReviewRow $row, EpisodeOrderLine $line, bool $tvdb): EpisodeOrderReach
    {
        $name = $line->provider;
        $no = self::noCount($line);
        if ($no !== null) {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, $no[0], $no[1]);
        }
        if ($line->fitsEvery()) {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_NEEDED, 'Every episode is at its own episode number in this order.');
        }
        if ($line->waitsForAPerson()) {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_KNOWN, self::waitsForAPerson($row, $line, 'Tabularr cannot tell yet whether this order needs a correction on ' . $name));
        }
        if ($tvdb) {
            return $row->tvdbUrl === ''
                ? new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_POSSIBLE, NameMark::fromStars('This series has no *TVDB ID*.'))
                : new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::ACTION, 'Correct the episodes of this order on TVDB, so it has every episode at its own number.', EpisodeOrderPanelAction::CorrectOnSite, url: $row->tvdbUrl, linkLabel: 'Opens this series on TVDB');
        }
        if ($row->tmdbId === '') {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_POSSIBLE, 'This series has no TMDB ID.');
        }
        $groupId = explode(':', $line->value, 2)[1] ?? '';
        $series = 'https://www.themoviedb.org/tv/' . rawurlencode($row->tmdbId);
        [$why, $url, $label] = match (true) {
            $line->value === EpisodeOrderReviewRow::TMDB_AIRED => ['Correct the episodes of this series on TMDB, so this order has every episode at its own number.', $series . '/seasons', 'Opens the seasons of this series on TMDB'],
            $groupId !== ''                                    => ['Correct this episode group on TMDB, so it has every episode at its own number.', $series . '/episode_group/' . rawurlencode($groupId), 'Opens this episode group on TMDB'],
            default                                            => ['Correct this order on TMDB, so it has every episode at its own number.', $row->episodeGroupsUrl(), 'Opens the episode groups of this series on TMDB'],
        };

        return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::ACTION, $why, EpisodeOrderPanelAction::CorrectOnSite, url: $url, linkLabel: $label);
    }

    /**
     * Whether the order on line `$card` is the one in use that the task of a panel's button acts for:
     * the order Plex shows the series in for Write .plexmatch Files, on every Plex server Tabularr has
     * read it of, and the order Tabularr numbers the series by for Rename Files to Episode Order.
     */
    public static function isInUseFor(EpisodeOrderReviewRow $row, EpisodeOrderPanelAction $action, int $card): bool
    {
        return $action === EpisodeOrderPanelAction::WritePlexmatch
            ? array_all(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind !== EpisodeOrderUser::SHOW_ORDER || $user->orderUnread || $user->line === $card)
            : self::tabularrUser($row)?->line === $card;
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
