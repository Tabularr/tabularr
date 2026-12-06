<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchRestoreReport;

/** What became of a series' watch marks in an order change, as Changed in Plex shows it. */
final readonly class OrderOutcome
{
    public const string GOOD = 'good';

    public const string WARNING = 'warning';

    /**
     * @param string $kind `good`, `warning`, or ''.
     * @param bool $settled Whether no mark is left to put back for want of an answer.
     */
    public function __construct(public string $text, public string $kind, public bool $settled = true) {}

    /**
     * @param int $differing How many files Plex shows otherwise than its order listed them.
     * @param WatchRestoreReport|null $report What the comparison found, null when none was made.
     * @param bool $putBack Whether it also put the marks back.
     */
    public static function of(int $differing, ?WatchRestoreReport $report, bool $putBack): self
    {
        $warnings = $differing === 0 ? [] : [CountFormatter::withNoun($differing, 'episode is', 'episodes are') . ' not as Plex listed ' . ($differing === 1 ? 'it' : 'them')];
        if ($report === null) {
            return $warnings === [] ? new self('', '') : new self(implode(', ', $warnings), self::WARNING);
        }
        $changed = $report->total('changed');
        $left = $report->total('failed') + $report->total('played_since') + $report->total('outside') + $report->total('not_found');
        if ($changed > 0 && !$putBack) {
            $warnings[] = CountFormatter::withNoun($changed, 'mark', 'marks') . ' moved';
        }
        if ($left > 0) {
            $warnings[] = CountFormatter::withNoun($left, 'mark', 'marks') . ' not put back';
        }
        if ($report->unread() !== []) {
            $warnings[] = ListWords::joined(array_map(static fn(UnreadWatchAccount $account): string => $account->name, $report->unread())) . ' could not be read';
        }
        // A mark the server refused, like an account it did not answer for, is still where the
        // change left it, so the save stays owed and the next try puts it back.
        $settled = $report->unread() === [] && $report->total('failed') === 0;
        if ($changed > 0 && $putBack) {
            array_unshift($warnings, CountFormatter::withNoun($changed, 'mark', 'marks') . ' put back');

            return new self(implode(', ', $warnings), count($warnings) === 1 ? self::GOOD : self::WARNING, $settled);
        }

        return $warnings === [] ? new self('All as saved', self::GOOD) : new self(implode(', ', $warnings), self::WARNING, !$putBack || $settled);
    }
}
