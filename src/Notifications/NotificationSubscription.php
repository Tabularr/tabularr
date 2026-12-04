<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One `notification_subscriptions` row: an event type a target receives, with the conditions
 * that narrow it. An empty `$conditions` receives every event of the type.
 */
final readonly class NotificationSubscription
{
    /** @param array<string, mixed> $conditions */
    public function __construct(
        public int $targetId,
        public string $eventKind,
        public array $conditions,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        return new self(
            targetId: RowCast::int($row['target_id'] ?? null),
            eventKind: RowCast::string($row['event_kind'] ?? null),
            conditions: Json::decodeObjectOrEmpty(RowCast::string($row['conditions_json'] ?? null)),
        );
    }
}
