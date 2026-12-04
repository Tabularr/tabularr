<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Utils\RowCast;

/**
 * One `runtime.notification_deliveries` row: an event's body for one target, and how its
 * attempts went. `$messageId` is the `webhook-id` a receiver reads, and the row id never
 * leaves the app. `$claimedPid` and `$claimedAt` name the sender that last claimed it. The
 * claim's token never leaves the repository.
 */
final readonly class NotificationDelivery
{
    public function __construct(
        public int $id,
        public string $eventId,
        public string $eventKind,
        public int $targetId,
        public string $body,
        public NotificationDeliveryState $state,
        public int $attempts,
        public ?string $nextAttemptAt,
        public ?int $lastStatus,
        public ?string $lastError,
        public ?int $durationMs,
        public string $createdAt,
        public ?string $finishedAt,
        public ?int $claimedPid = null,
        public ?string $claimedAt = null,
        public string $messageId = '',
        public ?string $failingSince = null,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            eventId: RowCast::string($row['event_id'] ?? null),
            eventKind: RowCast::string($row['event_kind'] ?? null),
            targetId: RowCast::int($row['target_id'] ?? null),
            body: RowCast::string($row['body_json'] ?? null),
            state: NotificationDeliveryState::tryFrom(RowCast::string($row['state'] ?? null)) ?? NotificationDeliveryState::Failed,
            attempts: RowCast::int($row['attempts'] ?? null),
            nextAttemptAt: RowCast::nullableString($row['next_attempt_at'] ?? null),
            lastStatus: RowCast::nullableInt($row['last_status'] ?? null),
            lastError: RowCast::nullableString($row['last_error'] ?? null),
            durationMs: RowCast::nullableInt($row['duration_ms'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            finishedAt: RowCast::nullableString($row['finished_at'] ?? null),
            claimedPid: RowCast::nullableInt($row['claimed_pid'] ?? null),
            claimedAt: RowCast::nullableString($row['claimed_at'] ?? null),
            messageId: RowCast::nullableString($row['message_id'] ?? null) ?? '',
            failingSince: RowCast::nullableString($row['failing_since'] ?? null),
        );
    }
}
