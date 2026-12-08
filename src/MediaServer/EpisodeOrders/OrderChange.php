<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\RowCast;

/** The last change the app made to a show's order, which Undo takes back. */
final readonly class OrderChange
{
    /**
     * @param int|null $titleId The app's title of the show, null when it holds none any more.
     * @param string|null $currentOrder The order the last sync read, '' for the library's, null when none read one.
     * @param string $outcome What became of the watch marks, '' where nothing was compared.
     * @param string $outcomeKind How the outcome is shown: `good`, `warning`, or ''.
     * @param string $serverName The name of the connection whose server the order was set on.
     */
    public function __construct(
        public int $id,
        public int $connectionId,
        public string $guid,
        public string $title,
        public string $orderBefore,
        public string $orderBeforeName,
        public string $orderAfter,
        public string $orderAfterName,
        public string $changedAt,
        public string $outcome,
        public string $outcomeKind,
        public ?int $titleId = null,
        public ?string $currentOrder = null,
        public string $serverName = '',
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['guid'] ?? null),
            RowCast::string($row['title'] ?? null),
            RowCast::string($row['order_before'] ?? null),
            RowCast::string($row['order_before_name'] ?? null),
            RowCast::string($row['order_after'] ?? null),
            RowCast::string($row['order_after_name'] ?? null),
            RowCast::string($row['changed_at'] ?? null),
            RowCast::string($row['outcome'] ?? null),
            RowCast::string($row['outcome_kind'] ?? null),
            RowCast::nullableInt($row['media_title_id'] ?? null),
            RowCast::nullableInt($row['media_title_id'] ?? null) === null ? null : RowCast::string($row['remote_episode_order'] ?? null),
            RowCast::string($row['server_name'] ?? null),
        );
    }

    /** Whether the server was given another order since, so far as the last sync read. */
    public function changedSince(): bool
    {
        return $this->currentOrder !== null && $this->currentOrder !== $this->orderAfter;
    }
}
