<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\Cast;

/**
 * What the Set Episode Order in Media Servers dialog drew for a series in one order, kept beside its read so
 * the dialog counts its filters and sends the series from a page that is not shown.
 */
final readonly class KeptOrderSummary
{
    /**
     * @param string $order The order the row sends, as the dialog sends it, '' for none.
     * @param int $notRight How many files are shown wrong, or as no episode, afterward.
     * @param int $mixes How many files have watch marks that would mix or move.
     * @param bool $preserve Whether the change can move watch marks.
     * @param bool $blocked Whether the order cannot be set.
     */
    public function __construct(
        public string $order,
        public int $notRight,
        public int $mixes,
        public bool $preserve,
        public bool $blocked,
    ) {}

    /** @return array{order: string, notRight: int, mixes: int, preserve: bool, blocked: bool} */
    public function toArray(): array
    {
        return ['order' => $this->order, 'notRight' => $this->notRight, 'mixes' => $this->mixes, 'preserve' => $this->preserve, 'blocked' => $this->blocked];
    }

    /** @param array<array-key, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            Cast::toString($row['order'] ?? ''),
            max(0, Cast::toInt($row['notRight'] ?? 0)),
            max(0, Cast::toInt($row['mixes'] ?? 0)),
            Cast::toBool($row['preserve'] ?? true),
            Cast::toBool($row['blocked'] ?? false),
        );
    }
}
