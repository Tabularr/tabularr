<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * How one run of a {@see ProcessNotificationTargetSender} ended.
 *
 * `$exitCode` is null for a run that was ended at its time limit or did not start. `$error`
 * is '' for exit code 0, and otherwise says what went wrong with the tail of the output.
 */
final readonly class NotificationProcessRun
{
    public function __construct(
        public ?int $exitCode,
        public string $error,
        public int $durationMs,
    ) {}

    /** Whether the program exited with code 0, which delivers the event. */
    public function delivered(): bool
    {
        return $this->exitCode === 0;
    }
}
