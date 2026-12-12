<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/** One order of a series and how its files fit it, on Metadata Matches and the Order tab. */
final readonly class EpisodeOrderLine
{
    /** What the media server that plays the series offers, or null when none offers orders. */
    public const string OFFERED = 'Yes';
    public const string NOT_OFFERED = 'No';

    /**
     * The day Plex got its last data from TVDB. Plex still lists TVDB's orders for a series and can
     * still be set to one, so the day decides nothing and only the texts that say what Plex no longer
     * gets name it.
     */
    public const string TVDB_LAST_UPDATE_DAY = '2026-12-03';

    /** What the In Plex column says of one of TVDB's orders that Plex lists for the series. */
    public const string NOT_UPDATED = 'Not updated';

    /** A show Plex has not refreshed names no TMDB order. */
    public const string OFFERED_UNKNOWN = 'After a Refresh';

    /** The order is the one the series is set to in Plex. */
    public const string PLEX_CURRENT = 'current';

    /** The series sets no order in Plex and follows its library's, which is this one. */
    public const string PLEX_LIBRARY = 'library';

    /**
     * @param array<int, int> $seasons The episodes each season lists.
     * @param string $inPlexNow Whether Plex shows the series in this order now, {@see PLEX_CURRENT}
     *                          or {@see PLEX_LIBRARY}, or '' for another order or no Plex.
     * @param int $seriesToReview The series' files whose match of this order's provider waits for a
     *                            person, at their own number or not, which the counts a merge stores
     *                            do not keep apart.
     */
    public function __construct(
        public string $service,
        public string $provider,
        public string $label,
        public string $value,
        public array $seasons,
        public ?EpisodeOrderScore $score,
        public bool $inUse,
        public string $offered = '',
        public bool $best = false,
        public string $inPlexNow = '',
        public int $seriesToReview = 0,
    ) {}

    /**
     * The tooltip of the In Plex cell of one of TVDB's orders that Plex lists, which says since when
     * and why the cell says {@see NOT_UPDATED}, the day in the date format of Settings.
     */
    public static function tvdbInPlexTooltip(DateFormatter $dates): string
    {
        return 'Plex still offers this order but has gotten no new data from TVDB ' . $dates->sinceDay(self::TVDB_LAST_UPDATE_DAY)
            . ', so episodes added and changes made at TVDB after that day do not reach Plex in this order.';
    }

    /**
     * Why Set in Plex offers another order where Plex shows the series in one of TVDB's orders and
     * still shows every file right: what the series stops getting in that order.
     */
    public static function tvdbShownNote(DateFormatter $dates): string
    {
        return 'Plex shows this series in one of TVDB\'s orders, and Plex has gotten no new data from TVDB ' . $dates->sinceDay(self::TVDB_LAST_UPDATE_DAY)
            . ', so episodes added and changes made at TVDB after that day do not reach Plex in it.';
    }

    /**
     * What Plex gets of one of TVDB's orders it shows a series in, which the In use panel of that
     * order says after the sentence that Plex shows the series in it.
     */
    public static function tvdbNoNewData(DateFormatter $dates): string
    {
        return 'Plex has gotten no new data from TVDB ' . $dates->sinceDay(self::TVDB_LAST_UPDATE_DAY)
            . ', so episodes added and changes made at TVDB after that day do not reach Plex in this order.';
    }

    /**
     * What choosing one of TVDB's orders in Plex costs a series that has not ended, which Set in Plex
     * on an Episode Matching card and the Set Episode Order dialog say before the order is set.
     */
    public static function tvdbContinuingCost(DateFormatter $dates): string
    {
        return 'This series has not ended, and Plex has gotten no new data from TVDB ' . $dates->sinceDay(self::TVDB_LAST_UPDATE_DAY)
            . ', so new episodes and changes at TVDB do not reach Plex in this order.';
    }

    /** The warning of Pin to TVDB about what a pinned series gets from TVDB in Plex. */
    public static function tvdbDataWarning(DateFormatter $dates): string
    {
        return 'Plex has gotten no new data from TVDB ' . $dates->sinceDay(self::TVDB_LAST_UPDATE_DAY)
            . '. What a series already has stays, but episodes added and changes made at TVDB after that day do not reach a series pinned to TVDB\'s order.';
    }

    /** The same line with the series' files whose match of its provider waits for a person. */
    public function withSeriesToReview(int $seriesToReview): self
    {
        return clone($this, ['seriesToReview' => $seriesToReview]);
    }

    public function withScore(EpisodeOrderScore $score): self
    {
        return clone($this, ['score' => $score]);
    }

    /** The line marked as Closest, or no longer marked, which {@see EpisodeOrderReviewRow::closestOf()} decides. */
    public function withBest(bool $best): self
    {
        return clone($this, ['best' => $best]);
    }

    /** The line with what Plex shows of the series now, {@see PLEX_CURRENT} or {@see PLEX_LIBRARY}, or ''. */
    public function withInPlexNow(string $inPlexNow): self
    {
        return clone($this, ['inPlexNow' => $inPlexNow]);
    }

    /**
     * The order Set Episode Order in Media Servers is opened with to set this one, as `order:<id>`, or ''
     * when Plex has no id for it. `$scheme` is the provider the line is of, because the line
     * carries only its connection's type.
     */
    public function plexWish(ExternalIdScheme $scheme): string
    {
        $orderId = $this->plexOrderId($scheme);

        return $orderId === '' ? '' : OrderWish::forOrder($orderId)->toString();
    }

    /** Plex's own ID of the order, such as `tmdbAiring`, '' for an order Plex has no ID for. */
    public function plexOrderId(ExternalIdScheme $scheme): string
    {
        [$kind, $groupId] = [...explode(':', $this->value, 2), ''];
        $order = EpisodeOrder::tryFrom($kind);

        return $order === null ? '' : ServerShow::orderIdOf($scheme, $order, $groupId);
    }

    /** The order's name with its provider's. */
    public function name(): string
    {
        return $this->provider . ' ' . $this->label;
    }

    /**
     * Whether every file is known to be at its own episode number in the order, as
     * {@see EpisodeOrderScore::fits()} says, so no file of the order waits for a person to check
     * it, at its own number or not. It is false while the order is not counted or holds no file.
     * A panel says Not needed only where this is true.
     */
    public function fitsEvery(): bool
    {
        return $this->score !== null && $this->score->fits() && $this->score->reviewAtNumber === 0 && $this->seriesToReview === 0;
    }

    /**
     * Whether every file would be at its own episode number in the order once the files still to
     * check are checked and stand where their matches put them: none is at another number and
     * none is missing. It is false while the order is not counted or holds no file.
     */
    public function fitsOnceChecked(): bool
    {
        return $this->score !== null && $this->total() > 0 && $this->score->other === 0 && $this->score->missing === 0;
    }

    /** Whether files of the order wait for a person while the order fits once they are checked. */
    public function waitsForAPerson(): bool
    {
        return $this->fitsOnceChecked() && !$this->fitsEvery();
    }

    public function total(): int
    {
        return $this->score === null ? 0 : $this->score->same + $this->score->other + $this->score->review + $this->score->missing;
    }

    /**
     * How many of the files the order has at the same episode number, in one sentence. A file to
     * review at its own number is at the same episode number, as the counts Metadata Matches stores
     * count it, so a card and Compare Episodes give one count. The sentence then says how many are
     * at another number and how many of those are specials, as {@see elsewhere()} words it, and ends
     * with how many are still to review, so it never stands over a row that says Needs Review unsaid.
     */
    public function sentence(): string
    {
        if ($this->score === null) {
            return 'Not counted yet';
        }
        $total = $this->total();
        if ($total === 0) {
            return 'Only specials on disk';
        }
        $same = $this->score->same;
        $line = $same === $total
            ? ($total === 1 ? 'The one episode is at the same episode number' : 'All ' . CountFormatter::format($total) . ' at the same episode number')
            : CountFormatter::format($same) . ' of ' . CountFormatter::format($total) . ' at the same episode number';

        $elsewhere = $this->elsewhere();
        $line = $elsewhere === '' ? $line : $line . ', ' . $elsewhere;

        return $this->score->reviewAtNumber > 0 ? $line . ', ' . CountFormatter::format($this->score->reviewAtNumber) . ' to review' : $line;
    }

    /**
     * How many files the order has at another number than their own, and how many of those it
     * lists only among its specials, such as "21 at another number, 1 of them a special", or ''
     * when it has none.
     */
    public function elsewhere(): string
    {
        $other = $this->score->other ?? 0;
        $specials = $this->score->specials ?? 0;
        if ($other === 0) {
            return '';
        }
        $line = CountFormatter::format($other) . ' at another number';

        return match (true) {
            $specials === 0                    => $line,
            $specials === $other && $other === 1 => $line . ', which is a special',
            $specials === $other && $other === 2 => $line . ', both of them specials',
            $specials === $other               => $line . ', all of them specials',
            $specials === 1                    => $line . ', 1 of them a special',
            default                            => $line . ', ' . CountFormatter::format($specials) . ' of them specials',
        };
    }

    /**
     * Each part of the score that holds files, the fitting ones first. A review at its own number is
     * one to review, and a file at another number that the order lists among its specials is in a
     * part of its own after the other files at another number.
     *
     * @return list<array{fit: EpisodeOrderFit, files: int, percent: float, text: string}>
     */
    public function parts(): array
    {
        if ($this->score === null) {
            return [];
        }
        $parts = [];
        foreach ([
            [EpisodeOrderFit::Same, $this->score->fitting(), 'same', 'same'],
            [EpisodeOrderFit::Other, $this->score->other - $this->score->specials, 'different', 'different'],
            [EpisodeOrderFit::Other, $this->score->specials, 'special', 'specials'],
            [EpisodeOrderFit::Review, $this->score->toReview(), 'to review', 'to review'],
            [EpisodeOrderFit::Missing, $this->score->missing, 'not there', 'not there'],
        ] as [$fit, $files, $one, $many]) {
            if ($files > 0) {
                $parts[] = ['fit' => $fit, 'files' => $files, 'percent' => 100 * $files / $this->total(), 'text' => CountFormatter::withNoun($files, $one, $many)];
            }
        }

        return $parts;
    }
}
