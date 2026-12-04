<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

/** Records the producer and context of a finding. */
final readonly class TrackIssueSource
{
    public function __construct(public string $producer, public string $context = '') {}

    /** @return array{producer:string,context:string} */
    public function toArray(): array
    {
        return ['producer' => $this->producer, 'context' => $this->context];
    }
}
