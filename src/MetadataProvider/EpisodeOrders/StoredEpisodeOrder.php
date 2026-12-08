<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\DueTime;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;

/** One order of a series as `metadataprovider_episode_orders` holds it, with how the files fit it. */
final readonly class StoredEpisodeOrder
{
    /** @param array<int, int> $seasons The episodes each season lists. */
    public function __construct(
        public int $rowId,
        public int $mediaTitleId,
        public int $connectionId,
        public string $service,
        public EpisodeOrder $order,
        public string $orderId,
        public string $name,
        public array $seasons,
        public ?EpisodeOrderScore $score,
        public string $membersJson = '',
        public string $mapKey = '',
        public string $failure = '',
        public int $failures = 0,
        public ?string $nextTryAt = null,
        public bool $offeredByServer = false,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $seasons = [];
        foreach (Json::decodeArrayOrEmpty(RowCast::string($row['seasons_json'] ?? null)) as $season => $count) {
            $seasons[(int) $season] = is_int($count) ? $count : 0;
        }
        $newest = RowCast::nullableInt($row['newest_fits'] ?? null);

        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['media_title_id'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['service'] ?? null),
            EpisodeOrder::tryFrom(RowCast::string($row['episode_order'] ?? null)) ?? EpisodeOrder::Alternate,
            RowCast::string($row['order_id'] ?? null),
            RowCast::string($row['name'] ?? null),
            $seasons,
            RowCast::nullableInt($row['at_number'] ?? null) === null ? null : new EpisodeOrderScore(
                RowCast::int($row['at_number'] ?? null),
                RowCast::int($row['at_another'] ?? null),
                RowCast::int($row['needs_review'] ?? null),
                RowCast::int($row['without_match'] ?? null),
                $newest === null ? null : $newest === 1,
                specials: RowCast::int($row['at_special'] ?? null),
            ),
            RowCast::string($row['members_json'] ?? null),
            RowCast::string($row['episode_map_key'] ?? null),
            RowCast::string($row['failure'] ?? null),
            RowCast::int($row['failures'] ?? null),
            RowCast::nullableString($row['next_try_at'] ?? null),
            RowCast::int($row['server_offers'] ?? null) === 1,
        );
    }

    public function withScore(EpisodeOrderScore $score): self
    {
        return clone($this, ['score' => $score]);
    }

    /**
     * Puts the order with the most files at their own number first, and of orders with as many the
     * one a media server offers, then the one with the fewest files to review or without a match,
     * as {@see EpisodeOrderRepository::ordersOf()} does with the stored counts.
     */
    public static function byFit(self $a, self $b): int
    {
        $rank = static fn(self $order): array => [
            -($order->score->same ?? 0),
            $order->offeredByServer ? 0 : 1,
            ($order->score->review ?? 0) + ($order->score->missing ?? 0),
            match ($order->order) {
                EpisodeOrder::Aired     => 0,
                EpisodeOrder::Alternate => 1,
                EpisodeOrder::Dvd       => 2,
                default                 => 3,
            },
            $order->rowId,
        ];

        return $rank($a) <=> $rank($b);
    }

    public function members(): EpisodeOrderMembers
    {
        return EpisodeOrderMembers::fromJson($this->order, $this->membersJson);
    }

    /** The order's name on its provider, such as "Aired" or a group's own name. */
    public function label(): string
    {
        return $this->name !== '' ? $this->name : $this->order->label();
    }

    /** Whether the order has answered, rather than failed each time it was asked for. */
    public function answered(): bool
    {
        return $this->seasons !== [];
    }

    /**
     * Whether the order waits after a failure, or failed as often as it is asked for. A wait
     * farther ahead than any a failure sets was set while the clock ran ahead, and is over.
     */
    public function waits(string $now): bool
    {
        if ($this->failure === '') {
            return false;
        }
        if ($this->failures >= SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT) {
            return true;
        }
        $at = DbClock::parse($this->nextTryAt ?? '');
        $nowAt = DbClock::parse($now);

        return $at !== null && $nowAt !== null && !DueTime::isDue($at, $nowAt, MetadataProviderOwedFetchRepository::longestWaitSeconds());
    }

    /** The value that names this order on the detail panel's episode order choice. */
    public function value(): string
    {
        return $this->order->value . ':' . $this->orderId;
    }
}
