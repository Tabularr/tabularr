<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Core\Utils\RowCast;
use JsonSerializable;

/**
 * Typed model for a row in `runtime.trigger_receipts`, one request a trigger received.
 *
 * `event` is the event the caller named, such as Sonarr's `Download`, and null when it named
 * none. `reason` is one sentence for an ignored, test or rejected request.
 */
final readonly class TriggerReceipt implements JsonSerializable
{
    public function __construct(
        public int            $id,
        public int            $triggerId,
        public string         $receivedAt,
        public ?string        $event,
        public int            $pathCount,
        public TriggerOutcome $outcome,
        public ?string        $reason,
        public ?int           $jobId,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        return new self(
            id        : RowCast::int($row['id'] ?? null),
            triggerId : RowCast::int($row['trigger_id'] ?? null),
            receivedAt: RowCast::string($row['received_at'] ?? null),
            event     : RowCast::nullableString($row['event'] ?? null),
            pathCount : RowCast::int($row['path_count'] ?? null),
            // The column's CHECK holds the five values, so an unknown one is a hand-edited row.
            outcome   : TriggerOutcome::tryFrom(RowCast::string($row['outcome'] ?? null)) ?? TriggerOutcome::Rejected,
            reason    : RowCast::nullableString($row['reason'] ?? null),
            jobId     : RowCast::nullableInt($row['job_id'] ?? null),
        );
    }

    /**
     * A row of `runtime.trigger_refusals`, shown as a rejected receipt. The API token check
     * refused the request before it reached the trigger, so it has no receipt id, 0 here.
     *
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRefusalRow(array $row): self
    {
        return new self(
            id        : 0,
            triggerId : RowCast::int($row['trigger_id'] ?? null),
            receivedAt: RowCast::string($row['refused_at'] ?? null),
            event     : null,
            pathCount : 0,
            outcome   : TriggerOutcome::Rejected,
            reason    : RowCast::string($row['reason'] ?? null),
            jobId     : null,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id'          => $this->id,
            'trigger_id'  => $this->triggerId,
            'received_at' => $this->receivedAt,
            'event'       => $this->event,
            'path_count'  => $this->pathCount,
            'outcome'     => $this->outcome->value,
            'reason'      => $this->reason,
            'job_id'      => $this->jobId,
        ];
    }
}
