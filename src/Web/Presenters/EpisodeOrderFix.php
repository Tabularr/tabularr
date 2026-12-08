<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;

/**
 * What fixes the files a media server shows as the wrong episode, which Set Episode Order says at
 * its top when it shows the order the server shows a series in now. It is an order the server lists
 * for the series in which every file is at its own episode number, the one the card's panel of that
 * server would offer Set on, so the dialog and the card never disagree. Where the server lists no
 * such order, it says so and what a person can do in the server instead. Where the order the server
 * shows has every file at its own number and the server still shows files wrong, the server lists
 * those episodes at other numbers than the provider does, so no order is offered. On Plex the
 * dialog then offers the `.plexmatch` hints for exactly those files, as the card's panel does.
 *
 * It reads only the series' Episode Matching row, so it asks no server anything.
 */
final readonly class EpisodeOrderFix
{
    /**
     * @param string $order The name of the order that fixes the files, such as TMDB DVD, '' where none does.
     * @param string $wish The order Set Episode Order reads to set it, '' where none does.
     * @param string $setLabel The words of the button that chooses the order, such as "Set in Plex…".
     * @param list<string> $sentences What the dialog says after the order's name, or in its place
     *                                where no order fixes the files.
     * @param bool $writesHints Whether Write .plexmatch Files writes hints that fix the files, which
     *                          the dialog offers with its button where no order fixes them.
     */
    public function __construct(
        public string $order,
        public string $wish,
        public string $setLabel,
        public array $sentences,
        public bool $writesHints = false,
    ) {}

    /**
     * The fix of the files the server whose connection has the key `$connection` shows as the wrong
     * episode, or null where the row has no such server. The order the card calls Closest is tried
     * first, then the others in the card's order, and the order the server shows now is skipped.
     *
     * @param int $wrong How many files the server shows as the wrong episode or as none, which the sentences count.
     * @param string|null $today The configured zone's today, which says whether Plex still offers TVDB's orders, or null for today.
     */
    public static function of(EpisodeOrderReviewRow $row, string $connection, int $wrong, DateFormatter $dates, ?string $today = null): ?self
    {
        $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey === $connection);
        if ($server === null || $connection === '') {
            return null;
        }
        $type = $server->typeLabel !== '' ? $server->typeLabel : $server->name;
        $files = $wrong === 1 ? 'that file' : 'those files';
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
            $panel = array_find(EpisodeOrderReaches::of($row, $index, $dates, $today), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::SERVER && $one->connection === $connection);
            if ($panel !== null && $panel->action === EpisodeOrderWayAction::SetInPlex && $panel->wish !== '' && $panel->warn === '') {
                return new self($line->name(), $panel->wish, $panel->setLabel(), [
                    ' has every file at its own episode number, and ' . $server->name . ' lists it for this series, so in it ' . $server->name . ' shows ' . $files . ' as the right episode.',
                ]);
            }
        }

        $hints = self::writesHints($row, $server, $dates, $today);
        $none = $shownFits
            ? 'Every file has its own episode number in the order ' . $server->name . ' shows, but ' . $server->name . ' lists the episodes of ' . $files . ' at other numbers, so no order ' . $server->name . ' lists fixes ' . ($wrong === 1 ? 'it' : 'them') . '.'
            : 'No order ' . $server->name . ' lists for this series has every file at its own episode number, so no order fixes ' . $files . ' in ' . $type . '.';

        return new self('', '', '', [$none, ...self::instead($server, $type, $hints, $shownFits)], $hints);
    }

    /** Whether the card's .plexmatch panel offers Write Files on the order the server shows now. */
    private static function writesHints(EpisodeOrderReviewRow $row, EpisodeOrderUser $server, DateFormatter $dates, ?string $today): bool
    {
        $panel = $server->kind !== EpisodeOrderUser::SHOW_ORDER || $server->line === null ? null : array_find(EpisodeOrderReaches::of($row, $server->line, $dates, $today), static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::PLEXMATCH);

        return $panel?->action === EpisodeOrderWayAction::WritePlexmatch;
    }

    /**
     * What a person can do in the server where no order fixes the files. Plex finds the episode of a
     * file by the number in its name in the order it shows the series in, and Jellyfin and Emby
     * number each episode by its file, so a file whose name holds the number its episode has in that
     * order shows right on every one, which a rename gives a file whose name holds another number.
     * Plex reads the episode of each file from a .plexmatch file where Tabularr writes one, and
     * matches the whole series again with Fix Match. Where every file's name holds its number
     * already, Jellyfin and Emby read the episodes again at Refresh Metadata.
     *
     * @param bool $hints Whether Write .plexmatch Files writes hints that fix the files.
     * @param bool $shownFits Whether the order the server shows has every file at its own number.
     * @return list<string>
     */
    private static function instead(EpisodeOrderUser $server, string $type, bool $hints, bool $shownFits): array
    {
        $rename = 'A file shows right in ' . $type . ' once its name holds the number its episode has in the order ' . $server->name . ' shows, and Rename Files to Episode Order on the series\' card renames the files to the numbers of the order Tabularr uses.';
        $plex = $server->kind === EpisodeOrderUser::SHOW_ORDER;

        return match (true) {
            $plex && $hints => ['Write .plexmatch Files writes a .plexmatch file into the series\' folder that tells Plex the episode of each of those files, and Plex reads it at its next scan of the folder.'],
            $plex           => ['Where Plex matched the series to the wrong show, Fix Match on the series in Plex matches it again.', ...($shownFits ? [] : [$rename])],
            $shownFits      => ['Refresh Metadata on the series in ' . $type . ' reads its episodes from the provider again.'],
            default         => [$rename],
        };
    }
}
