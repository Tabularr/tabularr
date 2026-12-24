<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;

/**
 * The sentence under the dialog of the files a media server shows wrong, such as Files Jellyfin
 * Shows Wrong, that says what would have the server show those files as the right episode, where
 * Tabularr knows. The dialog only lists the files and offers no button, so the sentence names what
 * a person can do elsewhere: the order to set on the card, the Tabularr task to start from a card's
 * panel, or the step to take in the server.
 *
 * An order the server lists in which every file is at its own episode number is named first, the one
 * the card's panel of that server offers Set on for that order, with the order the card calls Closest
 * tried first. Where the order the server shows has every file at its own number and the server
 * still shows files wrong, the server lists those episodes at other numbers than the provider does,
 * so no order is named, and on Plex the .plexmatch hints are. Where one of the files is named by its
 * air date, no order is named either, because the server finds that file by its date and not by its
 * number, and only a step that gives the file its number is: the hints or the rename. The rename gives
 * the files the numbers of the order Tabularr uses, so it is named only where the order the server
 * shows numbers their episodes alike. It reads only the series' Episode Matching row and Tabularr's own
 * lists, so it asks no server anything.
 */
final readonly class ServerShowsRightSentence
{
    /**
     * The sentence for the server whose connection has the key `$connection`, or '' where the row
     * has no such server. `$files` names the files it speaks of, {@see ServerShowsWrongRow::shownWrongFiles()},
     * and `$byAirDate` says that one of them is named by its air date. `$numberedAlike` answers whether
     * the order Tabularr uses, given first, and the one the server shows number the files' episodes alike,
     * {@see \App\Web\Services\EpisodeOrderReview::numberedAlike()}. It is asked only where the two are different orders.
     *
     * @param (\Closure(EpisodeOrderLine, EpisodeOrderLine): bool)|null $numberedAlike Null where nothing can tell, and then the rename is not named.
     */
    public static function of(EpisodeOrderReviewRow $row, string $connection, DateFormatter $dates, string $files = 'these files', bool $byAirDate = false, ?\Closure $numberedAlike = null): string
    {
        $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey === $connection);
        if ($server === null || $connection === '') {
            return '';
        }
        $type = $server->typeLabel !== '' ? $server->typeLabel : $server->name;
        $indexes = array_keys($row->lines);
        usort($indexes, static fn(int $a, int $b): int => [$row->lines[$a]->best ? 0 : 1, $a] <=> [$row->lines[$b]->best ? 0 : 1, $b]);
        $shownFits = $server->line !== null && ($row->lines[$server->line] ?? null)?->fitsEvery() === true;
        foreach ($shownFits || $byAirDate ? [] : $indexes as $index) {
            $line = $row->lines[$index];
            if ($index === $server->line || !$line->fitsEvery()) {
                continue;
            }
            $panel = array_find(EpisodeOrderReaches::of($row, $index, $dates), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::SERVER && $one->connection === $connection);
            if ($panel !== null && $panel->action === EpisodeOrderPanelAction::SetInPlex && $panel->wish !== '' && $panel->warn === '') {
                return 'Setting ' . $line->name() . ' in ' . $type . ' shows ' . $files . ' as the right episode.';
            }
        }

        $plex = $server->kind === EpisodeOrderUser::SHOW_ORDER;
        if ($plex && self::writesHints($row, $server, $dates)) {
            return 'Write .plexmatch Files writes a .plexmatch file that tells Plex the episode of each of ' . $files . '.';
        }
        if ($byAirDate) {
            return self::renames($row, $server, $dates, $numberedAlike) ? self::renameText($files, $type) : '';
        }
        $parts = [
            !$shownFits && self::renames($row, $server, $dates, $numberedAlike) ? self::renameText($files, $type) : '',
            match (true) {
                $plex => 'If Plex matched the series to the wrong show, choose Fix Match on the series in Plex.',
                // Emby looks an episode up by the ID it already holds, so a refresh reads the wrong episode again, and Identify has it match every episode anew (lab, 2026-12-23).
                $shownFits && $type === 'Emby' => 'Choose Identify on the series in Emby, and choose the same series again, so Emby matches its episodes anew.',
                $shownFits => 'Refresh the series\' metadata in ' . $type . ', and choose to replace all of it.',
                default    => '',
            },
        ];
        $sentence = implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));

        return $sentence !== '' ? $sentence : ($shownFits
            ? 'No order ' . $server->name . ' lists shows ' . $files . ' as the right episode.'
            : 'No order ' . $server->name . ' lists for this series has every file at its own episode number.');
    }

    private static function renameText(string $files, string $type): string
    {
        return NameMark::fromStars('*Rename Files to Episode Order* renames ') . $files . ' to the episode numbers of the order Tabularr uses, so ' . $type . ' shows them right.';
    }

    /** Whether the card's .plexmatch panel offers Write .plexmatch Files on the order the server shows now. */
    private static function writesHints(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, DateFormatter $dates): bool
    {
        $panel = $server->kind !== EpisodeOrderUser::SHOW_ORDER || $server->line === null ? null : array_find(EpisodeOrderReaches::of($row, $server->line, $dates), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::PLEXMATCH);

        return $panel?->action === EpisodeOrderPanelAction::WritePlexmatch;
    }

    /**
     * Whether the card's Files on Disk panel offers Rename Files to Episode Order on the order
     * Tabularr numbers the series by. Plex finds the episode of a file by the number in its file
     * name in the order it shows the series in, and Jellyfin and Emby number each episode by its
     * file, so a file whose file name holds the number its episode has in that order shows right. The
     * rename gives the files the numbers of Tabularr's order, so a server that shows an order with other
     * numbers for them still shows them wrong after it, as Emby did with Firefly, whose three episodes
     * that never aired are specials at TMDB and stand in season 1 at TVDB (lab, 2026-12-23).
     *
     * @param (\Closure(EpisodeOrderLine, EpisodeOrderLine): bool)|null $numberedAlike
     */
    private static function renames(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, DateFormatter $dates, ?\Closure $numberedAlike): bool
    {
        $tabularr = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $shown = $server->line === null ? null : $row->lines[$server->line] ?? null;
        $used = $tabularr?->line === null ? null : $row->lines[$tabularr->line] ?? null;
        if ($shown === null || $used === null || ($shown !== $used && $numberedAlike?->__invoke($used, $shown) !== true)) {
            return false;
        }
        $panel = $tabularr?->line === null ? null : array_find(EpisodeOrderReaches::of($row, $tabularr->line, $dates), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::FILES);

        return $panel?->action === EpisodeOrderPanelAction::Rename && $panel->off === '';
    }
}
