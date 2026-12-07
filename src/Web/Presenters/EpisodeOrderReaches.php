<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaServer\Plexmatch\PlexmatchFacts;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchRule;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The panels under an Episode Matching card's season table once a person clicked an order's name:
 * one for each place that order has to reach, in this order: Tabularr, each media server that
 * shows the series, .plexmatch Files where Plex shows it, the files on disk, and the provider the
 * order comes from. Each panel reads only what the row holds, so drawing them asks nothing more of
 * the database or of a server.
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
        $tvdb = $line === $row->tvdbLine();
        $panels = [self::tabularr($row, $card, $tvdb)];
        $plex = false;
        foreach (self::servers($row) as $server) {
            $panels[] = $server->kind === EpisodeOrderUser::SHOW_ORDER ? self::plex($server, $line, $card, $tvdb, $dates, $today) : self::displayOrder($server, $card);
            $plex = $plex || $server->kind === EpisodeOrderUser::SHOW_ORDER;
        }
        if ($plex) {
            $panels[] = self::plexmatch($row, $card);
        }
        $panels[] = self::files($row, $card, $tvdb);
        $panels[] = self::provider($row, $line, $tvdb);

        return $panels;
    }

    /**
     * What the decider would be told of the series, from what Tabularr stored of its Plex servers:
     * how many hold it, whether one reads NFO files, which order they show it in and whether that
     * order fits, and whether an order they list fits. The .plexmatch panel offers its button only
     * where {@see PlexmatchRule} plans a file for these facts.
     */
    public static function plexmatchFacts(EpisodeOrderReviewRow $row): PlexmatchFacts
    {
        $plex = array_values(array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER));
        $current = $plex[0]->line ?? null;
        $line = $current === null ? null : $row->lines[$current] ?? null;
        $tvdb = $line !== null && $line === $row->tvdbLine();
        $fits = static fn(?EpisodeOrderLine $one): ?bool => match (true) {
            $one === null => null,
            $one === $row->tvdbLine() => $row->status === 'ended' && $one->value === self::AIRED && $one->score !== null && $one->fitsEvery(),
            $one->score === null => null,
            default => $one->fitsEvery(),
        };
        $currentFits = $fits($line);
        $fittingListed = '';
        $unread = $currentFits === null;
        foreach ($plex as $server) {
            foreach ($server->lists as $listed) {
                $one = $listed === null ? null : $row->lines[$listed] ?? null;
                $listedFits = $fits($one);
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
        );
    }

    private static function tabularr(EpisodeOrderReviewRow $row, int $card, bool $tvdb): EpisodeOrderReach
    {
        $name = 'Tabularr';
        if ($tvdb) {
            return new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::NOT_POSSIBLE, 'Episode Matching sets only TMDB\'s orders in Tabularr, and the series\' Metadata Choices set any other.');
        }
        $user = self::tabularrUser($row);
        if ($user !== null && $user->line === $card) {
            return match ($user->state) {
                EpisodeOrderUser::WAITING => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::WORKING, 'Tabularr fetches the episodes of this series in this order.'),
                EpisodeOrderUser::FAILED  => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::ACTION, $user->why, EpisodeOrderWayAction::UseOrder),
                default                   => new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::DONE),
            };
        }

        return new EpisodeOrderReach(EpisodeOrderReach::TABULARR, $name, EpisodeOrderReach::ACTION, $user === null ? '' : 'Tabularr numbers this series by another order.', EpisodeOrderWayAction::UseOrder);
    }

    private static function plex(EpisodeOrderUser $server, EpisodeOrderLine $line, int $card, bool $tvdb, DateFormatter $dates, ?string $today): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why = '', ?EpisodeOrderWayAction $action = null, string $wish = ''): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, $state, $why, $action, $server->logo, $wish);
        if ($server->line === $card && $server->state === '') {
            return $panel(EpisodeOrderReach::DONE);
        }
        if ($server->line === $card && $server->state === EpisodeOrderUser::WAITING) {
            return $panel(EpisodeOrderReach::WORKING, 'Tabularr sets this order in ' . $server->typeLabel . '.');
        }
        $failed = $server->line === $card && $server->state === EpisodeOrderUser::FAILED ? $server->why : '';
        $wish = $line->plexWish($tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb);
        if ($tvdb) {
            return ($today ?? $dates->today()) >= EpisodeOrderLine::OFFERED_UNTIL_DAY || $wish === ''
                ? $panel(EpisodeOrderReach::NOT_POSSIBLE, EpisodeOrderLine::tvdbInPlexTooltip($dates, $today))
                : $panel(EpisodeOrderReach::ACTION, $failed, EpisodeOrderWayAction::SetInPlex, $wish);
        }
        if (!$server->listsRead) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Plex lists TMDB\'s orders for a series only after it refreshes the series, so refresh it in Plex and sync to see whether Plex lists this one.');
        }
        if (!in_array($card, $server->lists, true) || $wish === '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not list this order for this series. Choose an order Plex lists to set it in Plex.');
        }

        return $panel(EpisodeOrderReach::ACTION, $failed, EpisodeOrderWayAction::SetInPlex, $wish);
    }

    private static function displayOrder(EpisodeOrderUser $server, int $card): EpisodeOrderReach
    {
        if ($server->line === $card) {
            return new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, EpisodeOrderReach::DONE, logo: $server->logo);
        }
        $type = $server->typeLabel !== '' ? $server->typeLabel : $server->name;

        return new EpisodeOrderReach(EpisodeOrderReach::SERVER, $server->name, EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr cannot set the order ' . $type . ' shows. Open the series in ' . $type . ', choose Edit metadata in its menu, and choose this order under Display order.', logo: $server->logo);
    }

    /**
     * Write .plexmatch Files, offered only where every Plex library shows the series in the card's
     * order, some files have other numbers in it, Tabularr is sure of their episodes, and
     * {@see PlexmatchRule} plans a file, so the button never queues a run that writes nothing.
     */
    private static function plexmatch(EpisodeOrderReviewRow $row, int $card): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why, ?EpisodeOrderWayAction $action = null): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::PLEXMATCH, '.plexmatch Files', $state, $why, $action);
        $line = $row->lines[$card];
        if ($line->fitsEvery()) {
            return $panel(EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order, so Plex needs no hints for it.');
        }
        $facts = self::plexmatchFacts($row);
        if ($facts->ordersDiffer) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The Plex libraries that hold this series show it in different orders, and one file cannot hold the numbers of both.');
        }
        $plex = array_filter(self::servers($row), static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        if (array_any($plex, static fn(EpisodeOrderUser $user): bool => $user->line !== $card)) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The hints use the order Plex shows the series in, and that is not this order.');
        }
        $refusal = PlexmatchRule::refusal($facts)?->refusal;
        if ($refusal !== null) {
            return match ($refusal) {
                PlexmatchRefusal::OrderFits, PlexmatchRefusal::AnotherOrderFits => $panel(EpisodeOrderReach::NOT_NEEDED, 'Plex lists an order that has every file at its own episode number, so Tabularr writes no .plexmatch file.'),
                PlexmatchRefusal::ReadsNfo => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'A Plex library that holds this series reads NFO files, which a .plexmatch file turns off.'),
                PlexmatchRefusal::NotTmdbOrder => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The hints hold TMDB\'s numbers, and this is not one of TMDB\'s orders.'),
                default => $panel(EpisodeOrderReach::NOT_POSSIBLE, 'The files are not counted in every order Plex lists yet, so Tabularr cannot tell whether one of them has every file at its own episode number. Fetch Other TMDB Orders counts them.'),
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

    private static function files(EpisodeOrderReviewRow $row, int $card, bool $tvdb): EpisodeOrderReach
    {
        $panel = static fn(string $state, string $why, ?EpisodeOrderWayAction $action = null): EpisodeOrderReach => new EpisodeOrderReach(EpisodeOrderReach::FILES, 'Files on Disk', $state, $why, $action);
        $line = $row->lines[$card];
        if ($line->fitsEvery()) {
            return $panel(EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.');
        }
        if ($row->managedBy !== '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, $row->managedBy . ' manages this series and would rename the files back.');
        }
        if ($tvdb) {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'A rename gives the files the numbers of the order Tabularr uses, which is one of TMDB\'s.');
        }
        $user = self::tabularrUser($row);
        if ($user === null || $user->line !== $card || $user->state !== '') {
            return $panel(EpisodeOrderReach::NOT_POSSIBLE, 'Set this order in Tabularr first, because a rename gives the files the numbers of the order Tabularr uses.');
        }
        $other = $line->score->other ?? 0;

        return $panel(EpisodeOrderReach::ACTION, $other > 0 ? 'It gives ' . CountFormatter::withNoun($other, 'file', 'files') . ' the numbers of this order.' : 'It gives the files the numbers of this order.', EpisodeOrderWayAction::Rename);
    }

    private static function provider(EpisodeOrderReviewRow $row, EpisodeOrderLine $line, bool $tvdb): EpisodeOrderReach
    {
        $name = $line->provider;
        if ($line->fitsEvery()) {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.');
        }
        if ($tvdb) {
            return $row->tvdbUrl === ''
                ? new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_POSSIBLE, 'This series has no TVDB ID.')
                : new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::ACTION, 'Correct the episodes of this order on TVDB, so it has every file at its own number.', EpisodeOrderWayAction::CorrectOnSite, url: $row->tvdbUrl, linkLabel: 'Open on TVDB');
        }
        if ($row->tmdbId === '') {
            return new EpisodeOrderReach(EpisodeOrderReach::PROVIDER, $name, EpisodeOrderReach::NOT_POSSIBLE, 'This series has no TMDB ID.');
        }
        $groupId = explode(':', $line->value, 2)[1] ?? '';
        $series = 'https://www.themoviedb.org/tv/' . rawurlencode($row->tmdbId);
        [$why, $url, $label] = match (true) {
            $line->value === EpisodeOrderReviewRow::TMDB_AIRED => ['Correct the episodes of this series on TMDB, so this order has every file at its own number.', $series . '/seasons', 'Open the Seasons on TMDB'],
            $groupId !== ''                                    => ['Correct this episode group on TMDB, so it has every file at its own number.', $series . '/episode_group/' . rawurlencode($groupId), 'Open the Episode Group on TMDB'],
            default                                            => ['Correct this order on TMDB, so it has every file at its own number.', $row->episodeGroupsUrl(), 'Open the Episode Groups on TMDB'],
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
