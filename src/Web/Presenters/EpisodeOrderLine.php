<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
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

    /** The day Plex stops offering TheTVDB's orders. From that day on the card says Plex stopped offering them. */
    public const string OFFERED_UNTIL_DAY = ShowOrder::PLEX_TVDB_OFFERED_UNTIL_DAY;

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
    ) {}

    /**
     * What the Plex Offers It column says of TheTVDB's orders, the day in the date format of
     * Settings: "Until December 3" before {@see OFFERED_UNTIL_DAY}, and from that day on "Plex
     * stopped offering it on December 3, 2026". `$today` is the configured zone's today unless given.
     */
    public static function offeredUntil(DateFormatter $dates, ?string $today = null): string
    {
        return self::stopped($dates, $today) ?? ucfirst($dates->untilDay(self::OFFERED_UNTIL_DAY));
    }

    /**
     * What the In Plex column of a season table says of TheTVDB's order: Offered before
     * {@see OFFERED_UNTIL_DAY} and No longer offered from that day on, in the words the column
     * gives a TMDB order, so the column stays narrow. The cell's tooltip
     * {@see tvdbInPlexTooltip()} names the day, and the Plex icon in the Used By column says
     * whether Plex shows the series in the order.
     */
    public static function tvdbInPlexText(DateFormatter $dates, ?string $today = null): string
    {
        return self::stopped($dates, $today) === null ? 'Offered' : 'No longer offered';
    }

    /**
     * The tooltip of the In Plex cell of TheTVDB's order, which names the day the cell leaves out,
     * as "Plex offers TVDB's orders until December 3." before {@see OFFERED_UNTIL_DAY} and "Plex
     * stopped offering TVDB's orders on December 3, 2026." from that day on.
     */
    public static function tvdbInPlexTooltip(DateFormatter $dates, ?string $today = null): string
    {
        return self::stopped($dates, $today) === null
            ? 'Plex offers TVDB\'s orders ' . $dates->untilDay(self::OFFERED_UNTIL_DAY) . '.'
            : 'Plex stopped offering TVDB\'s orders ' . $dates->onPassedDay(self::OFFERED_UNTIL_DAY) . '.';
    }

    /** The warning of Set Episode Order in Media Servers about what happens to TVDB data, before and from {@see OFFERED_UNTIL_DAY}. */
    public static function tvdbDataWarning(DateFormatter $dates, ?string $today = null): string
    {
        return ($today ?? $dates->today()) >= self::OFFERED_UNTIL_DAY
            ? 'Plex stopped offering TVDB data ' . $dates->onPassedDay(self::OFFERED_UNTIL_DAY) . ', and said that the TVDB data a series already has stays. What Plex does with a pinned series since then has not been seen yet.'
            : 'Plex offers TVDB data ' . $dates->untilDay(self::OFFERED_UNTIL_DAY) . ', and said that the TVDB data a series already has stays after that day. What Plex does with a pinned series after that day has not been seen yet.';
    }

    /** "Plex stopped offering it on December 3, 2026" from {@see OFFERED_UNTIL_DAY} on, else null. */
    private static function stopped(DateFormatter $dates, ?string $today): ?string
    {
        return ($today ?? $dates->today()) >= self::OFFERED_UNTIL_DAY
            ? 'Plex stopped offering it ' . $dates->onPassedDay(self::OFFERED_UNTIL_DAY)
            : null;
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
     * Whether every file is at its own episode number in the order, the files still to check at
     * theirs included, which is false while the order is not counted or holds no file.
     */
    public function fitsEvery(): bool
    {
        return $this->score !== null && $this->total() > 0 && $this->score->other === 0 && $this->score->missing === 0;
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
