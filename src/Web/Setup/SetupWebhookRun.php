<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Core\Utils\Cast;

/**
 * The last run of one {@see SetupWebhookJobKind}: an id, when it started, the port a move moves
 * the webhooks to, the apps a move did not ask because their connection is turned off, and one
 * {@see SetupWebhookJob} for each app it asks.
 */
final readonly class SetupWebhookRun
{
    /**
     * @param list<SetupWebhookJob> $jobs
     * @param list<string> $off
     */
    public function __construct(
        public string $id,
        public int $startedAt,
        public array $jobs,
        public int $port = 0,
        public array $off = [],
    ) {}

    /** Whether any app's job still runs. */
    public function isRunning(): bool
    {
        return array_any($this->jobs, static fn(SetupWebhookJob $job): bool => $job->isRunning());
    }

    /** When the last job ended, or 0 while one runs. */
    public function endedAt(): int
    {
        if ($this->isRunning()) {
            return 0;
        }

        return array_reduce($this->jobs, static fn(int $latest, SetupWebhookJob $job): int => max($latest, $job->endedAt), $this->startedAt);
    }

    /** The job that asks this connection, or null. */
    public function job(string $connectionId): ?SetupWebhookJob
    {
        foreach ($this->jobs as $job) {
            if ($job->connectionId === $connectionId) {
                return $job;
            }
        }

        return null;
    }

    /**
     * The jobs in `$state`.
     *
     * @return list<SetupWebhookJob>
     */
    public function inState(string $state): array
    {
        return array_values(array_filter($this->jobs, static fn(SetupWebhookJob $job): bool => $job->state === $state));
    }

    /** The same run with `$job` in place of the job of its connection. */
    public function with(SetupWebhookJob $job): self
    {
        return new self(
            $this->id,
            $this->startedAt,
            array_map(static fn(SetupWebhookJob $held): SetupWebhookJob => $held->connectionId === $job->connectionId ? $job : $held, $this->jobs),
            $this->port,
            $this->off,
        );
    }

    /** @return array{run: string, started: int, port: int, off: list<string>, jobs: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'run'     => $this->id,
            'started' => $this->startedAt,
            'port'    => $this->port,
            'off'     => $this->off,
            'jobs'    => array_map(static fn(SetupWebhookJob $job): array => $job->toArray(), $this->jobs),
        ];
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): ?self
    {
        $id = Cast::toString($fields['run'] ?? '');
        if ($id === '') {
            return null;
        }
        $jobs = [];
        foreach (Cast::toList($fields['jobs'] ?? []) as $job) {
            $read = is_array($job) ? SetupWebhookJob::fromArray($job) : null;
            if ($read !== null) {
                $jobs[] = $read;
            }
        }

        return new self(
            $id,
            Cast::toInt($fields['started'] ?? 0),
            $jobs,
            Cast::toInt($fields['port'] ?? 0),
            Cast::toStringList($fields['off'] ?? []),
        );
    }
}
