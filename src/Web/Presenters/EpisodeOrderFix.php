<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;

/**
 * What fixes the files a media server shows as the wrong episode, which Set Episode Order shows
 * where it is used when it shows the order the server shows a series in now. The list's Shown as
 * Wrong filter already counts the files, so nothing stands over the list.
 *
 * Where the server lists an order in which every file is at its own episode number, the one the
 * card's panel of that server would offer Set on, that order carries a tag in the New Order menu,
 * and choosing it is the fix. Where it lists none, the New Order menu ends with a note in the
 * warning tone that says so. A fix that is a Tabularr task, Rename Files to Episode Order or Write
 * .plexmatch Files, is a button in the list's toolbar whose tooltip says what it does, and a fix that
 * is a step in the server, Fix Match in Plex or Refresh Metadata in Jellyfin or Emby, is one
 * sentence in the instruction tone under the list. Where the order the server shows has every file
 * at its own number and the server still shows files wrong, the server lists those episodes at other
 * numbers than the provider does, so no order is offered, and on Plex the `.plexmatch` hints are.
 *
 * It reads only the series' Episode Matching row, so it asks no server anything.
 */
final readonly class EpisodeOrderFix
{
    /** The tag of the order that fixes the files, in the New Order menu. */
    public const string TAG = 'Fixes These Files';

    /**
     * @param string $wish The order that fixes the files, as the New Order menu names it, '' where none does.
     * @param string $note The note that ends the New Order menu where no order fixes the files, or ''.
     * @param EpisodeOrderWayAction|null $task The Tabularr task that fixes them, Rename or Write .plexmatch Files, or null.
     * @param string $taskTip What the task's button does, its tooltip.
     * @param string $step The step in the server that fixes them, one sentence, or ''.
     * @param string $order The name of the order that fixes them, such as TMDB DVD, which the menu
     *                      lists where the server's answer did not, '' where none does.
     */
    public function __construct(
        public string $wish,
        public string $note = '',
        public ?EpisodeOrderWayAction $task = null,
        public string $taskTip = '',
        public string $step = '',
        public string $order = '',
    ) {}

    /**
     * The fix of the files the server whose connection has the key `$connection` shows as the wrong
     * episode, or null where the row has no such server. The order the card calls Closest is tried
     * first, then the others in the card's order, and the order the server shows now is skipped.
     *
     */
    public static function of(EpisodeOrderReviewRow $row, string $connection, DateFormatter $dates): ?self
    {
        $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey === $connection);
        if ($server === null || $connection === '') {
            return null;
        }
        $type = $server->typeLabel !== '' ? $server->typeLabel : $server->name;
        $indexes = array_keys($row->lines);
        usort($indexes, static fn(int $a, int $b): int => [$row->lines[$a]->best ? 0 : 1, $a] <=> [$row->lines[$b]->best ? 0 : 1, $b]);
        // Where the order shown now has every file at its own number, the server lists those episodes at
        // other numbers than the provider, so another order Tabularr's counts call right may not fix them either.
        $shownFits = $server->line !== null && ($row->lines[$server->line] ?? null)?->fitsEvery() === true;
        foreach ($shownFits ? [] : $indexes as $index) {
            $line = $row->lines[$index];
            if ($index === $server->line || !$line->fitsEvery()) {
                continue;
            }
            $panel = array_find(EpisodeOrderReaches::of($row, $index, $dates), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::SERVER && $one->connection === $connection);
            if ($panel !== null && $panel->action === EpisodeOrderWayAction::SetInPlex && $panel->wish !== '' && $panel->warn === '') {
                return new self($panel->wish, order: $line->name());
            }
        }

        $note = $shownFits
            ? 'No order ' . $server->name . ' lists shows these files as the right episode.'
            : 'No order ' . $server->name . ' lists for this series has every file at its own episode number.';
        $plex = $server->kind === EpisodeOrderUser::SHOW_ORDER;
        if ($plex && self::writesHints($row, $server, $dates)) {
            return new self('', $note, EpisodeOrderWayAction::WritePlexmatch, 'Writes a .plexmatch file that tells Plex the episode of each of these files.');
        }
        $renames = !$shownFits && self::renames($row, $dates);

        return new self(
            '',
            $note,
            $renames ? EpisodeOrderWayAction::Rename : null,
            $renames ? 'Renames these files to the episode numbers of the order Tabularr uses, so ' . $type . ' shows them right.' : '',
            match (true) {
                $plex      => 'If Plex matched the series to the wrong show, choose Fix Match on the series in Plex.',
                $shownFits => 'Refresh the series\' metadata in ' . $type . ', and choose to replace all of it.',
                default    => '',
            },
        );
    }

    /**
     * What puts the files right, in sentences for the dialog of the files the server shows wrong, which has no button: the order
     * that shows them right, the Tabularr task that does, and the step in the server. Where Tabularr
     * knows none of these, it is the note that no order the server lists fixes them.
     *
     * @param string $type The type of the server, such as Jellyfin.
     */
    public function sentence(string $type): string
    {
        $fix = match (true) {
            $this->order !== ''                                   => 'Setting ' . $this->order . ' in ' . $type . ' shows these files as the right episode.',
            $this->task === EpisodeOrderWayAction::Rename         => 'Rename Files to Episode Order renames these files to the episode numbers of the order Tabularr uses, so ' . $type . ' shows them right.',
            $this->task === EpisodeOrderWayAction::WritePlexmatch => 'Write .plexmatch Files writes a .plexmatch file that tells Plex the episode of each of these files.',
            default                                               => '',
        };

        return implode(' ', array_filter([$fix, $this->step, $fix === '' && $this->step === '' ? $this->note : ''], static fn(string $part): bool => $part !== ''));
    }

    /** Whether the card's .plexmatch panel offers Write .plexmatch Files on the order the server shows now. */
    private static function writesHints(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, DateFormatter $dates): bool
    {
        $panel = $server->kind !== EpisodeOrderUser::SHOW_ORDER || $server->line === null ? null : array_find(EpisodeOrderReaches::of($row, $server->line, $dates), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::PLEXMATCH);

        return $panel?->action === EpisodeOrderWayAction::WritePlexmatch;
    }

    /**
     * Whether the card's Files on Disk panel offers Rename Files to Episode Order on the order
     * Tabularr numbers the series by. Plex finds the episode of a file by the number in its file
     * name in the order it shows the series in, and Jellyfin and Emby number each episode by its
     * file, so a file whose file name holds the number its episode has in that order shows right.
     */
    private static function renames(EpisodeOrderReviewRow $row, DateFormatter $dates): bool
    {
        $tabularr = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $panel = $tabularr?->line === null ? null : array_find(EpisodeOrderReaches::of($row, $tabularr->line, $dates), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::FILES);

        return $panel?->action === EpisodeOrderWayAction::Rename && $panel->off === '';
    }
}
