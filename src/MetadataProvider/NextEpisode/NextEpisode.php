<?php

declare(strict_types=1);

namespace App\MetadataProvider\NextEpisode;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\RowCast;

/** A series' next dated episode with the number it will have on disk and its place in the provider's order. */
final readonly class NextEpisode
{
    /**
     * @param string $number Such as S02E13, '' where a series announces none.
     * @param string $date As `YYYY-MM-DD`.
     * @param string $place Its place in the order, such as S01E25, '' where the order lists it nowhere.
     * @param string $order The order's name, such as TMDB Aired.
     */
    public function __construct(
        public string $number = '',
        public string $date = '',
        public ?NextEpisodeFit $fit = null,
        public string $place = '',
        public string $order = '',
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::string($row['next_episode_number'] ?? null),
            RowCast::string($row['next_episode_date'] ?? null),
            NextEpisodeFit::tryFrom(RowCast::string($row['next_episode_fit'] ?? null)),
            RowCast::string($row['next_episode_place'] ?? null),
            RowCast::string($row['next_episode_order'] ?? null),
        );
    }

    /**
     * What the Next Episode column stores, such as "S02E13 on 2026-12-03", which it sorts and
     * filters by. '' for a series that announces none. The cell shows it through {@see shown()}.
     */
    public function text(): string
    {
        return $this->number === '' ? '' : $this->number . ' on ' . $this->date;
    }

    /**
     * The stored text of the Next Episode column as its cell shows it, with the day in the date
     * format of Settings, such as "S02E13 on Dec 3, 2026" or "S02E13 in 4 days". A text that
     * {@see text()} did not write is shown as it is.
     */
    public static function shown(string $stored, DateFormatter $dates): string
    {
        if (preg_match('/^(.+) on (\d{4}-\d{2}-\d{2})$/', $stored, $parts) !== 1) {
            return $stored;
        }

        return $parts[1] . ' ' . $dates->onDay($parts[2]);
    }
}
