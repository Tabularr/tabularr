<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Core\Utils\Cast;

/**
 * One app's step of a run of {@see SetupWebhookJobs}: which connection it asks, the address its
 * webhook is to call, where it stands, and the sentence that says what happened.
 *
 * A step whose job started more than {@see SetupWebhookJobs::STALE_SECONDS} ago and never ended
 * reads as failed, because its process stopped before it could say so, as after a restart.
 */
final readonly class SetupWebhookJob
{
    /** The job runs, so nothing is known yet. */
    public const string RUNNING = 'running';

    /** The app saved its webhook, which {@see $line} says. */
    public const string DONE = 'done';

    /** The app needed nothing, because its webhook already called its trigger where it should. */
    public const string UNCHANGED = 'unchanged';

    /** The app could not be asked or written to, which {@see $line} says. */
    public const string FAILED = 'failed';

    /** The app's own test of the new address got no answer, which a firewall does. */
    public const string HELD = 'held';

    public function __construct(
        public string $connectionId,
        public string $name,
        public string $state,
        public string $line,
        public int $startedAt,
        public int $endedAt = 0,
        public string $address = '',
        public bool $replace = false,
    ) {}

    /** Whether the job still runs. */
    public function isRunning(): bool
    {
        return $this->state === self::RUNNING;
    }

    /** Whether the job ended with something a person has to act on. */
    public function needsAction(): bool
    {
        return $this->state === self::FAILED || $this->state === self::HELD;
    }

    /** The same step, ended in `$state` with `$line` at `$endedAt`. */
    public function ended(string $state, string $line, int $endedAt): self
    {
        return new self($this->connectionId, $this->name, $state, $line, $this->startedAt, $endedAt, $this->address, $this->replace);
    }

    /** @return array{id: string, name: string, state: string, line: string, started: int, ended: int, address: string, replace: bool} */
    public function toArray(): array
    {
        return [
            'id'      => $this->connectionId,
            'name'    => $this->name,
            'state'   => $this->state,
            'line'    => $this->line,
            'started' => $this->startedAt,
            'ended'   => $this->endedAt,
            'address' => $this->address,
            'replace' => $this->replace,
        ];
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): ?self
    {
        $id = Cast::toString($fields['id'] ?? '');
        $state = Cast::toString($fields['state'] ?? '');
        if ($id === '' || !in_array($state, [self::RUNNING, self::DONE, self::UNCHANGED, self::FAILED, self::HELD], true)) {
            return null;
        }

        return new self(
            $id,
            Cast::toString($fields['name'] ?? $id),
            $state,
            Cast::toString($fields['line'] ?? ''),
            Cast::toInt($fields['started'] ?? 0),
            Cast::toInt($fields['ended'] ?? 0),
            Cast::toString($fields['address'] ?? ''),
            Cast::toBool($fields['replace'] ?? false),
        );
    }
}
