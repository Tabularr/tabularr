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

    /** The day Plex stops offering TheTVDB's orders, after which it drops them. */
    public const string OFFERED_UNTIL_DAY = '2026-12-03';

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

    /** What the Plex Offers It column says of TheTVDB's orders, the day in the date format of Settings. */
    public static function offeredUntil(DateFormatter $dates): string
    {
        return ucfirst($dates->untilDay(self::OFFERED_UNTIL_DAY));
    }

    /**
     * What the In Plex column of the Episode Matching card says of TheTVDB's order: until when
     * Plex offers it, which Plex shows the series in now, as "Current until December 3", or which
     * its library sets, as "Library Default until December 3".
     */
    public static function tvdbInPlexText(DateFormatter $dates, string $inPlexNow): string
    {
        return match ($inPlexNow) {
            self::PLEX_CURRENT => 'Current ' . $dates->untilDay(self::OFFERED_UNTIL_DAY),
            self::PLEX_LIBRARY => 'Library Default ' . $dates->untilDay(self::OFFERED_UNTIL_DAY),
            default            => self::offeredUntil($dates),
        };
    }

    public function withScore(EpisodeOrderScore $score): self
    {
        return clone($this, ['score' => $score]);
    }

    /** The line with what Plex shows of the series now, {@see PLEX_CURRENT} or {@see PLEX_LIBRARY}, or ''. */
    public function withInPlexNow(string $inPlexNow): self
    {
        return clone($this, ['inPlexNow' => $inPlexNow]);
    }

    /**
     * The order Set Episode Order in Plex is opened with to set this one, as `order:<id>`, or ''
     * when Plex has no id for it. `$scheme` is the provider the line is of, because the line
     * carries only its connection's type.
     */
    public function plexWish(ExternalIdScheme $scheme): string
    {
        [$kind, $groupId] = [...explode(':', $this->value, 2), ''];
        $order = EpisodeOrder::tryFrom($kind);
        $orderId = $order === null ? '' : ServerShow::orderIdOf($scheme, $order, $groupId);

        return $orderId === '' ? '' : OrderWish::forOrder($orderId)->toString();
    }

    /** The order's name with its provider's. */
    public function name(): string
    {
        return $this->provider . ' ' . $this->label;
    }

    public function total(): int
    {
        return $this->score === null ? 0 : $this->score->same + $this->score->other + $this->score->review + $this->score->missing;
    }

    /** How many of the files fit, in one sentence. A review at its own number is not said to fit. */
    public function sentence(): string
    {
        if ($this->score === null) {
            return 'Not counted yet';
        }
        $total = $this->total();
        if ($total === 0) {
            return 'Only specials on disk';
        }

        return $this->score->fitting() === $total
            ? ($total === 1 ? 'The episode fits' : 'All ' . CountFormatter::withNoun($total, 'episode fits', 'episodes fit'))
            : CountFormatter::format($this->score->fitting()) . ' of ' . CountFormatter::withNoun($total, 'episode fits', 'episodes fit');
    }

    /**
     * Each part of the score that holds files, the fitting ones first. A review at its own number is
     * one to review.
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
            [EpisodeOrderFit::Same, $this->score->fitting(), 'same'],
            [EpisodeOrderFit::Other, $this->score->other, 'different'],
            [EpisodeOrderFit::Review, $this->score->toReview(), 'to review'],
            [EpisodeOrderFit::Missing, $this->score->missing, 'not there'],
        ] as [$fit, $files, $word]) {
            if ($files > 0) {
                $parts[] = ['fit' => $fit, 'files' => $files, 'percent' => 100 * $files / $this->total(), 'text' => CountFormatter::format($files) . ' ' . $word];
            }
        }

        return $parts;
    }
}
