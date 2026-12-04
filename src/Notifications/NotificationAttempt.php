<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * How one attempt at a delivery ended, as the sender writes it back to the row.
 *
 * A retry leaves the row pending and due at `$nextAttemptAt`. A delivered or failed row is
 * finished at `$finishedAt`. An expired row was never sent, so `$counted` is false and the
 * row's attempt count stays as it was.
 */
final readonly class NotificationAttempt
{
    private function __construct(
        public NotificationDeliveryState $state,
        public ?string $nextAttemptAt,
        public ?int $status,
        public ?string $error,
        public ?int $durationMs,
        public ?string $finishedAt,
        public bool $counted,
    ) {}

    public static function delivered(int $status, int $durationMs, string $now): self
    {
        return new self(NotificationDeliveryState::Delivered, null, $status, null, $durationMs, $now, true);
    }

    public static function retry(string $nextAttemptAt, ?int $status, string $error, int $durationMs): self
    {
        return new self(NotificationDeliveryState::Pending, $nextAttemptAt, $status, $error, $durationMs, null, true);
    }

    public static function failed(?int $status, string $error, ?int $durationMs, string $now, bool $counted = true): self
    {
        return new self(NotificationDeliveryState::Failed, null, $status, $error, $durationMs, $now, $counted);
    }
}
